<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Support;

use ContextDev\Web\WebMapURLsResponse;
use ContextDev\Web\WebMapURLsResponse\CacheMetadata;
use ContextDev\Web\WebMapURLsResponse\KeyMetadata;
use ContextDev\Web\WebMapURLsResponse\URL;

final class MapResponseFactory
{
    /**
     * @param list<string> $urls
     */
    public static function success(
        array $urls,
        ?int $creditsRemaining = null,
        int $creditsConsumed = 1,
        bool $partial = false,
    ): WebMapURLsResponse {
        $args = [
            'domain' => '8.8.8.8',
            'requestID' => 'test-map-request-id',
            'success' => true,
            'urls' => array_map(static fn(string $url): URL => URL::with(url: $url), $urls),
            'keyMetadata' => null === $creditsRemaining
                ? null
                : KeyMetadata::with(creditsConsumed: $creditsConsumed, creditsRemaining: $creditsRemaining),
            'partial' => $partial,
        ];
        if (class_exists(CacheMetadata::class)) {
            $args['cacheMetadata'] = CacheMetadata::with(ageMs: 0, status: 'miss');
        }

        return WebMapURLsResponse::with(...$args);
    }
}
