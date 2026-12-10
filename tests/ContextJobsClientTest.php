<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests;

use ContextDev\Core\Exceptions\APIStatusException;
use ContextDev\Client;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use WIL\ContextJobs\ContextJobsClient;
use WIL\ContextJobs\Exception\ExtractionFailedException;
use WIL\ContextJobs\Exception\InvalidUrlException;
use WIL\ContextJobs\Exception\QuotaExceededException;
use WIL\ContextJobs\Exception\RateLimitedException;
use WIL\ContextJobs\Quota\QuotaTracker;
use WIL\ContextJobs\Tests\Support\FakeScrapeRequester;
use WIL\ContextJobs\Tests\Support\FakeSiteMapRequester;
use WIL\ContextJobs\Tests\Support\MapResponseFactory;
use WIL\ContextJobs\Tests\Support\ScrapeResponseFactory;

final class ContextJobsClientTest extends TestCase
{
    public function testCanConstructTheSdkClientWithAnApiKey(): void
    {
        $client = new ContextJobsClient(apiKey: 'test-key');

        self::assertNull($client->getQuotaTracker()->remaining());
    }

    public function testKeepsSupportForInjectingTheOfficialSdkClient(): void
    {
        $sdk = new Client(apiKey: 'test-key');
        $client = new ContextJobsClient(sdk: $sdk);

        self::assertNull($client->getQuotaTracker()->remaining());
    }

    public function testExtractJobsValidatesTracksQuotaAndSanitizesContent(): void
    {
        $requester = new FakeScrapeRequester(ScrapeResponseFactory::success(
            data: ['jobs' => [[
                'title' => '=SUM(1,2)',
                'company' => 'Acme',
                'description' => 'Contact us with sk-test-12345',
            ]]],
            creditsRemaining: 5,
        ));
        $warnings = [];
        $tracker = new QuotaTracker(
            lowCreditThreshold: 10,
            logger: static function (string $warning) use (&$warnings): void {
                $warnings[] = $warning;
            },
        );
        $client = new ContextJobsClient(requester: $requester, quotaTracker: $tracker);

        $jobs = $client->extractJobs(' https://8.8.8.8/jobs ');

        self::assertSame("'=SUM(1,2)", $jobs[0]['title']);
        self::assertSame('Acme', $jobs[0]['company']);
        self::assertStringContainsString('[REDACTED]', $jobs[0]['description']);
        self::assertSame(5, $client->getQuotaTracker()->remaining());
        self::assertCount(1, $warnings);
        self::assertSame('https://8.8.8.8/jobs', $requester->calls[0]['url']);
    }

    public function testExtractJobsHandlesScrapeResponseWithoutOptionalKeyMetadata(): void
    {
        $response = ScrapeResponseFactory::success(data: ['jobs' => [['title' => 'Software Engineer']]]);
        $payload = $response->toProperties();
        unset($payload['keyMetadata']);
        $responseWithoutKeyMetadata = \ContextDev\Web\WebScrapeResponse::fromArray($payload);
        $client = new ContextJobsClient(requester: new FakeScrapeRequester($responseWithoutKeyMetadata));

        $jobs = $client->extractJobs('https://8.8.8.8/jobs');

        self::assertCount(1, $jobs);
        self::assertSame('Software Engineer', $jobs[0]['title']);
    }

