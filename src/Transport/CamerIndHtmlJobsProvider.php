<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Transport;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use WIL\ContextJobs\Exception\ExtractionFailedException;
use WIL\ContextJobs\Security\ContentSanitizer;

/**
 * Public HTML fallback for CamerInd's server-rendered SEO pages.
 *
 * The provider only reads public HTML and JSON-LD. It deliberately uses an
 * explicit product user-agent; deployments can configure a user-agent that
 * CamerInd has authorized instead of pretending to be a search crawler.
 */
final class CamerIndHtmlJobsProvider implements CamerIndHtmlJobsProviderInterface
{
    private const HOSTS = ['camerind.com', 'www.camerind.com'];
    private const OFFER_PATH = '~^/offres/[^/]+-[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$~i';

    public function __construct(
        private readonly ?ClientInterface $httpClient = null,
        private readonly string $userAgent = 'ContextJobs/1.0 (+https://context.dev)',
    ) {
        if ('' === trim($this->userAgent)) {
            throw new \InvalidArgumentException('The CamerInd HTML user-agent must not be empty.');
        }
    }

    public function supports(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        return \is_string($host) && \in_array(strtolower(rtrim($host, '.')), self::HOSTS, true);
    }

    public function extractJobs(string $url, int $limit): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The CamerInd HTML limit must be at least 1.');
        }

        $html = $this->get($url);
        $jobs = $this->parseJobPostings($html, $url);

        if ([] === $jobs) {
            $links = $this->offerLinks($html, $url, $limit);

            foreach ($links as $link) {
                $jobs = array_merge($jobs, $this->parseJobPostings($this->get($link), $link));

                if (count($jobs) >= $limit) {
                    break;
                }
            }
        }

        return array_slice((new ContentSanitizer())->sanitizeJobs($jobs), 0, $limit);
    }

    private function get(string $url): string
    {
        try {
            $response = ($this->httpClient ?? new Client())->request('GET', $url, [
                'headers' => [
                    'Accept' => 'text/html,application/xhtml+xml',
                    'User-Agent' => $this->userAgent,
                ],
                'allow_redirects' => true,
                'http_errors' => false,
                'timeout' => 20,
            ]);
        } catch (GuzzleException $exception) {
            throw new ExtractionFailedException('CamerInd HTML request failed.', previous: $exception);
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new ExtractionFailedException(sprintf('CamerInd HTML request failed with HTTP %d.', $response->getStatusCode()));
        }

        return (string) $response->getBody();
    }

    /** @return list<array<string, mixed>> */
    private function parseJobPostings(string $html, string $url): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        $jobs = [];

        foreach ($xpath->query('//script[@type="application/ld+json"] | //*[@id="camerind-job-posting"]') ?: [] as $script) {
            $raw = trim((string) $script->textContent);

            if ('' === $raw) {
                continue;
            }

            try {
                $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }

            foreach (self::jobPostingNodes($data) as $posting) {
                $job = self::normalizePosting($posting, $url);

                if (null !== $job) {
                    $jobs[] = $job;
                }
            }
        }

        return $jobs;
    }

    /** @return list<string> */
    private function offerLinks(string $html, string $baseUrl, int $limit): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        $links = [];

        foreach ($xpath->query('//a[@href]') ?: [] as $anchor) {
            $href = trim((string) $anchor->attributes?->getNamedItem('href')?->nodeValue);
            $absolute = self::absoluteUrl($baseUrl, $href);
            $path = null !== $absolute ? parse_url($absolute, PHP_URL_PATH) : null;

            if (null !== $absolute && \is_string($path) && 1 === preg_match(self::OFFER_PATH, rtrim($path, '/'))) {
                $links[$absolute] = true;
            }

            if (count($links) >= $limit) {
                break;
            }
        }

        return array_keys($links);
    }

    /** @return list<array<string, mixed>> */
    private static function jobPostingNodes(mixed $data): array
    {
        if (!\is_array($data)) {
            return [];
        }

        $nodes = [];

        if (isset($data['@graph']) && \is_array($data['@graph'])) {
            foreach ($data['@graph'] as $node) {
                $nodes = array_merge($nodes, self::jobPostingNodes($node));
            }
        } elseif (isset($data['@type']) && (('JobPosting' === $data['@type']) || (\is_array($data['@type']) && in_array('JobPosting', $data['@type'], true)))) {
            $nodes[] = $data;
        } elseif (array_is_list($data)) {
            foreach ($data as $node) {
                $nodes = array_merge($nodes, self::jobPostingNodes($node));
            }
        }

        return $nodes;
    }

    /** @param array<string, mixed> $posting */
    private static function normalizePosting(array $posting, string $url): ?array
    {
        $title = self::text($posting['title'] ?? null);

        if (null === $title) {
            return null;
        }

        $location = $posting['jobLocation'] ?? null;
        $location = \is_array($location) && array_is_list($location) ? ($location[0] ?? []) : $location;
        $address = \is_array($location) ? ($location['address'] ?? $location) : [];
        $locationParts = [];

        foreach (['streetAddress', 'addressLocality', 'addressRegion', 'addressCountry'] as $field) {
            $value = \is_array($address) ? self::text($address[$field] ?? null) : null;
            if (null !== $value && !in_array($value, $locationParts, true)) {
                $locationParts[] = $value;
            }
        }

        $company = $posting['hiringOrganization']['name'] ?? null;
        $date = self::text($posting['datePosted'] ?? null);
        $description = self::text($posting['description'] ?? null);
        $link = self::text($posting['url'] ?? null) ?? $url;

        return [
            'title' => $title,
            'company' => self::text($company),
            'location' => [] === $locationParts ? null : implode(', ', $locationParts),
            'description' => null === $description ? null : trim(strip_tags($description)),
            'date' => $date,
            'employment_type' => self::text($posting['employmentType'] ?? null),
            'link' => $link,
        ];
    }

    private static function text(mixed $value): ?string
    {
        if (!\is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);
        return '' === $value ? null : $value;
    }

    private static function absoluteUrl(string $base, string $href): ?string
    {
        if ('' === $href || str_starts_with($href, '#') || str_starts_with(strtolower($href), 'javascript:')) {
            return null;
        }

        if (filter_var($href, FILTER_VALIDATE_URL)) {
            return $href;
        }

        $parts = parse_url($base);
        if (!\is_array($parts) || !\is_string($parts['scheme'] ?? null) || !\is_string($parts['host'] ?? null)) {
            return null;
        }

        if (str_starts_with($href, '/')) {
            return $parts['scheme'] . '://' . $parts['host'] . $href;
        }

        $path = rtrim(dirname((string) ($parts['path'] ?? '/')), '/') . '/' . $href;
        return $parts['scheme'] . '://' . $parts['host'] . '/' . ltrim($path, '/');
    }
}
