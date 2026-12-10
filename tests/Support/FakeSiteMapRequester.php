<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Support;

use ContextDev\Web\WebMapURLsResponse;
use WIL\ContextJobs\Transport\SiteMapRequesterInterface;

final class FakeSiteMapRequester implements SiteMapRequesterInterface
{
    /** @var list<array{domain: string, maxLinks: int, search: string|null, urlRegex: string|null, excludeUrlRegex: string|null}> */
    public array $calls = [];

    /**
     * @param list<WebMapURLsResponse> $responses
     */
    public function __construct(
        private readonly WebMapURLsResponse $response,
        private readonly ?\Throwable $failure = null,
        private readonly array $responses = [],
    ) {}

    public function mapUrls(
        string $domain,
        int $maxLinks,
        ?string $search = null,
        ?string $urlRegex = null,
        ?string $excludeUrlRegex = null,
    ): WebMapURLsResponse {
        $this->calls[] = [
            'domain' => $domain,
            'maxLinks' => $maxLinks,
            'search' => $search,
            'urlRegex' => $urlRegex,
            'excludeUrlRegex' => $excludeUrlRegex,
        ];

        if (null !== $this->failure) {
            throw $this->failure;
        }

        return $this->responses[\count($this->calls) - 1] ?? $this->response;
    }
}