    public function testExtractJobsFromSiteMapsAndScrapesSeveralPages(): void
    {
        $firstPage = ScrapeResponseFactory::success(
            data: ['jobs' => [[
                'title' => 'Senior Engineer',
                'company' => 'Acme',
                'link' => 'https://8.8.8.8/jobs/1',
            ]]],
            creditsRemaining: 43,
            creditsConsumed: 5,
        );
        $secondPage = ScrapeResponseFactory::success(
            data: ['jobs' => [
                [
                    'title' => 'Senior Engineer',
                    'company' => 'Acme',
                    'link' => 'https://8.8.8.8/jobs/1',
                    'description' => 'A detailed role description.',
                ],
                [
                    'title' => 'Data Engineer',
                    'company' => 'Example Inc.',
                    'link' => 'https://8.8.8.8/jobs/2',
                ],
            ]],
            creditsRemaining: 38,
            creditsConsumed: 5,
        );
        $scrapeRequester = new FakeScrapeRequester(
            response: $firstPage,
            responses: [$firstPage, $secondPage],
        );
        $mapRequester = new FakeSiteMapRequester(MapResponseFactory::success(
            urls: ['https://8.8.8.8/jobs/1', 'https://8.8.8.8/jobs/2'],
            creditsRemaining: 48,
            creditsConsumed: 2,
        ));
        $client = new ContextJobsClient(
            requester: $scrapeRequester,
            siteMapRequester: $mapRequester,
        );

        $jobs = $client->extractJobsFromSite(
            url: 'https://8.8.8.8/',
            maxPages: 2,
            search: 'software engineering jobs',
            urlRegex: '/jobs/',
            excludeUrlRegex: '/archive/',
        );

        self::assertCount(2, $jobs);
        self::assertSame('A detailed role description.', $jobs[0]['description']);
        self::assertSame('8.8.8.8', $mapRequester->calls[0]['domain']);
        self::assertSame(2, $mapRequester->calls[0]['maxLinks']);
        self::assertSame('software engineering jobs', $mapRequester->calls[0]['search']);
        self::assertSame('/jobs/', $mapRequester->calls[0]['urlRegex']);
        self::assertSame('/archive/', $mapRequester->calls[0]['excludeUrlRegex']);
        self::assertSame([
            'https://8.8.8.8/jobs/1',
            'https://8.8.8.8/jobs/2',
        ], array_column($scrapeRequester->calls, 'url'));
        self::assertSame(
            ['number', 'null'],
            $scrapeRequester->calls[0]['schema']['properties']['jobs']['items']['properties']['salary_min']['type'],
        );
        self::assertSame(38, $client->getQuotaTracker()->remaining());
        self::assertSame(12, $client->getQuotaTracker()->snapshot()['creditsConsumed']);
    }

    public function testExtractJobsFromSiteHandlesMapResponseWithoutOptionalPartialField(): void
    {
        $mapResponse = \ContextDev\Web\WebMapURLsResponse::fromArray([
            'domain' => '8.8.8.8',
            'requestID' => 'test-map-request-id',
            'success' => true,
            'urls' => [['url' => 'https://8.8.8.8/jobs/1']],
            'keyMetadata' => ['creditsConsumed' => 1, 'creditsRemaining' => 49],
        ]);
        $client = new ContextJobsClient(
            requester: new FakeScrapeRequester(ScrapeResponseFactory::success(
                data: ['jobs' => [['title' => 'Software Engineer']]],
            )),
            siteMapRequester: new FakeSiteMapRequester($mapResponse),
        );

        $jobs = $client->extractJobsFromSite('https://8.8.8.8/');

        self::assertCount(1, $jobs);
        self::assertSame('Software Engineer', $jobs[0]['title']);
    }

    public function testExtractJobsFromSiteHandlesMapResponseWithoutOptionalKeyMetadata(): void
    {
        $mapResponse = \ContextDev\Web\WebMapURLsResponse::fromArray([
            'domain' => '8.8.8.8',
            'requestID' => 'test-map-request-id',
            'success' => true,
            'urls' => [['url' => 'https://8.8.8.8/jobs/1']],
            'partial' => false,
        ]);
        $client = new ContextJobsClient(
            requester: new FakeScrapeRequester(ScrapeResponseFactory::success(
                data: ['jobs' => [['title' => 'Software Engineer']]],
            )),
            siteMapRequester: new FakeSiteMapRequester($mapResponse),
        );

        $jobs = $client->extractJobsFromSite('https://8.8.8.8/');

        self::assertCount(1, $jobs);
        self::assertSame('Software Engineer', $jobs[0]['title']);
    }

