<?php

declare(strict_types=1);

namespace WIL\ContextJobs;

use ContextDev\Client;
use ContextDev\Core\Exceptions\APIException;
use ContextDev\Web\WebScrapeResponse;
use WIL\ContextJobs\Exception\ExtractionFailedException;
use WIL\ContextJobs\Exception\InvalidUrlException;
use WIL\ContextJobs\Exception\QuotaExceededException;
use WIL\ContextJobs\Exception\RateLimitedException;
use WIL\ContextJobs\Quota\QuotaTracker;
use WIL\ContextJobs\Security\ContentSanitizer;
use WIL\ContextJobs\Security\UrlValidator;
use WIL\ContextJobs\Transport\ScrapeRequesterInterface;
use WIL\ContextJobs\Transport\SiteMapRequesterInterface;
use WIL\ContextJobs\Transport\SdkSiteMapRequester;
use WIL\ContextJobs\Transport\SdkScrapeRequester;

/**
 * High-level wrapper around the official Context.dev PHP SDK, tuned for
 * extracting structured job listings from any web page.
 *
 * Context.dev handles headless browsing, proxies, anti-bot countermeasures
 * and LLM-based extraction server-side — this client only needs a URL.
 *
 * ```php
 * $client = new ContextJobsClient();                 // reads CONTEXT_DEV_API_KEY
 * $jobs   = $client->extractJobs('https://example.com/jobs');
 * // $jobs === [['title' => ..., 'company' => ..., ...], ...]
 * ```
 */
final class ContextJobsClient
{
    private readonly ScrapeRequesterInterface $requester;

    private readonly ?SiteMapRequesterInterface $siteMapRequester;

    private readonly UrlValidator $urlValidator;

    private readonly QuotaTracker $quotaTracker;

    private readonly bool $blockOnLowQuota;

    /**
     * Default JSON Schema used by {@see self::extractJobs()}.
     *
     * Describes an object containing a `jobs` array where each entry has the
     * fields commonly found on job-listing pages. Every field except `title`
     * is nullable, since many pages do not state all of them explicitly.
     *
     * @var array<string, mixed>
     */
    public const DEFAULT_JOB_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'jobs' => [
                'type' => 'array',
                'description' => 'All job listings found on the page. Return an empty array if none.',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => [
                            'type' => 'string',
                            'description' => 'Job title / position name (e.g. "Senior Backend Engineer").',
                        ],
                        'company' => [
                            'type' => ['string', 'null'],
                            'description' => 'Hiring company or organization name.',
                        ],
                        'location' => [
                            'type' => ['string', 'null'],
                            'description' => 'Work location, city, country, or "Remote" when applicable.',
                        ],
                        'description' => [
                            'type' => ['string', 'null'],
                            'description' => 'Short summary of the role (2-4 sentences), extracted from the listing text.',
                        ],
                        'date' => [
                            'type' => ['string', 'null'],
                            'description' => 'Publication or posting date, normalized to ISO 8601 (YYYY-MM-DD) when possible.',
                        ],
                        'salary_min' => [
                            'type' => ['number', 'null'],
                            'description' => 'Minimum stated salary as a number, without currency or period.',
                        ],
                        'salary_max' => [
                            'type' => ['number', 'null'],
                            'description' => 'Maximum stated salary as a number, without currency or period.',
                        ],
                        'salary_currency' => [
                            'type' => ['string', 'null'],
                            'description' => 'Stated salary currency, preferably as an ISO 4217 code.',
                        ],
                        'salary_period' => [
                            'type' => ['string', 'null'],
                            'description' => 'Stated salary period, such as hour, month, or year.',
                        ],
                        'link' => [
                            'type' => ['string', 'null'],
                            'description' => 'Absolute URL to the full job posting.',
                        ],
                    ],
                    'required' => ['title'],
                ],
            ],
        ],
        'required' => ['jobs'],
    ];

    public const DEFAULT_SITE_MAP_SEARCH = "job listings, job offers, vacancies, open positions, offres d'emploi";

    public const MAX_PAGES_PER_SITE = 100;

    /**
     * Extra guidance sent alongside the schema to improve extraction quality.
     */
    private const EXTRACTION_INSTRUCTIONS = <<<'TXT'
