<?php

declare(strict_types=1);

/**
 * Demo script for the context-php-jobs package.
 *
 * Usage:
 *   CONTEXT_DEV_API_KEY=sk-... php examples/scrape_jobs.php [URL] [OUTPUT_PATH]
 *
 * - URL defaults to a fictional jobs board page when omitted.
 * - OUTPUT_PATH defaults to ./jobs.csv (use a .json path to export JSON instead).
 */

use WIL\ContextJobs\ContextJobsClient;
use WIL\ContextJobs\Export\DataExporter;
use WIL\ContextJobs\Exception\ContextJobsException;
use WIL\ContextJobs\Exception\QuotaExceededException;
use WIL\ContextJobs\Exception\RateLimitedException;

$autoload = __DIR__ . '/../vendor/autoload.php';

if (!is_file($autoload)) {
    fwrite(STDERR, "error: Composer dependencies are not installed; run composer install first.\n");
    exit(1);
}
require $autoload;

$url = $argv[1] ?? 'https://boards.example.com/p/wil-demo-careers';
$outputPath = $argv[2] ?? __DIR__ . '/../jobs.csv';

if ('' === trim((string) getenv('CONTEXT_DEV_API_KEY'))) {
    fwrite(STDERR, "error: the CONTEXT_DEV_API_KEY environment variable is not set.\n");
    fwrite(STDERR, "       Get a key at https://context.dev and run: export CONTEXT_DEV_API_KEY=sk-...\n");
    exit(1);
}

echo "Scraping job listings from: {$url}\n";

try {
    $client = new ContextJobsClient(
        securityConfig: [
            'allowList' => [],
            'denyList' => ['blocked-domain.example'],
        ],
    );

    $jobs = $client->extractJobs(url: $url);

    printf("Extracted %d job(s).\n", count($jobs));

    // Preview the first three results.
    foreach (array_slice($jobs, 0, 3) as $job) {
        printf(
            " - %s @ %s (%s)\n",
            $job['title'] ?? '(untitled)',
            $job['company'] ?? 'unknown',
            $job['location'] ?? 'unknown location',
        );
    }

    $remainingCredits = $client->getQuotaTracker()->remaining();
    printf(
        "Credits remaining: %s\n",
        null === $remainingCredits ? 'unknown' : (string) $remainingCredits,
    );

    $exporter = new DataExporter();
    $exporter->toFile(jobs: $jobs, path: $outputPath);

    printf("Done. Results written to: %s\n", $outputPath);
} catch (QuotaExceededException $e) {
    fwrite(STDERR, sprintf("quota exhausted: %s\n", $e->getMessage()));
    exit(1);
} catch (RateLimitedException $e) {
    fwrite(STDERR, sprintf("rate limited: %s\n", $e->getMessage()));

    if (null !== $e->retryAfterSeconds) {
        fwrite(STDERR, sprintf("retry after %.1f seconds\n", $e->retryAfterSeconds));
    }

    exit(1);
} catch (ContextJobsException $e) {
    fwrite(STDERR, sprintf("extraction failed: %s\n", $e->getMessage()));
    exit(1);
}
