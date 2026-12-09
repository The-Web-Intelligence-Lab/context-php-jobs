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
     */
    public function __construct(
        ?Client $sdk = null,
        ?string $apiKey = null,
        array $securityConfig = [],
        ?ScrapeRequesterInterface $requester = null,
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

        $this->requester = $requester ?? new SdkScrapeRequester($sdk ?? new Client(apiKey: $apiKey));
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

            $this->quotaTracker->observe($response->keyMetadata);

            return $response;
        } catch (APIException $e) {
            $status = $e->status ?? $e->response?->getStatusCode() ?? $e->getCode();

            if (429 === $status) {
                $this->quotaTracker->noteRateLimited($e->response?->getHeaderLine('Retry-After'));

                throw new RateLimitedException(
                    \sprintf(
                        'Context.dev rate limit reached. Retry after %.1f seconds.',
                        $this->quotaTracker->waitSeconds(),
                    ),
                    $this->quotaTracker->waitSeconds(),
                    $e,
                );
            }

            throw new ExtractionFailedException(
                \sprintf(
                    'Context.dev scrape failed for "%s": %s',
                    self::safeUrlLabel($url),
                    ContentSanitizer::redactSecrets($e->getMessage()),
                ),
                (int) $status,
                $e,
            );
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

    private function assertQuotaAvailable(): void
    {
        $remaining = $this->quotaTracker->remaining();

        if ($this->quotaTracker->isExhausted() || ($this->blockOnLowQuota && $this->quotaTracker->isLow())) {
            throw new QuotaExceededException(
                \sprintf('Context.dev quota is insufficient. Credits remaining: %d.', $remaining ?? 0),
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

    private static function safeUrlLabel(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return \is_string($host) ? $host : '(invalid URL)';
    }
}
