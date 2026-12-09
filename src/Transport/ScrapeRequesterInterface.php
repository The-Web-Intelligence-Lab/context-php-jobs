<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Transport;

use ContextDev\Web\WebScrapeResponse;

/**
 * Minimal abstraction over the Context.dev "web.scrape" endpoint.
 *
 * The package talks to this interface instead of the concrete SDK service,
 * which makes the whole extraction pipeline unit-testable with a fake
 * requester (no network, no API key) while the production implementation
 * ({@see SdkScrapeRequester}) delegates to the official SDK using PHP 8.1
 * named arguments.
 */
interface ScrapeRequesterInterface
{
    /**
     * Performs one scrape request and returns the raw SDK response object.
     *
     * Implementations may throw any `ContextDev\Core\Exceptions\APIException`
     * subclass on transport / HTTP errors; {@see \WIL\ContextJobs\ContextJobsClient}
     * is responsible for translating them into package exceptions.
     *
     * @param array<string, mixed> $schema       JSON Schema for the structured output.
     * @param string               $instructions Extraction guidance sent with the schema.
     * @param bool                 $includeMarkdown Whether to also request a Markdown rendering.
     * @param array{timeout?: float|null, maxRetries?: int|null}|null $options Per-request transport options.
     */
    public function scrape(
        string $url,
        array $schema,
        string $instructions,
        bool $includeMarkdown,
        ?array $options = null,
    ): WebScrapeResponse;
}
