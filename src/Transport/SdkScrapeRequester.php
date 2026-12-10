<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Transport;

use ContextDev\Client;
use ContextDev\Web\WebScrapeResponse;

/**
 * Production requester: forwards calls to the official Context.dev SDK
 * (`$client->web->scrape(...)`) using named arguments exactly as documented
 * by context-dev/context-dev-php.
 */
final class SdkScrapeRequester implements ConfigurableScrapeRequesterInterface
{
    public function __construct(
        private readonly Client $client,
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
        $params = [
            'url' => $url,
            'formats' => $includeMarkdown
                ? ['json' => true, 'markdown' => true]
                : ['json' => true],
            'jsonParams' => [
                'schema' => $schema,
                'instructions' => $instructions,
            ],
        ];

        if (null !== $waitFor) {
            $params['sharedParams'] = ['waitFor' => $waitFor];
        }

        if (null !== $maxAgeMs) {
            $params['maxAgeMs'] = $maxAgeMs;
        }

        return $this->client->web->scrape(
            ...$params,
            requestOptions: null === $options ? null : $options,
        );
    }
}