    public function testExtractJobsFromSiteRejectsMappedUrlsOutsideTheSite(): void
    {
        $scrapeRequester = new FakeScrapeRequester(ScrapeResponseFactory::success(data: ['jobs' => []]));
        $mapRequester = new FakeSiteMapRequester(MapResponseFactory::success(
            urls: ['https://1.1.1.1/jobs/'],
        ));
        $client = new ContextJobsClient(
            requester: $scrapeRequester,
            siteMapRequester: $mapRequester,
        );

        $this->expectException(ExtractionFailedException::class);
        $client->extractJobsFromSite('https://8.8.8.8/');
    }

    public function testExtractJobsFromSiteChecksTheWholePageBudgetBeforeScraping(): void
    {
        $scrapeRequester = new FakeScrapeRequester(ScrapeResponseFactory::success(data: ['jobs' => []]));
        $mapRequester = new FakeSiteMapRequester(MapResponseFactory::success(
            urls: ['https://8.8.8.8/jobs/1', 'https://8.8.8.8/jobs/2'],
            creditsRemaining: 9,
            creditsConsumed: 2,
        ));
        $tracker = new QuotaTracker();
        $tracker->observe(['creditsConsumed' => 0, 'creditsRemaining' => 11]);
        $client = new ContextJobsClient(
            requester: $scrapeRequester,
            siteMapRequester: $mapRequester,
            quotaTracker: $tracker,
        );

        try {
            $client->extractJobsFromSite('https://8.8.8.8/', maxPages: 2);
            self::fail('Expected the page-extraction budget check to prevent scraping.');
        } catch (QuotaExceededException) {
            self::assertCount(0, $scrapeRequester->calls);
        }

        self::assertCount(0, $scrapeRequester->calls);
    }

    public function testExtractJobsFromSiteRejectsInvalidPageLimitBeforeMapping(): void
    {
        $mapRequester = new FakeSiteMapRequester(MapResponseFactory::success(urls: []));
        $client = new ContextJobsClient(
            requester: new FakeScrapeRequester(ScrapeResponseFactory::success(data: ['jobs' => []])),
            siteMapRequester: $mapRequester,
        );

        try {
            $client->extractJobsFromSite('https://8.8.8.8/', maxPages: 0);
            self::fail('Expected an invalid page limit to be rejected.');
        } catch (\InvalidArgumentException) {
            self::assertCount(0, $mapRequester->calls);
        }
    }

    public function testForwardsSchemaInstructionsAndMarkdownOption(): void
    {
        $requester = new FakeScrapeRequester(ScrapeResponseFactory::success(data: ['jobs' => []]));
        $client = new ContextJobsClient(requester: $requester);

        $client->scrape(
            url: 'https://8.8.8.8/jobs',
            schema: ['type' => 'object'],
            instructions: 'Only return engineering roles.',
            includeMarkdown: true,
        );

        self::assertSame(['type' => 'object'], $requester->calls[0]['schema']);
        self::assertSame('Only return engineering roles.', $requester->calls[0]['instructions']);
        self::assertTrue($requester->calls[0]['includeMarkdown']);
    }

    public function testRejectsAnUnsafeUrlBeforeCallingTheRequester(): void
    {
        $requester = new FakeScrapeRequester(ScrapeResponseFactory::success(data: ['jobs' => []]));
        $client = new ContextJobsClient(requester: $requester);

        $this->expectException(InvalidUrlException::class);
        $client->extractJobs('http://127.0.0.1/admin');
    }

    public function testUsesConfiguredHostDenyList(): void
    {
        $requester = new FakeScrapeRequester(ScrapeResponseFactory::success(data: ['jobs' => []]));
        $client = new ContextJobsClient(
            requester: $requester,
            securityConfig: ['denyList' => ['example.com']],
        );

        $this->expectException(InvalidUrlException::class);
        $client->extractJobs('https://jobs.example.com');
    }

