<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Support;

use ContextDev\Web\WebScrapeResponse;
use ContextDev\Web\WebScrapeResponse\Bytes;
use ContextDev\Web\WebScrapeResponse\CacheMetadata;
use ContextDev\Web\WebScrapeResponse\Changes;
use ContextDev\Web\WebScrapeResponse\Highlights;
use ContextDev\Web\WebScrapeResponse\HTML;
use ContextDev\Web\WebScrapeResponse\Images;
use ContextDev\Web\WebScrapeResponse\Json;
use ContextDev\Web\WebScrapeResponse\KeyMetadata;
use ContextDev\Web\WebScrapeResponse\Markdown;
use ContextDev\Web\WebScrapeResponse\Metadata;
use ContextDev\Web\WebScrapeResponse\Network;
use ContextDev\Web\WebScrapeResponse\Parsed;
use ContextDev\Web\WebScrapeResponse\Product;
use ContextDev\Web\WebScrapeResponse\Screenshot;

final class ScrapeResponseFactory
{
    /**
     * @param array<string, mixed>|null $data
     */
    public static function success(
        array|null $data,
        ?int $creditsRemaining = null,
        int $creditsConsumed = 1,
    ): WebScrapeResponse {
        $extra = [];
        if (class_exists(Changes::class)) {
            $extra['changes'] = Changes::with(data: null, requested: false, success: null);
        }
        if (class_exists(Network::class)) {
            $extra['network'] = Network::with(data: null, requested: false, success: null);
        }

        return WebScrapeResponse::with(
            ...$extra,
            bytes: Bytes::with(data: null, requested: false, success: null),
            cacheMetadata: CacheMetadata::with(ageMs: 0, status: 'miss'),
            highlights: Highlights::with(data: null, requested: false, success: null),
            html: HTML::with(data: null, requested: false, success: null),
            images: Images::with(data: null, requested: false, success: null),
            json: Json::with(data: $data, requested: true, success: true),
            markdown: Markdown::with(data: null, requested: false, success: null),
            metadata: Metadata::with(),
            parsed: Parsed::with(data: null, requested: false, success: null, type: 'custom'),
            product: Product::with(data: null, requested: false, success: null),
            profile: null,
            requestID: 'test-request-id',
            screenshot: Screenshot::with(data: null, requested: false, success: null),
            url: 'https://8.8.8.8/jobs',
            keyMetadata: null === $creditsRemaining
                ? null
                : KeyMetadata::with(creditsConsumed: $creditsConsumed, creditsRemaining: $creditsRemaining),
        );
    }

    public static function failedJson(): WebScrapeResponse
    {
        $response = self::success(data: null);

        return $response->withJson(Json::with(
            data: null,
            requested: true,
            success: false,
            errorCode: 'EXTRACTION_FAILED',
            message: 'The result could not be generated.',
        ));
    }
}
