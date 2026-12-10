<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Transport;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Psr\Http\Message\ResponseInterface;
use WIL\ContextJobs\Exception\ExtractionFailedException;

final class PhenixApplicationInfoResolver implements PhenixApplicationInfoResolverInterface
{
    private const HOST = 'emploi.phenixdor.tech';

    private const JOB_PATH_PATTERN = '~^/(?:fr|en)/jobs/[^/]+$~i';

    private const APPLY_PATH_PATTERN = '~^/(?:fr|en)/jobs/[0-9]+/external-apply$~i';

    private ?ClientInterface $defaultHttpClient = null;

    public function __construct(
        private readonly ?ClientInterface $httpClient = null,
    ) {}

    public function supports(string $url): bool
    {
        $parts = parse_url($url);

        return \is_array($parts)
            && 'https' === strtolower($parts['scheme'] ?? '')
            && self::HOST === strtolower(rtrim($parts['host'] ?? '', '.'))
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && (!isset($parts['port']) || 443 === $parts['port'])
            && \is_string($parts['path'] ?? null)
            && 1 === preg_match(self::JOB_PATH_PATTERN, $parts['path']);
    }

    public function resolve(string $jobUrl): array
    {
        if (!$this->supports($jobUrl)) {
            return [];
        }

        $jobPage = $this->request('GET', $jobUrl);

        if (404 === $jobPage->getStatusCode() || 410 === $jobPage->getStatusCode()) {
            return [];
        }

        if ($jobPage->getStatusCode() < 200 || $jobPage->getStatusCode() >= 300) {
            throw new ExtractionFailedException(\sprintf(
                'Phenix job page request failed with HTTP %d.',
                $jobPage->getStatusCode(),
            ));
        }

        $applyUrl = self::applicationRoute((string) $jobPage->getBody());

        if (null === $applyUrl) {
            return [];
        }

        $applyResponse = $this->request('GET', $applyUrl);
        $status = $applyResponse->getStatusCode();

        if (!\in_array($status, [301, 302, 303, 307, 308], true)) {
            if (404 === $status || 410 === $status) {
                return [];
            }

            throw new ExtractionFailedException(\sprintf(
                'Phenix application route returned HTTP %d instead of a redirect.',
                $status,
            ));
        }

        $location = trim($applyResponse->getHeaderLine('Location'));

        if ('' === $location) {
            throw new ExtractionFailedException('Phenix application route returned a redirect without a destination.');
        }

        return self::applicationDetails($location, $applyUrl);
    }

    private function request(string $method, string $url): ResponseInterface
    {
        try {
            return $this->httpClient()->request($method, $url, [
                'allow_redirects' => false,
                'http_errors' => false,
                'timeout' => 20,
            ]);
        } catch (GuzzleException $exception) {
            throw new ExtractionFailedException('Phenix application information could not be retrieved.', previous: $exception);
        }
    }

    private function httpClient(): ClientInterface
    {
        return $this->httpClient ?? ($this->defaultHttpClient ??= new Client());
    }

    private static function applicationRoute(string $html): ?string
    {
        if (false === preg_match_all('~<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>~is', $html, $matches)) {
            return null;
        }

        foreach ($matches[2] as $href) {
            $href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $parts = parse_url($href);

            if (!\is_array($parts) || !\is_string($parts['path'] ?? null) || 1 !== preg_match(self::APPLY_PATH_PATTERN, $parts['path'])) {
                continue;
            }

            if (isset($parts['scheme']) || isset($parts['host'])) {
                if (
                    'https' !== strtolower($parts['scheme'] ?? '')
                    || self::HOST !== strtolower(rtrim($parts['host'] ?? '', '.'))
                    || isset($parts['user'])
                    || isset($parts['pass'])
                    || (isset($parts['port']) && 443 !== $parts['port'])
                ) {
                    continue;
                }

                return 'https://' . self::HOST . $parts['path'];
            }

            return 'https://' . self::HOST . $parts['path'];
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private static function applicationDetails(string $location, string $baseUrl): array
    {
        $parts = parse_url($location);

        if (!\is_array($parts)) {
            throw new ExtractionFailedException('Phenix returned an invalid application destination.');
        }

        if ('mailto' === strtolower($parts['scheme'] ?? '')) {
            $email = rawurldecode(ltrim($parts['path'] ?? '', '/'));

            if (false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new ExtractionFailedException('Phenix returned an invalid email application destination.');
            }

            parse_str($parts['query'] ?? '', $query);
            $details = [
                'application_method' => 'email',
                'application_email' => $email,
                'application_url' => $location,
            ];

            foreach (['subject' => 'application_email_subject', 'body' => 'application_email_body'] as $parameter => $field) {
                if (\is_string($query[$parameter] ?? null) && '' !== trim($query[$parameter])) {
                    $details[$field] = trim($query[$parameter]);
                }
            }

            return $details;
        }

        $resolved = UriResolver::resolve(new Uri($baseUrl), new Uri($location));
        $scheme = strtolower($resolved->getScheme());

        if (!\in_array($scheme, ['http', 'https'], true) || '' === $resolved->getHost()) {
            throw new ExtractionFailedException('Phenix returned an unsupported application destination.');
        }

        return [
            'application_method' => 'external',
            'application_url' => (string) $resolved,
        ];
    }
}
