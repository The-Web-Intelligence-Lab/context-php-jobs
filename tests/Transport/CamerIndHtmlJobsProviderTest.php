<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Transport;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use WIL\ContextJobs\Transport\CamerIndHtmlJobsProvider;

final class CamerIndHtmlJobsProviderTest extends TestCase
{
    public function testExtractsPublicJobPostingJsonLd(): void
    {
        /** @var \ArrayObject<int, RequestInterface> $requests */
        $requests = new \ArrayObject();
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], self::jobPage()),
        ]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use ($requests): RequestInterface {
            $requests->append($request);
            return $request;
        }));

        $provider = new CamerIndHtmlJobsProvider(
            new Client(['handler' => $stack]),
            'ContextJobsTest/1.0',
        );
        $jobs = $provider->extractJobs('https://www.camerind.com/offres/test-a006d308-8dad-4b6d-8613-549d2313cbd2', 10);

        self::assertSame('Ingénieur réseaux', $jobs[0]['title']);
        self::assertSame('Areko Group', $jobs[0]['company']);
        self::assertSame('Douala, Cameroon', $jobs[0]['location']);
        self::assertSame('https://www.camerind.com/offres/test-a006d308-8dad-4b6d-8613-549d2313cbd2', $jobs[0]['link']);
        self::assertSame('ContextJobsTest/1.0', $requests[0]->getHeaderLine('User-Agent'));
    }

    public function testFollowsOfferLinksFromAPublicListingPage(): void
    {
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '<a href="/offres/test-a006d308-8dad-4b6d-8613-549d2313cbd2">Offer</a>'),
            new Response(200, [], self::jobPage()),
        ]));
        $provider = new CamerIndHtmlJobsProvider(new Client(['handler' => $stack]));

        $jobs = $provider->extractJobs('https://www.camerind.com/search?q=dev', 1);

        self::assertCount(1, $jobs);
        self::assertSame('Ingénieur réseaux', $jobs[0]['title']);
    }

    private static function jobPage(): string
    {
        return '<script type="application/ld+json">' . json_encode([
            '@context' => 'https://schema.org',
            '@type' => 'JobPosting',
            'title' => 'Ingénieur réseaux',
            'description' => '<p>Profil recherché.</p>',
            'datePosted' => '2026-12-10',
            'employmentType' => 'FULL_TIME',
            'url' => 'https://www.camerind.com/offres/test-a006d308-8dad-4b6d-8613-549d2313cbd2',
            'hiringOrganization' => ['name' => 'Areko Group'],
            'jobLocation' => ['address' => ['addressLocality' => 'Douala', 'addressCountry' => 'Cameroon']],
        ], JSON_THROW_ON_ERROR) . '</script>';
    }
}
