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
use WIL\ContextJobs\Transport\PhenixApplicationInfoResolver;

final class PhenixApplicationInfoResolverTest extends TestCase
{
    private const JOB_URL = 'https://emploi.phenixdor.tech/fr/jobs/gestionnaire-assurances-123';

    public function testResolvesJobSpecificEmailWithoutFollowingMailtoRedirect(): void
    {
        $http = self::httpClient([
            new Response(200, [], '<a href="/fr/jobs/159/external-apply">Continuer</a>'),
            new Response(302, ['Location' => 'mailto:rh%40example.com?subject=Candidature%20-%20Gestionnaire&body=Bonjour%2C%0AJe%20postule.']),
        ]);
        $resolver = new PhenixApplicationInfoResolver($http['client']);

        $details = $resolver->resolve(self::JOB_URL);

        self::assertSame('email', $details['application_method']);
        self::assertSame('rh@example.com', $details['application_email']);
        self::assertSame('Candidature - Gestionnaire', $details['application_email_subject']);
        self::assertSame("Bonjour,\nJe postule.", $details['application_email_body']);
        self::assertStringStartsWith('mailto:', $details['application_url']);
        self::assertCount(2, $http['requests']);
        self::assertSame('emploi.phenixdor.tech', $http['requests'][1]->getUri()->getHost());
    }

    public function testReturnsExternalApplicationDestinationWithoutFollowingIt(): void
    {
        $http = self::httpClient([
            new Response(200, [], '<a href="/fr/jobs/158/external-apply">Continuer</a>'),
            new Response(302, ['Location' => 'https://www.linkedin.com/jobs/view/4482527173/']),
        ]);
        $resolver = new PhenixApplicationInfoResolver($http['client']);

        $details = $resolver->resolve(self::JOB_URL);

        self::assertSame('external', $details['application_method']);
        self::assertSame('https://www.linkedin.com/jobs/view/4482527173/', $details['application_url']);
        self::assertCount(2, $http['requests']);
        self::assertSame('emploi.phenixdor.tech', $http['requests'][1]->getUri()->getHost());
    }

    public function testDoesNotMistakeTheWebsiteFooterEmailForTheApplicationEmail(): void
    {
        $http = self::httpClient([
            new Response(200, [], '<a href="mailto:contact@phenixdor.tech">Contact</a>'),
        ]);
        $resolver = new PhenixApplicationInfoResolver($http['client']);

        self::assertSame([], $resolver->resolve(self::JOB_URL));
        self::assertCount(1, $http['requests']);
    }

    public function testIgnoresApplicationLinksThatDoNotStayOnThePhenixHost(): void
    {
        $http = self::httpClient([
            new Response(200, [], '<a href="https://attacker.example/fr/jobs/159/external-apply">Apply</a>'),
        ]);
        $resolver = new PhenixApplicationInfoResolver($http['client']);

        self::assertSame([], $resolver->resolve(self::JOB_URL));
        self::assertCount(1, $http['requests']);
    }

    public function testRejectsUnsupportedJobUrlsBeforeMakingRequests(): void
    {
        $http = self::httpClient([]);
        $resolver = new PhenixApplicationInfoResolver($http['client']);

        self::assertFalse($resolver->supports('https://phenixdor.tech/fr/jobs/job-123'));
        self::assertFalse($resolver->supports('http://emploi.phenixdor.tech/fr/jobs/job-123'));
        self::assertFalse($resolver->supports('https://user@emploi.phenixdor.tech/fr/jobs/job-123'));
        self::assertSame([], $resolver->resolve('https://www.linkedin.com/jobs/view/123'));
        self::assertCount(0, $http['requests']);
    }

    public function testReportsAnInvalidMailtoRecipient(): void
    {
        $http = self::httpClient([
            new Response(200, [], '<a href="/fr/jobs/159/external-apply">Continuer</a>'),
            new Response(302, ['Location' => 'mailto:not-an-email?subject=Apply']),
        ]);
        $resolver = new PhenixApplicationInfoResolver($http['client']);

        $this->expectException(ExtractionFailedException::class);
        $resolver->resolve(self::JOB_URL);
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
}
