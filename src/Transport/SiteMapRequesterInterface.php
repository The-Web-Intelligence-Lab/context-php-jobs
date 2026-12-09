<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Transport;

use ContextDev\Web\WebMapURLsResponse;

interface SiteMapRequesterInterface
{
    /**
     * Discovers URLs on a domain, optionally ranked by topic or filtered by path.
     */
    public function mapUrls(
        string $domain,
        int $maxLinks,
        ?string $search = null,
        ?string $urlRegex = null,
        ?string $excludeUrlRegex = null,
    ): WebMapURLsResponse;
}
