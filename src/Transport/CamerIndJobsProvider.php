<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Transport;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use WIL\ContextJobs\Exception\ExtractionFailedException;
use WIL\ContextJobs\Security\ContentSanitizer;

final class CamerIndJobsProvider implements CamerIndJobsProviderInterface
{
    private const HOMEPAGE_URL = 'https://www.camerind.com/';

    private const SEARCH_URL = 'https://supabase.camerind.com/functions/v1/search-jobs';

    private const OFFERS_URL = 'https://supabase.camerind.com/rest/v1/candidate_job_offers';

    private const OFFER_ID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private const OFFER_PATH_PATTERN = '~^/offres/[^/]*-([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$~i';

    private ?string $publicApiKey = null;

    private ?ClientInterface $defaultHttpClient = null;

    public function __construct(
        private readonly ?ClientInterface $httpClient = null,
    ) {}

    public function supports(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        $path = parse_url($url, PHP_URL_PATH);

        if (
            !\is_string($host)
            || !\in_array(strtolower(rtrim($host, '.')), ['camerind.com', 'www.camerind.com'], true)
            || !\is_string($path)
        ) {
            return false;
        }

        $path = rtrim($path, '/');

        return \in_array($path, ['', '/search', '/offres'], true)
            || null !== self::offerIdFromUrl($url);
    }

