<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Transport;

use ContextDev\Client;
use ContextDev\Web\WebMapURLsResponse;

final class SdkSiteMapRequester implements SiteMapRequesterInterface
{
    public function __construct(
        private readonly Client $client,
    ) {}

    public function mapUrls(
        string $domain,
        int $maxLinks,
        ?string $search = null,
        ?string $urlRegex = null,
        ?string $excludeUrlRegex = null,
    ): WebMapURLsResponse {
        return $this->client->web->mapUrls(
            domain: $domain,
            maxLinks: $maxLinks,
            search: $search,
            urlRegex: $urlRegex,
            excludeURLRegex: $excludeUrlRegex,
        );
    }
}
