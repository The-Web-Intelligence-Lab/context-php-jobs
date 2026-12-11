<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Transport;

interface CamerIndHtmlJobsProviderInterface
{
    public function supports(string $url): bool;

    /**
     * @return list<array<string, mixed>>
     */
    public function extractJobs(string $url, int $limit): array;
}