    public function testThrowsQuotaExceededBeforeCallingRequesterWhenBalanceIsEmpty(): void
    {
        $requester = new FakeScrapeRequester(ScrapeResponseFactory::success(data: ['jobs' => []]));
        $tracker = new QuotaTracker();
        $tracker->observe(['creditsConsumed' => 1, 'creditsRemaining' => 0]);
        $client = new ContextJobsClient(requester: $requester, quotaTracker: $tracker);

        try {
            $client->extractJobs('https://8.8.8.8/jobs');
            self::fail('Expected exhausted quota to prevent another request.');
        } catch (QuotaExceededException $exception) {
            self::assertSame(0, $exception->creditsRemaining);
        }

        self::assertCount(0, $requester->calls);
    }

    public function testCanBlockRequestsAtTheConfiguredLowQuotaThreshold(): void
    {
        $requester = new FakeScrapeRequester(ScrapeResponseFactory::success(data: ['jobs' => []]));
        $tracker = new QuotaTracker(lowCreditThreshold: 5);
        $tracker->observe(['creditsConsumed' => 1, 'creditsRemaining' => 4]);
        $client = new ContextJobsClient(
            requester: $requester,
            quotaTracker: $tracker,
            blockOnLowQuota: true,
        );

        $this->expectException(QuotaExceededException::class);
        $client->extractJobs('https://8.8.8.8/jobs');
    }

    public function testMapsRateLimitResponseAndHonorsRetryAfterOnNextCall(): void
    {
        $request = new Request('POST', 'https://api.context.dev/v1/web/scrape');
        $response = new Response(429, ['Retry-After' => '30'], '{}');
        $apiException = APIStatusException::from($request, $response);
        $requester = new FakeScrapeRequester(ScrapeResponseFactory::success(data: ['jobs' => []]), $apiException);
        $tracker = new QuotaTracker();
        $client = new ContextJobsClient(requester: $requester, quotaTracker: $tracker);

        try {
            $client->extractJobs('https://8.8.8.8/jobs');
            self::fail('Expected a rate-limit exception.');
        } catch (RateLimitedException $exception) {
            self::assertGreaterThan(0, $exception->retryAfterSeconds);
            self::assertSame($apiException, $exception->getPrevious());
        }

        $this->expectException(RateLimitedException::class);
        $client->extractJobs('https://8.8.8.8/jobs');
    }

    public function testWrapsOtherSdkErrorsWithoutLeakingSecretsOrQueryStrings(): void
    {
        $apiException = APIStatusException::from(
            new Request('POST', 'https://api.context.dev/v1/web/scrape'),
            new Response(401, [], '{}'),
            message: 'Invalid key sk-abcdefghij',
        );
        $requester = new FakeScrapeRequester(ScrapeResponseFactory::success(data: ['jobs' => []]), $apiException);
        $client = new ContextJobsClient(requester: $requester);

        try {
            $client->extractJobs('https://8.8.8.8/jobs?token=private-value');
            self::fail('Expected an extraction exception.');
        } catch (ExtractionFailedException $exception) {
            self::assertSame($apiException, $exception->getPrevious());
            self::assertStringNotContainsString('private-value', $exception->getMessage());
            self::assertStringNotContainsString('sk-abcdefghij', $exception->getMessage());
        }
    }

    public function testThrowsWhenTheApiDoesNotProduceJson(): void
    {
        $requester = new FakeScrapeRequester(ScrapeResponseFactory::failedJson());
        $client = new ContextJobsClient(requester: $requester);

        $this->expectException(ExtractionFailedException::class);
        $client->extractJobs('https://8.8.8.8/jobs');
    }

    public function testRejectsMalformedJobsPayload(): void
    {
        $requester = new FakeScrapeRequester(ScrapeResponseFactory::success(data: ['jobs' => 'not-a-list']));
        $client = new ContextJobsClient(requester: $requester);

        $this->expectException(ExtractionFailedException::class);
        $client->extractJobs('https://8.8.8.8/jobs');
    }

    public function testRejectsConflictingRequesterAndSdkConfiguration(): void
    {
        $requester = new FakeScrapeRequester(ScrapeResponseFactory::success(data: ['jobs' => []]));

        $this->expectException(\InvalidArgumentException::class);
        new ContextJobsClient(apiKey: 'test-key', requester: $requester);
    }
}
