<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Transport;

use ContextDev\Web\WebScrapeResponse;

interface ConfigurableScrapeRequesterInterface extends ScrapeRequesterInterface
{
    /**
     * Performs a scrape with browser rendering and cache options.
     *
     * @param array<string, mixed> $schema
     * @param string $instructions
     * @param bool $includeMarkdown
     * @param array{timeout?: float|null, maxRetries?: int|null}|null $options
     * @param int|string|null $waitFor Delay in milliseconds or CSS selector.
     * @param int|null $maxAgeMs Cache age in milliseconds; 0 forces a fresh fetch.
     */
    public function scrapeWithOptions(
        string $url,
        array $schema,
        string $instructions,
        bool $includeMarkdown,
        ?array $options = null,
        int|string|null $waitFor = null,
        ?int $maxAgeMs = null,
    ): WebScrapeResponse;
}
