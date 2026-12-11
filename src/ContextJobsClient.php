<?php

declare(strict_types=1);

namespace WIL\ContextJobs;

use ContextDev\Client;
use ContextDev\Core\Exceptions\APIException;
use ContextDev\Web\WebMapURLsResponse;
use ContextDev\Web\WebScrapeResponse;
use WIL\ContextJobs\Exception\ExtractionFailedException;
use WIL\ContextJobs\Exception\InvalidUrlException;
use WIL\ContextJobs\Exception\QuotaExceededException;
use WIL\ContextJobs\Exception\RateLimitedException;
use WIL\ContextJobs\Quota\QuotaTracker;
use WIL\ContextJobs\Security\ContentSanitizer;
use WIL\ContextJobs\Security\UrlValidator;
use WIL\ContextJobs\Transport\ConfigurableScrapeRequesterInterface;
use WIL\ContextJobs\Transport\CamerIndJobsProvider;
use WIL\ContextJobs\Transport\CamerIndJobsProviderInterface;
use WIL\ContextJobs\Transport\CamerIndHtmlJobsProvider;
use WIL\ContextJobs\Transport\CamerIndHtmlJobsProviderInterface;
use WIL\ContextJobs\Transport\PhenixApplicationInfoResolver;
use WIL\ContextJobs\Transport\PhenixApplicationInfoResolverInterface;
use WIL\ContextJobs\Transport\PaginationLinkDiscoverer;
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

    private readonly CamerIndJobsProviderInterface $camerIndJobsProvider;

    private readonly CamerIndHtmlJobsProviderInterface $camerIndHtmlJobsProvider;

    private readonly PhenixApplicationInfoResolverInterface $phenixApplicationInfoResolver;

    private readonly PaginationLinkDiscoverer $paginationLinkDiscoverer;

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
                        'employment_type' => [
                            'type' => ['string', 'null'],
                            'description' => 'Employment or contract type, when stated.',
                        ],
                        'sector' => [
                            'type' => ['string', 'null'],
                            'description' => 'Industry or professional sector.',
                        ],
                        'deadline' => [
                            'type' => ['string', 'null'],
                            'description' => 'Application deadline, when stated.',
                        ],
                        'experience_years' => [
                            'type' => ['number', 'null'],
                            'description' => 'Required years of experience, when stated.',
                        ],
                        'education_level' => [
                            'type' => ['string', 'null'],
                            'description' => 'Required education level, when stated.',
                        ],
                        'skills' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'Skills or qualifications listed for the role.',
                        ],
                        'application_method' => [
                            'type' => ['string', 'null'],
                            'description' => 'How to apply for this specific job, such as email, external website, or platform form. Do not infer this from general site contact information.',
                        ],
                        'application_email' => [
                            'type' => ['string', 'null'],
                            'description' => 'Email address explicitly provided as the recipient for this job application, never a general website or company contact email.',
                        ],
                        'application_email_subject' => [
                            'type' => ['string', 'null'],
                            'description' => 'Subject prefilled for the job application email, when provided.',
                        ],
                        'application_email_body' => [
                            'type' => ['string', 'null'],
                            'description' => 'Body prefilled for the job application email, when provided.',
                        ],
                        'application_instructions' => [
                            'type' => ['string', 'null'],
                            'description' => 'Candidate-specific instructions for applying to this job.',
                        ],
                        'application_url' => [
                            'type' => ['string', 'null'],
                            'description' => 'Email or external destination for applying to this specific job.',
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
- Extract application instructions and destinations only when they belong to the specific job; never treat general site contact details as application contacts.
- Normalize dates to ISO 8601 (YYYY-MM-DD) when the page gives a concrete date; otherwise keep the raw text (e.g. "posted 3 days ago").
- Skip navigation links, ads and non-job content.
- If the page visibly contains a next-results link or additional pagination links, return their absolute URLs in next_page_url or pagination_urls. Do not return job-detail URLs as pagination URLs.
TXT;

    /**
     * @param Client|null $sdk An already-configured official SDK client.
     * @param string|null $apiKey API key used when the SDK client is created.
     * @param array<string, list<string>> $securityConfig
     * @param ScrapeRequesterInterface|null $requester Optional requester for testing or custom transports.
     * @param SiteMapRequesterInterface|null $siteMapRequester Optional site mapper for testing or custom transports.
     * @param CamerIndJobsProviderInterface|null $camerIndJobsProvider Optional direct provider for CamerInd job listings.
     * @param CamerIndHtmlJobsProviderInterface|null $camerIndHtmlJobsProvider Public HTML/JSON-LD fallback for CamerInd.
     * @param PhenixApplicationInfoResolverInterface|null $phenixApplicationInfoResolver Optional Phenix application resolver.
     */
    public function __construct(
        ?Client $sdk = null,
        ?string $apiKey = null,
        array $securityConfig = [],
        ?ScrapeRequesterInterface $requester = null,
        ?SiteMapRequesterInterface $siteMapRequester = null,
        ?QuotaTracker $quotaTracker = null,
        bool $blockOnLowQuota = false,
        ?CamerIndJobsProviderInterface $camerIndJobsProvider = null,
        ?PhenixApplicationInfoResolverInterface $phenixApplicationInfoResolver = null,
        ?CamerIndHtmlJobsProviderInterface $camerIndHtmlJobsProvider = null,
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
        $this->camerIndJobsProvider = $camerIndJobsProvider ?? new CamerIndJobsProvider();
        $this->camerIndHtmlJobsProvider = $camerIndHtmlJobsProvider ?? new CamerIndHtmlJobsProvider();
        $this->phenixApplicationInfoResolver = $phenixApplicationInfoResolver ?? new PhenixApplicationInfoResolver();
        $this->paginationLinkDiscoverer = new PaginationLinkDiscoverer();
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
     * @param int|string|null      $waitFor         Optional delay in milliseconds or CSS selector to wait for.
     * @param int|null             $maxAgeMs        Optional cache age in milliseconds; 0 forces a fresh fetch.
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
     *     application_method?: string|null,
     *     application_email?: string|null,
     *     application_email_subject?: string|null,
     *     application_email_body?: string|null,
     *     application_instructions?: string|null,
     *     application_url?: string|null,
     *     link?: string|null,
     * }>
     *
     * @throws InvalidUrlException       When the URL is not a valid public http(s) URL.
     * @throws QuotaExceededException    When the known quota cannot cover the request.
     * @throws RateLimitedException      When rate limiting is active or the API returns HTTP 429.
     * @throws ExtractionFailedException When the API call fails or the JSON output could not be produced.
     * @throws \LogicException            When a custom requester does not support scrape options.
     */
    public function extractJobs(
        string $url,
        array $schema = self::DEFAULT_JOB_SCHEMA,
        ?string $instructions = null,
        bool $includeMarkdown = false,
        int|string|null $waitFor = null,
        ?int $maxAgeMs = null,
    ): array {
        $response = $this->scrape(
            url: $url,
            schema: $schema,
            instructions: $instructions,
            includeMarkdown: $includeMarkdown,
            waitFor: $waitFor,
            maxAgeMs: $maxAgeMs,
        );

        $jobs = self::parseJobsFrom($response, $url);
        $jobs = $this->enrichApplicationInfo($url, $jobs);

        if ([] === $jobs) {
            self::warnForEmptyExtraction($url);
        }

        return $jobs;
    }

    /**
     * Maps a public site and extracts jobs from up to $maxPages mapped URLs.
     * CamerInd search and offer URLs use its public API directly; there,
     * $maxPages limits the number of offers returned instead.
     *
     * @param string               $url             Public site, search, or offer URL.
     * @param int                  $maxPages        Maximum pages to scrape, or CamerInd offers to return (1-100).
     * @param string|null          $search          Topic for URL mapping; used as CamerInd's query when its URL has no q/search.
     * @param string|null          $urlRegex        Optional RE2-compatible URL filter.
     * @param string|null          $excludeUrlRegex Optional RE2-compatible URL exclusion.
     * @param array<string, mixed> $schema          Optional JSON Schema for Context.dev job extraction.
     * @param string|null          $instructions    Optional Context.dev extraction guidance.
     * @param int|string|null      $waitFor         Optional Context.dev delay in milliseconds or CSS selector.
     * @param int|null             $maxAgeMs        Optional Context.dev cache age; 0 forces a fresh fetch.
     * @param bool                 $fallbackToUnfilteredMap Retry Context.dev mapping without a topic when empty.
     *
     * @return list<array<string, mixed>>
     *
     * @throws InvalidUrlException       When the site or a mapped URL is not a valid public HTTP(S) URL.
     * @throws \InvalidArgumentException When a page limit, search topic, or URL pattern is invalid.
     * @throws \LogicException            When the site mapper or scrape requester does not support this operation.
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
        int|string|null $waitFor = null,
        ?int $maxAgeMs = null,
        bool $fallbackToUnfilteredMap = true,
    ): array {
        $this->validateScrapeOptionsForRequester($waitFor, $maxAgeMs);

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

        $url = $this->urlValidator->validate($url);
        $domain = parse_url($url, PHP_URL_HOST);

        if (!\is_string($domain) || '' === $domain) {
            throw new InvalidUrlException('The site URL must contain a valid host.');
        }

        if ($this->camerIndJobsProvider->supports($url)) {
            $providerSearch = self::DEFAULT_SITE_MAP_SEARCH === $search ? null : $search;

            try {
                $jobs = $this->camerIndJobsProvider->extractJobs($url, $providerSearch, $maxPages);
            } catch (ExtractionFailedException $directException) {
                $jobs = $this->camerIndHtmlFallback($url, $maxPages, $directException);
            }

            if ([] === $jobs && $this->camerIndHtmlJobsProvider->supports($url)) {
                $jobs = $this->camerIndHtmlJobsProvider->extractJobs($url, $maxPages);
            }

            if ([] === $jobs) {
                \trigger_error(
                    \sprintf('CamerInd returned no active job listings for "%s".', self::safeUrlLabel($url)),
                    E_USER_WARNING,
                );
            }

            return $jobs;
        }

        if (null === $this->siteMapRequester) {
            throw new \LogicException('Site mapping requires the SDK client or a SiteMapRequesterInterface.');
        }

        $this->assertQuotaAvailable(null === $search ? 1 : 2);

        $response = $this->requestSiteMap($url, $domain, $maxPages, $search, $urlRegex, $excludeUrlRegex);
        $this->quotaTracker->observe(isset($response->keyMetadata) ? $response->keyMetadata : null);
        $pageUrls = $this->mappedPageUrls($response, $domain, $url, $maxPages);
        $usedBroadMapFallback = false;

        if ([] === $pageUrls && null !== $search && $fallbackToUnfilteredMap) {
            $this->assertQuotaAvailable(1);
            \trigger_error(
                \sprintf(
                    'Context.dev found no URLs for the topic search on "%s"; retrying site mapping without a topic.',
                    self::safeUrlLabel($url),
                ),
                E_USER_WARNING,
            );
            $response = $this->requestSiteMap($url, $domain, $maxPages, null, $urlRegex, $excludeUrlRegex);
            $this->quotaTracker->observe(isset($response->keyMetadata) ? $response->keyMetadata : null);
            $pageUrls = $this->mappedPageUrls($response, $domain, $url, $maxPages);
            $usedBroadMapFallback = true;
        }

        if ([] === $pageUrls) {
            throw new ExtractionFailedException(\sprintf(
                'Context.dev did not find any pages on "%s"%s.',
                self::safeUrlLabel($url),
                $usedBroadMapFallback ? ' with or without a topic search' : '',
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
        $queuedUrls = $pageUrls;
        $seenPageUrls = [];
        $pageExtractionSchema = self::schemaWithPagination($schema);

        while ([] !== $queuedUrls && \count($seenPageUrls) < $maxPages) {
            $pageUrl = array_shift($queuedUrls);

            if (isset($seenPageUrls[$pageUrl])) {
                continue;
            }

            $seenPageUrls[$pageUrl] = true;
            $pageResponse = $this->scrape(
                url: $pageUrl,
                schema: $pageExtractionSchema,
                instructions: $instructions,
                includeMarkdown: true,
                waitFor: $waitFor,
                maxAgeMs: $maxAgeMs,
            );
            [$pageJobs, $paginationUrls] = self::parseJobsAndPagination($pageResponse, $pageUrl);
            $paginationUrls = array_merge(
                $paginationUrls,
                $this->paginationLinkDiscoverer->discover($pageResponse->markdown->data ?? '', $pageUrl),
            );

            foreach ($paginationUrls as $paginationUrl) {
                $paginationUrl = $this->urlValidator->validate($paginationUrl);
                $paginationHost = parse_url($paginationUrl, PHP_URL_HOST);

                if (!\is_string($paginationHost) || !self::sameSiteHost($domain, $paginationHost)) {
                    throw new ExtractionFailedException(\sprintf(
                        'Context.dev returned a pagination URL outside the mapped site "%s".',
                        self::safeUrlLabel($url),
                    ));
                }

                if (!isset($seenPageUrls[$paginationUrl]) && !in_array($paginationUrl, $queuedUrls, true)) {
                    $queuedUrls[] = $paginationUrl;
                }
            }

            $singleJobPage = 1 === \count($pageJobs);

            foreach ($pageJobs as $job) {
                $jobLink = $job['link'] ?? null;

                if ($singleJobPage && (!\is_string($jobLink) || '' === \trim($jobLink))) {
                    $job['link'] = $pageUrl;
                }

                $jobUrl = \is_string($job['link'] ?? null) ? $job['link'] : $pageUrl;
                $job = $this->resolveApplicationInfo($jobUrl, $job);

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

        if ([] === $jobsByIdentity) {
            \trigger_error(
                \sprintf(
                    'Context.dev mapped %d page(s) on "%s" but extracted no jobs. Check whether those pages contain job details; try a direct URL, waitFor, or maxAgeMs: 0.',
                    \count($seenPageUrls),
                    self::safeUrlLabel($url),
                ),
                E_USER_WARNING,
            );
        }

        return array_values($jobsByIdentity);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function camerIndHtmlFallback(string $url, int $limit, ExtractionFailedException $directException): array
    {
        if (!$this->camerIndHtmlJobsProvider->supports($url)) {
            throw $directException;
        }

        try {
            $jobs = $this->camerIndHtmlJobsProvider->extractJobs($url, $limit);
        } catch (ExtractionFailedException) {
            throw $directException;
        }

        if ([] !== $jobs) {
            \trigger_error(
                sprintf('CamerInd direct extraction failed for "%s"; public HTML/JSON-LD fallback was used.', self::safeUrlLabel($url)),
                E_USER_WARNING,
            );
        }

        return $jobs;
    }

    /**
     * Low-level scrape: returns the raw WebScrapeResponse so you can access
     * markdown, metadata, screenshot, etc. in addition to the JSON output.
     *
     * Uses PHP 8.1+ named arguments against the official SDK signature.
     *
     * @param array<string, mixed> $schema
     * @param int|string|null      $waitFor Optional delay in milliseconds or CSS selector to wait for.
     * @param int|null             $maxAgeMs Optional cache age in milliseconds; 0 forces a fresh fetch.
     *
     * @throws InvalidUrlException       When the URL is not a valid public http(s) URL.
     * @throws QuotaExceededException    When the known quota cannot cover the request.
     * @throws RateLimitedException      When rate limiting is active or the API returns HTTP 429.
     * @throws ExtractionFailedException When the underlying API call fails.
     * @throws \LogicException            When a custom requester does not support scrape options.
     */
    public function scrape(
        string $url,
        array $schema = self::DEFAULT_JOB_SCHEMA,
        ?string $instructions = null,
        bool $includeMarkdown = false,
        int|string|null $waitFor = null,
        ?int $maxAgeMs = null,
    ): WebScrapeResponse {
        $this->validateScrapeOptionsForRequester($waitFor, $maxAgeMs);
        $url = $this->urlValidator->validate($url);

        $this->assertQuotaAvailable();

        try {
            $instructions ??= self::EXTRACTION_INSTRUCTIONS;

            if ($this->requester instanceof ConfigurableScrapeRequesterInterface) {
                $response = $this->requester->scrapeWithOptions(
                    url: $url,
                    schema: $schema,
                    instructions: $instructions,
                    includeMarkdown: $includeMarkdown,
                    waitFor: $waitFor,
                    maxAgeMs: $maxAgeMs,
                );
            } else {
                $response = $this->requester->scrape(
                    url: $url,
                    schema: $schema,
                    instructions: $instructions,
                    includeMarkdown: $includeMarkdown,
                );
            }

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
        [$jobs] = self::parseJobsAndPagination($response, $url);

        return $jobs;
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private static function parseJobsAndPagination(WebScrapeResponse $response, string $url): array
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

        $paginationUrls = [];
        $paginationCandidates = [];

        if (\is_string($data['next_page_url'] ?? null)) {
            $paginationCandidates[] = $data['next_page_url'];
        }

        if (\is_array($data['pagination_urls'] ?? null)) {
            $paginationCandidates = array_merge($paginationCandidates, $data['pagination_urls']);
        }

        foreach ($paginationCandidates as $candidate) {
            if (!\is_string($candidate) || '' === trim($candidate)) {
                continue;
            }

            $candidate = trim($candidate);

            if (!filter_var($candidate, FILTER_VALIDATE_URL)) {
                $candidate = self::resolveUrl($url, $candidate);
            }

            if (null !== $candidate && !in_array($candidate, $paginationUrls, true)) {
                $paginationUrls[] = $candidate;
            }
        }

        return [(new ContentSanitizer())->sanitizeJobs($jobs), $paginationUrls];
    }

    /** @param array<string, mixed> $schema */
    private static function schemaWithPagination(array $schema): array
    {
        $schema['properties'] ??= [];

        if (!\is_array($schema['properties'])) {
            return $schema;
        }

        $schema['properties']['next_page_url'] = [
            'type' => ['string', 'null'],
            'description' => 'Absolute URL of the next results page, if one is visibly available.',
        ];
        $schema['properties']['pagination_urls'] = [
            'type' => 'array',
            'items' => ['type' => 'string'],
            'description' => 'Absolute URLs of additional visible results pages, excluding job-detail links.',
        ];

        return $schema;
    }

    private static function resolveUrl(string $baseUrl, string $relativeUrl): ?string
    {
        if ('' === $relativeUrl || str_starts_with($relativeUrl, '#')) {
            return null;
        }

        $base = parse_url($baseUrl);

        if (!\is_array($base) || !\is_string($base['scheme'] ?? null) || !\is_string($base['host'] ?? null)) {
            return null;
        }

        if (str_starts_with($relativeUrl, '/')) {
            return $base['scheme'] . '://' . $base['host'] . $relativeUrl;
        }

        $path = rtrim(dirname((string) ($base['path'] ?? '/')), '/') . '/' . $relativeUrl;

        return $base['scheme'] . '://' . $base['host'] . '/' . ltrim($path, '/');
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

    private function requestSiteMap(
        string $url,
        string $domain,
        int $maxPages,
        ?string $search,
        ?string $urlRegex,
        ?string $excludeUrlRegex,
    ): WebMapURLsResponse {
        if (null === $this->siteMapRequester) {
            throw new \LogicException('Site mapping requires the SDK client or a SiteMapRequesterInterface.');
        }

        try {
            return $this->siteMapRequester->mapUrls(
                domain: $domain,
                maxLinks: $maxPages,
                search: $search,
                urlRegex: $urlRegex,
                excludeUrlRegex: $excludeUrlRegex,
            );
        } catch (APIException $e) {
            $this->throwApiException($e, $url, 'site map');
        }
    }

    /**
     * @return list<string>
     */
    private function mappedPageUrls(WebMapURLsResponse $response, string $domain, string $url, int $maxPages): array
    {
        $mappedCandidates = [];
        $seenUrls = [];
        $order = 0;

        foreach ($response->urls as $mappedPage) {
            $mappedUrl = $this->urlValidator->validate($mappedPage->url);
            $mappedHost = parse_url($mappedUrl, PHP_URL_HOST);

            if (!\is_string($mappedHost) || !self::sameSiteHost($domain, $mappedHost)) {
                throw new ExtractionFailedException(\sprintf(
                    'Context.dev returned a URL outside the mapped site "%s".',
                    self::safeUrlLabel($url),
                ));
            }

            if (isset($seenUrls[$mappedUrl])) {
                continue;
            }

            $seenUrls[$mappedUrl] = true;
            $mappedCandidates[] = [
                'url' => $mappedUrl,
                'priority' => self::mappedUrlPriority($mappedUrl, $url),
                'order' => $order++,
            ];
        }

        usort($mappedCandidates, static function (array $first, array $second): int {
            return ($first['priority'] <=> $second['priority'])
                ?: ($first['order'] <=> $second['order']);
        });

        return array_column(array_slice($mappedCandidates, 0, $maxPages), 'url');
    }

    private static function mappedUrlPriority(string $mappedUrl, string $requestedUrl): int
    {
        if (rtrim($mappedUrl, '/') === rtrim($requestedUrl, '/')) {
            return 0;
        }

        $query = parse_url($mappedUrl, PHP_URL_QUERY);
        $parameters = [];
        parse_str(\is_string($query) ? $query : '', $parameters);

        foreach (['page', 'p', 'pg'] as $key) {
            if (isset($parameters[$key]) && is_numeric($parameters[$key])) {
                return 10 + (int) $parameters[$key];
            }
        }

        $path = parse_url($mappedUrl, PHP_URL_PATH);

        if (\is_string($path) && 1 === preg_match('~/page/(\d+)(?:/|$)~i', $path, $matches)) {
            return 10 + (int) $matches[1];
        }

        return 5;
    }

    private static function validateScrapeOptions(int|string|null $waitFor, ?int $maxAgeMs): void
    {
        if ((\is_int($waitFor) && $waitFor < 0) || (\is_string($waitFor) && '' === \trim($waitFor))) {
            throw new \InvalidArgumentException('waitFor must be a non-negative delay in milliseconds or a non-empty CSS selector.');
        }

        if (null !== $maxAgeMs && $maxAgeMs < 0) {
            throw new \InvalidArgumentException('maxAgeMs must be a non-negative integer.');
        }
    }

    private static function warnForEmptyExtraction(string $url): void
    {
        \trigger_error(
            \sprintf(
                'Context.dev extracted no jobs from "%s". Inspect the returned page title, headings, and raw Markdown with scrape(includeMarkdown: true); the URL may be serving a landing/fallback page. waitFor and maxAgeMs only help with delayed or cached content.',
                self::safeUrlLabel($url),
            ),
            E_USER_WARNING,
        );
    }

    private function validateScrapeOptionsForRequester(int|string|null $waitFor, ?int $maxAgeMs): void
    {
        self::validateScrapeOptions($waitFor, $maxAgeMs);

        if (
            (null !== $waitFor || null !== $maxAgeMs)
            && !$this->requester instanceof ConfigurableScrapeRequesterInterface
        ) {
            throw new \LogicException('The configured scrape requester does not support waitFor or maxAgeMs.');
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

    /**
     * Adds application metadata for supported job-detail pages.
     *
     * @param list<array<string, mixed>> $jobs
     *
     * @return list<array<string, mixed>>
     */
    private function enrichApplicationInfo(string $sourceUrl, array $jobs): array
    {
        foreach ($jobs as $index => $job) {
            $jobUrl = $job['link'] ?? null;

            if (!\is_string($jobUrl) || '' === trim($jobUrl)) {
                if (1 !== \count($jobs)) {
                    continue;
                }

                $jobUrl = $sourceUrl;
            }

            $jobs[$index] = $this->resolveApplicationInfo($jobUrl, $job);
        }

        return $jobs;
    }

    /**
     * @param array<string, mixed> $job
     *
     * @return array<string, mixed>
     */
    private function resolveApplicationInfo(string $jobUrl, array $job): array
    {
        if (!$this->phenixApplicationInfoResolver->supports($jobUrl)) {
            return $job;
        }

        $jobUrl = $this->urlValidator->validate($jobUrl);

        foreach ([
            'application_method',
            'application_email',
            'application_email_subject',
            'application_email_body',
            'application_url',
        ] as $field) {
            unset($job[$field]);
        }

        foreach ($this->phenixApplicationInfoResolver->resolve($jobUrl) as $field => $value) {
            $job[$field] = ContentSanitizer::sanitizeValue($value);
        }

        return $job;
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