Extract every distinct job listing visible on the page, including paginated previews and featured posts.
- Do not invent data: leave a field null when the page does not state it.
- Resolve relative job URLs to absolute URLs.
- Normalize dates to ISO 8601 (YYYY-MM-DD) when the page gives a concrete date; otherwise keep the raw text (e.g. "posted 3 days ago").
- Skip navigation links, ads and non-job content.
TXT;

    /**
     * @param Client|null $sdk An already-configured official SDK client.
     * @param string|null $apiKey API key used when the SDK client is created.
     * @param array<string, list<string>> $securityConfig
     * @param ScrapeRequesterInterface|null $requester Optional requester for testing or custom transports.
     * @param SiteMapRequesterInterface|null $siteMapRequester Optional site mapper for testing or custom transports.
     */
    public function __construct(
        ?Client $sdk = null,
        ?string $apiKey = null,
        array $securityConfig = [],
        ?ScrapeRequesterInterface $requester = null,
        ?SiteMapRequesterInterface $siteMapRequester = null,
        ?QuotaTracker $quotaTracker = null,
        bool $blockOnLowQuota = false,
    ) {
        if (null !== $requester && (null !== $sdk || null !== $apiKey)) {
            throw new \InvalidArgumentException('Pass either a custom requester or an SDK client/API key, not both.');
        }

        if (null !== $sdk && null !== $apiKey) {
            throw new \InvalidArgumentException('Pass either an SDK client or an API key, not both.');
        }

        foreach (array_keys($securityConfig) as $key) {
            if (!\in_array($key, ['allowList', 'denyList'], true)) {
                throw new \InvalidArgumentException(\sprintf('Unknown security option "%s".', (string) $key));
            }
        }

        $client = $sdk;

        if (null === $requester) {
            $client ??= new Client(apiKey: $apiKey);
            $this->requester = new SdkScrapeRequester($client);
        } else {
            $this->requester = $requester;
        }

        $this->siteMapRequester = $siteMapRequester ?? (
            null === $requester
                ? new SdkSiteMapRequester($client)
                : null
        );
        $this->urlValidator = new UrlValidator(
            allowedHosts: self::configuredHosts($securityConfig, 'allowList'),
            blockedHosts: self::configuredHosts($securityConfig, 'denyList'),
        );
        $this->quotaTracker = $quotaTracker ?? new QuotaTracker(
            logger: static function (string $message): void {
                \trigger_error($message, E_USER_WARNING);
            },
        );
        $this->blockOnLowQuota = $blockOnLowQuota;
    }

    /**
     * Extracts structured job listings from the given URL.
     *
     * @param string               $url             Publicly reachable job-listing page (http/https).
     * @param array<string, mixed> $schema          Optional custom JSON Schema. It must describe a
     *                                              top-level object with a `jobs` array; use
     *                                              {@see self::DEFAULT_JOB_SCHEMA} as a starting point.
     * @param string|null          $instructions    Optional extra extraction guidance for the model.
     * @param bool                 $includeMarkdown Whether to also request the page as Markdown
     *                                              (available via {@see self::scrape()} responses).
     *
     * @return list<array{
     *     title: string,
     *     company?: string|null,
     *     location?: string|null,
     *     description?: string|null,
     *     date?: string|null,
     *     salary_min?: int|float|null,
     *     salary_max?: int|float|null,
     *     salary_currency?: string|null,
     *     salary_period?: string|null,
     *     link?: string|null,
     * }>
     *
     * @throws InvalidUrlException       When the URL is not a valid public http(s) URL.
     * @throws QuotaExceededException    When the known quota cannot cover the request.
     * @throws RateLimitedException      When rate limiting is active or the API returns HTTP 429.
     * @throws ExtractionFailedException When the API call fails or the JSON output could not be produced.
     */
    public function extractJobs(
        string $url,
        array $schema = self::DEFAULT_JOB_SCHEMA,
        ?string $instructions = null,
        bool $includeMarkdown = false,
    ): array {
        $response = $this->scrape(
            url: $url,
            schema: $schema,
            instructions: $instructions,
            includeMarkdown: $includeMarkdown,
        );

        return self::parseJobsFrom($response, $url);
    }

    /**
     * Maps a public site and extracts jobs from up to $maxPages mapped URLs.
     *
     * @param string               $url             Public site URL; only its host is used for mapping.
     * @param int                  $maxPages        Maximum number of mapped pages to scrape (1-100).
     * @param string|null          $search          Topic used to rank mapped URLs; mapping with a search costs extra credits.
     * @param string|null          $urlRegex        Optional RE2-compatible URL filter.
     * @param string|null          $excludeUrlRegex Optional RE2-compatible URL exclusion.
     * @param array<string, mixed> $schema          Optional JSON Schema for job data.
     * @param string|null          $instructions    Optional extraction guidance.
     *
     * @return list<array<string, mixed>>
     *
     * @throws InvalidUrlException       When the site or a mapped URL is not a valid public HTTP(S) URL.
     * @throws \InvalidArgumentException When a page limit, search topic, or URL pattern is invalid.
     * @throws \LogicException            When no site mapper is configured.
     * @throws QuotaExceededException    When the known quota cannot cover the mapping or page extractions.
     * @throws RateLimitedException      When rate limiting is active or the API returns HTTP 429.
     * @throws ExtractionFailedException When mapping or JSON extraction fails.
     */
    public function extractJobsFromSite(
        string $url,
        int $maxPages = 10,
        ?string $search = self::DEFAULT_SITE_MAP_SEARCH,
        ?string $urlRegex = null,
        ?string $excludeUrlRegex = null,
        array $schema = self::DEFAULT_JOB_SCHEMA,
        ?string $instructions = null,
    ): array {
        if ($maxPages < 1 || $maxPages > self::MAX_PAGES_PER_SITE) {
            throw new \InvalidArgumentException(\sprintf(
                'maxPages must be between 1 and %d.',
                self::MAX_PAGES_PER_SITE,
            ));
        }

        if (null !== $search && (strlen($search) < 2 || strlen($search) > 200)) {
            throw new \InvalidArgumentException('search must contain between 2 and 200 characters.');
        }

        foreach (['urlRegex' => $urlRegex, 'excludeUrlRegex' => $excludeUrlRegex] as $name => $pattern) {
            if (null !== $pattern && strlen($pattern) > 256) {
                throw new \InvalidArgumentException(\sprintf('%s must not exceed 256 characters.', $name));
            }
        }

        if (null === $this->siteMapRequester) {
            throw new \LogicException('Site mapping requires the SDK client or a SiteMapRequesterInterface.');
        }

        $url = $this->urlValidator->validate($url);
        $domain = parse_url($url, PHP_URL_HOST);

        if (!\is_string($domain) || '' === $domain) {
            throw new InvalidUrlException('The site URL must contain a valid host.');
        }

        $this->assertQuotaAvailable(null === $search ? 1 : 2);

        try {
            $response = $this->siteMapRequester->mapUrls(
                domain: $domain,
                maxLinks: $maxPages,
                search: $search,
                urlRegex: $urlRegex,
                excludeUrlRegex: $excludeUrlRegex,
            );
        } catch (APIException $e) {
            $this->throwApiException($e, $url, 'site map');
        }

        $this->quotaTracker->observe(isset($response->keyMetadata) ? $response->keyMetadata : null);

        $pageUrls = [];

        foreach ($response->urls as $mappedPage) {
            $mappedUrl = $this->urlValidator->validate($mappedPage->url);
            $mappedHost = parse_url($mappedUrl, PHP_URL_HOST);

            if (!\is_string($mappedHost) || !self::sameSiteHost($domain, $mappedHost)) {
                throw new ExtractionFailedException(\sprintf(
                    'Context.dev returned a URL outside the mapped site "%s".',
                    self::safeUrlLabel($url),
                ));
            }

            $pageUrls[$mappedUrl] = true;

            if (\count($pageUrls) >= $maxPages) {
                break;
            }
        }

        if ([] === $pageUrls) {
            throw new ExtractionFailedException(\sprintf(
                'Context.dev did not find any pages on "%s".',
                self::safeUrlLabel($url),
            ));
        }

        if (true === (isset($response->partial) ? $response->partial : null)) {
            \trigger_error(
                \sprintf('Context.dev returned a partial URL map for "%s"; extraction may be incomplete.', self::safeUrlLabel($url)),
                E_USER_WARNING,
            );
        }

        $this->assertQuotaAvailable(\count($pageUrls) * QuotaTracker::ESTIMATED_CREDITS_PER_REQUEST);

        $jobsByIdentity = [];

        foreach (array_keys($pageUrls) as $pageUrl) {
            $pageJobs = $this->extractJobs(
                url: $pageUrl,
                schema: $schema,
                instructions: $instructions,
            );
            $singleJobPage = 1 === \count($pageJobs);

            foreach ($pageJobs as $job) {
                $jobLink = $job['link'] ?? null;

                if ($singleJobPage && (!\is_string($jobLink) || '' === \trim($jobLink))) {
                    $job['link'] = $pageUrl;
                }

                $identity = self::jobIdentity($job);

                if (!isset($jobsByIdentity[$identity])) {
                    $jobsByIdentity[$identity] = $job;

                    continue;
                }

                foreach ($job as $field => $value) {
                    if (null !== $value && '' !== $value) {
                        $jobsByIdentity[$identity][$field] = $value;
                    }
                }
            }
        }

        return array_values($jobsByIdentity);
    }

    /**
     * Low-level scrape: returns the raw WebScrapeResponse so you can access
     * markdown, metadata, screenshot, etc. in addition to the JSON output.
     *
     * Uses PHP 8.1+ named arguments against the official SDK signature.
     *
     * @param array<string, mixed> $schema
     *
     * @throws InvalidUrlException       When the URL is not a valid public http(s) URL.
     * @throws QuotaExceededException    When the known quota cannot cover the request.
     * @throws RateLimitedException      When rate limiting is active or the API returns HTTP 429.
     * @throws ExtractionFailedException When the underlying API call fails.
     */
    public function scrape(
        string $url,
        array $schema = self::DEFAULT_JOB_SCHEMA,
        ?string $instructions = null,
        bool $includeMarkdown = false,
    ): WebScrapeResponse {
        $url = $this->urlValidator->validate($url);
        $this->assertQuotaAvailable();

        try {
            $response = $this->requester->scrape(
                url: $url,
                schema: $schema,
                instructions: $instructions ?? self::EXTRACTION_INSTRUCTIONS,
                includeMarkdown: $includeMarkdown,
            );

            $this->quotaTracker->observe(isset($response->keyMetadata) ? $response->keyMetadata : null);

            return $response;
        } catch (APIException $e) {
            $this->throwApiException($e, $url, 'scrape');
        }
    }

    /**
     * Validates and normalizes the `json.data` payload of a scrape response into a flat job list.
     *
     * @return list<array<string, mixed>>
     *
     * @throws ExtractionFailedException When the JSON output was not produced or malformed.
     */
    public static function parseJobsFrom(WebScrapeResponse $response, string $url): array
    {
        if (!$response->json->requested || false === $response->json->success) {
            throw new ExtractionFailedException(\sprintf(
                'Context.dev could not produce JSON for "%s" (error: %s, message: %s).',
                self::safeUrlLabel($url),
                $response->json->errorCode ?? 'unknown',
                ContentSanitizer::redactSecrets($response->json->message ?? 'no message'),
            ));
        }

        /** @var array<array-key, mixed> $data */
        $data = $response->json->data ?? [];

        // Tolerate schemas that return the list at the root instead of under "jobs".
        $jobs = $data['jobs'] ?? (\array_is_list($data) ? $data : []);

        if (!\is_array($jobs)) {
            throw new ExtractionFailedException(\sprintf(
                'Context.dev returned malformed job data for "%s".',
                self::safeUrlLabel($url),
            ));
        }

        $jobs = \array_filter(
            $jobs,
            static fn(mixed $job): bool => \is_array($job) && isset($job['title']),
        );

        /** @var list<array<string, mixed>> $jobs */
        $jobs = \array_values($jobs);

        return (new ContentSanitizer())->sanitizeJobs($jobs);
    }

    /**
     * Returns the quota state accumulated from successful API responses.
     */
    public function getQuotaTracker(): QuotaTracker
    {
        return $this->quotaTracker;
    }

    /**
     * @param array<string, mixed> $securityConfig
     *
     * @return list<string>
     */
    private static function configuredHosts(array $securityConfig, string $key): array
    {
        $hosts = $securityConfig[$key] ?? [];

        if (!\is_array($hosts)) {
            throw new \InvalidArgumentException(\sprintf('Security option "%s" must be a list of host strings.', $key));
        }

        $validatedHosts = [];

        foreach ($hosts as $host) {
            if (!\is_string($host)) {
                throw new \InvalidArgumentException(\sprintf('Security option "%s" must be a list of host strings.', $key));
            }

            $validatedHosts[] = $host;
        }

        return $validatedHosts;
    }

    private function assertQuotaAvailable(int $creditsRequired = QuotaTracker::ESTIMATED_CREDITS_PER_REQUEST): void
    {
        $remaining = $this->quotaTracker->remaining();

        if ($this->quotaTracker->isExhausted($creditsRequired) || ($this->blockOnLowQuota && $this->quotaTracker->isLow())) {
            throw new QuotaExceededException(
                \sprintf(
                    'Context.dev quota cannot cover the estimated %d-credit operation. Credits remaining: %d.',
                    $creditsRequired,
                    $remaining ?? 0,
                ),
                $remaining,
            );
        }

        $waitSeconds = $this->quotaTracker->waitSeconds();

        if ($waitSeconds > 0) {
            throw new RateLimitedException(
                \sprintf('Context.dev rate limit backoff is active for %.1f more seconds.', $waitSeconds),
                $waitSeconds,
            );
        }
    }

    private function throwApiException(APIException $exception, string $url, string $operation): never
    {
        $status = $exception->status ?? $exception->response?->getStatusCode() ?? $exception->getCode();

        if (429 === $status) {
            $this->quotaTracker->noteRateLimited($exception->response?->getHeaderLine('Retry-After'));

            throw new RateLimitedException(
                \sprintf(
                    'Context.dev rate limit reached during %s. Retry after %.1f seconds.',
                    $operation,
                    $this->quotaTracker->waitSeconds(),
                ),
                $this->quotaTracker->waitSeconds(),
                $exception,
            );
        }

        throw new ExtractionFailedException(
            \sprintf(
                'Context.dev %s failed for "%s": %s',
                $operation,
                self::safeUrlLabel($url),
                ContentSanitizer::redactSecrets($exception->getMessage()),
            ),
            (int) $status,
            $exception,
        );
    }

    private static function sameSiteHost(string $first, string $second): bool
    {
        $normalize = static fn(string $host): string => str_starts_with(strtolower($host), 'www.')
            ? substr(strtolower($host), 4)
            : strtolower($host);

        return $normalize($first) === $normalize($second);
    }

    /**
     * @param array<string, mixed> $job
     */
    private static function jobIdentity(array $job): string
    {
        $link = $job['link'] ?? null;

        if (\is_string($link) && '' !== \trim($link)) {
            return 'link:' . strtolower(rtrim($link, '/'));
        }

        $identity = [];

        foreach (['title', 'company', 'location'] as $field) {
            $value = $job[$field] ?? null;
            $identity[] = \is_string($value) ? strtolower(trim($value)) : '';
        }

        return 'details:' . implode('|', $identity);
    }

    private static function safeUrlLabel(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return \is_string($host) ? $host : '(invalid URL)';
    }
}
