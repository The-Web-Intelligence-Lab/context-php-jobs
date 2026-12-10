<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Transport;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use WIL\ContextJobs\Exception\ExtractionFailedException;
use WIL\ContextJobs\Transport\CamerIndJobsProvider;

final class CamerIndJobsProviderTest extends TestCase
{
    private const OFFER_ID = 'a006d308-8dad-4b6d-8613-549d2313cbd2';

    public function testSupportsOnlyCamerIndJobRoutes(): void
    {
        $provider = new CamerIndJobsProvider();

        self::assertTrue($provider->supports('https://www.camerind.com/search?q=engineer'));
        self::assertTrue($provider->supports('https://camerind.com/'));
        self::assertTrue($provider->supports('https://www.camerind.com/offres/offer-' . self::OFFER_ID));
        self::assertFalse($provider->supports('https://www.camerind.com/about'));
        self::assertFalse($provider->supports('https://example.com/search'));
    }

    public function testSearchesAndLoadsStructuredOfferDetailsUsingThePublicKey(): void
    {
        $http = self::httpClient([
            new Response(200, [], json_encode([
                'results' => [['id' => self::OFFER_ID]],
                'total' => 1,
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], self::homepage()),
            new Response(200, [], json_encode([self::offer()], JSON_THROW_ON_ERROR)),
        ]);
        $provider = new CamerIndJobsProvider($http['client']);

        $jobs = $provider->extractJobs(
            'https://www.camerind.com/search?q=ingenieur%20reseaux',
            null,
            3,
        );

        self::assertCount(1, $jobs);
        self::assertSame('Ingénieur Réseaux et Transmission', $jobs[0]['title']);
        self::assertSame('Areko Group', $jobs[0]['company']);
        self::assertSame('Douala, Littoral, Cameroon', $jobs[0]['location']);
        self::assertSame(250000, $jobs[0]['salary_min']);
        self::assertSame('2027-01-15', $jobs[0]['deadline']);
        self::assertSame(['Réseaux', 'Transmission'], $jobs[0]['skills']);
        self::assertSame(
            'https://www.camerind.com/offres/ingenieur-reseaux-et-transmission-' . self::OFFER_ID,
            $jobs[0]['link'],
        );

        $requests = $http['requests'];
        $searchBody = json_decode((string) $requests[0]->getBody(), true);
        self::assertSame('ingenieur reseaux', $searchBody['query']);
        self::assertSame(3, $searchBody['limit']);
        self::assertTrue($requests[2]->hasHeader('apikey'));
        self::assertFalse($requests[2]->hasHeader('Authorization'));
    }

    public function testReadsAJobDirectlyFromItsCamerIndOfferUrl(): void
    {
        $http = self::httpClient([
            new Response(200, [], self::homepage()),
            new Response(200, [], json_encode([self::offer()], JSON_THROW_ON_ERROR)),
        ]);
        $provider = new CamerIndJobsProvider($http['client']);

        $jobs = $provider->extractJobs(
            'https://www.camerind.com/offres/ingenieur-reseaux-et-transmission-' . self::OFFER_ID,
            null,
            10,
        );

        self::assertCount(1, $jobs);
        self::assertCount(2, $http['requests']);
        self::assertSame(
            'https://www.camerind.com/offres/ingenieur-reseaux-et-transmission-' . self::OFFER_ID,
            $jobs[0]['link'],
        );
    }

    public function testUsesTheSearchArgumentWhenTheUrlHasNoQuery(): void
    {
        $http = self::httpClient([
            new Response(200, [], json_encode(['results' => [], 'total' => 0], JSON_THROW_ON_ERROR)),
        ]);
        $provider = new CamerIndJobsProvider($http['client']);

        $jobs = $provider->extractJobs(
            'https://www.camerind.com/search',
            'administrateur systèmes',
            5,
        );

        self::assertSame([], $jobs);
        $searchBody = json_decode((string) $http['requests'][0]->getBody(), true);
        self::assertSame('administrateur systèmes', $searchBody['query']);
    }

    public function testReportsWhenThePublicKeyIsMissingFromTheHomepage(): void
    {
        $http = self::httpClient([
            new Response(200, [], '<html>Homepage changed</html>'),
        ]);
        $provider = new CamerIndJobsProvider($http['client']);

        $this->expectException(ExtractionFailedException::class);
        $provider->extractJobs(
            'https://www.camerind.com/offres/offer-' . self::OFFER_ID,
            null,
            1,
        );
    }

    /**
     * @param list<Response> $responses
     *
     * @return array{client: Client, requests: \ArrayObject<int, RequestInterface>}
     */
    private static function httpClient(array $responses): array
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $requests = new \ArrayObject();
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use ($requests): RequestInterface {
            $requests->append($request);

            return $request;
        }));

        return [
            'client' => new Client(['handler' => $stack]),
            'requests' => $requests,
        ];
    }

    private static function homepage(): string
    {
        $encode = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $token = $encode('{"alg":"none"}') . '.' . $encode('{"iss":"supabase","role":"anon"}') . '.signature';

        return '<script>const anon = "' . $token . '";</script>';
    }

    /**
     * @return array<string, mixed>
     */
    private static function offer(): array
    {
        return [
            'id' => self::OFFER_ID,
            'title' => 'Ingénieur Réseaux et Transmission',
            'type' => 'emploi',
            'sector' => 'Informatique / Tech',
            'experience_years' => 3,
            'education_level' => 'Licence',
            'salary_min' => 250000,
            'salary_max' => null,
            'salary_currency' => 'XAF',
            'salary_period' => 'month',
            'skills' => ['Réseaux', 'Transmission'],
            'description' => 'Profil recherché.',
            'deadline' => '2027-01-15',
            'published_at' => null,
            'created_at' => '2026-12-10T10:00:00Z',
            'company' => ['name' => 'Areko Group'],
            'location' => ['name' => 'Douala', 'city' => 'Douala', 'region' => 'Littoral', 'country' => 'Cameroon'],
        ];
    }
}
