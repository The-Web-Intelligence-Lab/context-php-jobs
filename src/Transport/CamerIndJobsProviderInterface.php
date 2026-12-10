<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Transport;

interface CamerIndJobsProviderInterface
{
    /**
     * Determines whether the provider can handle the given URL.
     */
    public function supports(string $url): bool;

    /**
     * Retrieves jobs from a CamerInd search page or a direct offer URL.
     *
     * @return list<array<string, mixed>>
     */
    public function extractJobs(string $url, ?string $search, int $limit): array;
}
