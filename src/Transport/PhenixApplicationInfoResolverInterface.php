<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Transport;

interface PhenixApplicationInfoResolverInterface
{
    /**
     * Determines whether the URL is a supported Phenix job detail page.
     */
    public function supports(string $url): bool;

    /**
     * Resolves the job-specific application destination without following it.
     *
     * @return array<string, string>
     */
    public function resolve(string $jobUrl): array;
}
