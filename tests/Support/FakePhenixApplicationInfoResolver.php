<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Support;

use WIL\ContextJobs\Transport\PhenixApplicationInfoResolverInterface;

final class FakePhenixApplicationInfoResolver implements PhenixApplicationInfoResolverInterface
{
    /**
     * @var list<string>
     */
    public array $calls = [];

    /**
     * @param array<string, string> $details
     */
    public function __construct(
        private readonly array $details = [],
    ) {}

    public function supports(string $url): bool
    {
        return str_starts_with($url, 'https://emploi.phenixdor.tech/fr/jobs/');
    }

    public function resolve(string $jobUrl): array
    {
        $this->calls[] = $jobUrl;

        return $this->details;
    }
}
