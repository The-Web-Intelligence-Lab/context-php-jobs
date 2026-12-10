<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Support;

use WIL\ContextJobs\Transport\CamerIndJobsProviderInterface;

final class FakeCamerIndJobsProvider implements CamerIndJobsProviderInterface
{
    /**
     * @var list<array{url: string, search: string|null, limit: int}>
     */
    public array $calls = [];

    /**
     * @param list<array<string, mixed>> $jobs
     */
    public function __construct(
        private readonly array $jobs = [],
    ) {}

    public function supports(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        return \is_string($host) && \in_array(strtolower($host), ['camerind.com', 'www.camerind.com'], true);
    }

    public function extractJobs(string $url, ?string $search, int $limit): array
    {
        $this->calls[] = [
            'url' => $url,
            'search' => $search,
            'limit' => $limit,
        ];

        return $this->jobs;
    }
}
