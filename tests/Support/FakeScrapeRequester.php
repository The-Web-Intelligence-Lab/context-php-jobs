<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Support;

use ContextDev\Web\WebScrapeResponse;
use WIL\ContextJobs\Transport\ScrapeRequesterInterface;

final class FakeScrapeRequester implements ScrapeRequesterInterface
{
    /** @var list<array{url: string, schema: array<string, mixed>, instructions: string, includeMarkdown: bool, options: array<string, mixed>|null}> */
    public array $calls = [];

    public function __construct(
        private readonly WebScrapeResponse $response,
        private readonly ?\Throwable $failure = null,
    ) {}

    public function scrape(
        string $url,
        array $schema,
        string $instructions,
        bool $includeMarkdown,
        ?array $options = null,
    ): WebScrapeResponse {
        $this->calls[] = [
            'url' => $url,
            'schema' => $schema,
            'instructions' => $instructions,
            'includeMarkdown' => $includeMarkdown,
            'options' => $options,
        ];

        if (null !== $this->failure) {
            throw $this->failure;
        }

        return $this->response;
    }
}
