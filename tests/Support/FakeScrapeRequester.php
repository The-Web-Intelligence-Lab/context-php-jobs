<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Support;

use ContextDev\Web\WebScrapeResponse;
use WIL\ContextJobs\Transport\ConfigurableScrapeRequesterInterface;

final class FakeScrapeRequester implements ConfigurableScrapeRequesterInterface
{
    /** @var list<array{url: string, schema: array<string, mixed>, instructions: string, includeMarkdown: bool, options: array<string, mixed>|null, waitFor: int|string|null, maxAgeMs: int|null}> */
    public array $calls = [];

    /**
     * @param list<WebScrapeResponse> $responses
     */
    public function __construct(
        private readonly WebScrapeResponse $response,
        private readonly ?\Throwable $failure = null,
        private readonly array $responses = [],
    ) {}

    public function scrape(
        string $url,
        array $schema,
        string $instructions,
        bool $includeMarkdown,
        ?array $options = null,
    ): WebScrapeResponse {
        return $this->scrapeWithOptions(
            url: $url,
            schema: $schema,
            instructions: $instructions,
            includeMarkdown: $includeMarkdown,
            options: $options,
        );
    }

    public function scrapeWithOptions(
        string $url,
        array $schema,
        string $instructions,
        bool $includeMarkdown,
        ?array $options = null,
        int|string|null $waitFor = null,
        ?int $maxAgeMs = null,
    ): WebScrapeResponse {
        $this->calls[] = [
            'url' => $url,
            'schema' => $schema,
            'instructions' => $instructions,
            'includeMarkdown' => $includeMarkdown,
            'options' => $options,
            'waitFor' => $waitFor,
            'maxAgeMs' => $maxAgeMs,
        ];

        if (null !== $this->failure) {
            throw $this->failure;
        }

        return $this->responses[\count($this->calls) - 1] ?? $this->response;
    }
}