    public function extractJobs(string $url, ?string $search, int $limit): array
    {
        $offerId = self::offerIdFromUrl($url);

        if (null !== $offerId) {
            $ids = [$offerId];
        } else {
            $query = self::searchQuery($url, $search);

            if ('' !== $query && (strlen($query) < 2 || strlen($query) > 200)) {
                throw new \InvalidArgumentException('CamerInd search must contain between 2 and 200 characters.');
            }

            $searchResults = $this->requestJson('POST', self::SEARCH_URL, [
                'json' => [
                    'query' => $query,
                    'offset' => 0,
                    'limit' => $limit,
                    'contactFilter' => 'all',
                    'sort' => 'recent',
                    'viewedFilter' => 'all',
                    'scoredOnly' => false,
                ],
            ]);

            $results = $searchResults['results'] ?? null;

            if (!\is_array($results)) {
                throw new ExtractionFailedException('CamerInd search returned an unexpected response.');
            }

            $ids = [];

            foreach ($results as $result) {
                if (!\is_array($result) || !\is_string($result['id'] ?? null)) {
                    continue;
                }

                if (1 === preg_match(self::OFFER_ID_PATTERN, $result['id'])) {
                    $ids[] = strtolower($result['id']);
                }
            }

            $ids = array_values(array_unique($ids));
        }

        if ([] === $ids) {
            return [];
        }

        return $this->getOffersByIds($ids);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<array-key, mixed>
     */
    private function requestJson(string $method, string $url, array $options = []): array
    {
        try {
            $response = $this->httpClient()->request($method, $url, [
                'allow_redirects' => false,
                'http_errors' => false,
                'timeout' => 20,
                ...$options,
            ]);
        } catch (GuzzleException $exception) {
            throw new ExtractionFailedException('CamerInd request failed because of a transport error.', previous: $exception);
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new ExtractionFailedException(\sprintf(
                'CamerInd request failed with HTTP %d.',
                $response->getStatusCode(),
            ));
        }

        try {
            $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new ExtractionFailedException('CamerInd returned invalid JSON.', previous: $exception);
        }

        if (!\is_array($data)) {
            throw new ExtractionFailedException('CamerInd returned an unexpected JSON response.');
        }

        return $data;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<array<string, mixed>>
     */
    private function getOffersByIds(array $ids): array
    {
        $response = $this->requestJson('GET', self::OFFERS_URL, [
            'headers' => [
                'apikey' => $this->publicApiKey(),
                'Accept-Profile' => 'public',
            ],
            'query' => [
                'select' => implode(',', [
                    'id',
                    'title',
                    'type',
                    'sector',
                    'experience_years',
                    'education_level',
                    'salary_min',
                    'salary_max',
                    'salary_currency',
                    'salary_period',
                    'skills',
                    'description',
                    'deadline',
                    'published_at',
                    'created_at',
                    'company',
                    'location',
                ]),
                'id' => 'in.(' . implode(',', $ids) . ')',
                'is_active' => 'eq.true',
                'limit' => count($ids),
            ],
        ]);

        if (!array_is_list($response)) {
            throw new ExtractionFailedException('CamerInd offer details returned an unexpected response.');
        }

        $offersById = [];

        foreach ($response as $offer) {
            if (\is_array($offer) && \is_string($offer['id'] ?? null)) {
                $offersById[strtolower($offer['id'])] = $offer;
            }
        }

        $jobs = [];

        foreach ($ids as $id) {
            if (isset($offersById[$id])) {
                $job = self::normalizeOffer($offersById[$id]);

                if (null !== $job) {
                    $jobs[] = $job;
                }
            }
        }

        return (new ContentSanitizer())->sanitizeJobs($jobs);
    }

    private function publicApiKey(): string
    {
        if (null !== $this->publicApiKey) {
            return $this->publicApiKey;
        }

        $response = $this->requestHomepage();
        $html = (string) $response->getBody();

        if (1 !== preg_match(
            '~const\s+anon\s*=\s*["\'](eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)["\']\s*;~',
            $html,
            $matches,
        )) {
            throw new ExtractionFailedException('Could not find CamerInd\'s public API key on its homepage; the site may have changed.');
        }

        $parts = explode('.', $matches[1]);
        $payload = base64_decode(strtr($parts[1], '-_', '+/') . str_repeat('=', (4 - strlen($parts[1]) % 4) % 4), true);

        if (false === $payload) {
            throw new ExtractionFailedException('CamerInd exposed an invalid public API key.');
        }

        try {
            $claims = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new ExtractionFailedException('CamerInd exposed an invalid public API key.', previous: $exception);
        }

        if (!\is_array($claims) || 'anon' !== ($claims['role'] ?? null) || 'supabase' !== ($claims['iss'] ?? null)) {
            throw new ExtractionFailedException('CamerInd did not expose a public anonymous API key.');
        }

        $this->publicApiKey = $matches[1];

        return $this->publicApiKey;
    }

    private function requestHomepage(): ResponseInterface
    {
        try {
            $response = $this->httpClient()->request('GET', self::HOMEPAGE_URL, [
                'allow_redirects' => false,
                'http_errors' => false,
                'timeout' => 20,
            ]);
        } catch (GuzzleException $exception) {
            throw new ExtractionFailedException('Could not retrieve CamerInd\'s public homepage.', previous: $exception);
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new ExtractionFailedException(\sprintf(
                'CamerInd homepage request failed with HTTP %d.',
                $response->getStatusCode(),
            ));
        }

        return $response;
    }

    private function httpClient(): ClientInterface
    {
        return $this->httpClient ?? ($this->defaultHttpClient ??= new Client());
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function normalizeOffer(array $offer): ?array
    {
        $id = $offer['id'] ?? null;
        $title = self::nullableText($offer['title'] ?? null);

        if (!\is_string($id) || 1 !== preg_match(self::OFFER_ID_PATTERN, $id) || null === $title) {
            return null;
        }

        $company = $offer['company'] ?? null;
        $location = $offer['location'] ?? null;
        $locationParts = [];

        if (\is_array($location)) {
            foreach (['name', 'city', 'region', 'country'] as $field) {
                $value = self::nullableText($location[$field] ?? null);

                if (null !== $value && !\in_array($value, $locationParts, true)) {
                    $locationParts[] = $value;
                }
            }
        }

        $skills = [];

        if (\is_array($offer['skills'] ?? null)) {
            foreach ($offer['skills'] as $skill) {
                $skill = self::nullableText($skill);

                if (null !== $skill) {
                    $skills[] = $skill;
                }
            }
        }

        return [
            'title' => $title,
            'company' => \is_array($company) ? self::nullableText($company['name'] ?? null) : null,
            'location' => [] === $locationParts ? null : implode(', ', $locationParts),
            'description' => self::nullableText($offer['description'] ?? null),
            'date' => self::nullableText($offer['published_at'] ?? null) ?? self::nullableText($offer['created_at'] ?? null),
            'salary_min' => self::nullableNumber($offer['salary_min'] ?? null),
            'salary_max' => self::nullableNumber($offer['salary_max'] ?? null),
            'salary_currency' => self::nullableText($offer['salary_currency'] ?? null),
            'salary_period' => self::nullableText($offer['salary_period'] ?? null),
            'employment_type' => self::nullableText($offer['type'] ?? null),
            'sector' => self::nullableText($offer['sector'] ?? null),
            'deadline' => self::nullableText($offer['deadline'] ?? null),
            'experience_years' => self::nullableNumber($offer['experience_years'] ?? null),
            'education_level' => self::nullableText($offer['education_level'] ?? null),
            'skills' => $skills,
            'link' => self::offerUrl($title, strtolower($id)),
        ];
    }

    private static function offerIdFromUrl(string $url): ?string
    {
        $path = parse_url($url, PHP_URL_PATH);

        if (!\is_string($path) || 1 !== preg_match(self::OFFER_PATH_PATTERN, rtrim($path, '/'), $matches)) {
            return null;
        }

        return strtolower($matches[1]);
    }

    private static function searchQuery(string $url, ?string $search): string
    {
        $query = parse_url($url, PHP_URL_QUERY);
        $parameters = [];
        parse_str(\is_string($query) ? $query : '', $parameters);

        foreach (['q', 'search'] as $key) {
            if (\is_string($parameters[$key] ?? null) && '' !== trim($parameters[$key])) {
                return trim($parameters[$key]);
            }
        }

        return null === $search ? '' : trim($search);
    }

    private static function offerUrl(string $title, string $id): string
    {
        $asciiTitle = strtr($title, [
            'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Æ' => 'AE',
            'Ç' => 'C', 'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'Î' => 'I', 'Ï' => 'I', 'Ô' => 'O', 'Ö' => 'O', 'Œ' => 'OE',
            'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'æ' => 'ae',
            'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'œ' => 'oe',
            'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        ]);
        $slug = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $asciiTitle) ?? '', '-'));

        return 'https://www.camerind.com/offres/' . ('' === $slug ? '' : $slug . '-') . $id;
    }

    private static function nullableText(mixed $value): ?string
    {
        if (!\is_string($value) && !\is_numeric($value)) {
            return null;
        }

        $value = trim((string) $value);

        return '' === $value ? null : $value;
    }

    private static function nullableNumber(mixed $value): int|float|null
    {
        if (\is_int($value) || \is_float($value)) {
            return $value;
        }

        return \is_string($value) && is_numeric($value) ? (float) $value : null;
    }
}
