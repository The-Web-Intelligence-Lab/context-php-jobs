<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Export;

use WIL\ContextJobs\Exception\ContextJobsException;
use WIL\ContextJobs\Security\ContentSanitizer;
use WIL\ContextJobs\Security\ExportPathGuard;

/**
 * Utility exporter turning a list of extracted job arrays into JSON or CSV.
 *
 * ```php
 * $exporter = new DataExporter();
 * $exporter->toFile($jobs, 'jobs.json');            // pretty-printed JSON
 * $exporter->toFile($jobs, 'jobs.csv');             // CSV with header row
 * echo $exporter->toJson($jobs);
 * echo $exporter->toCsv($jobs, ['title', 'link']);  // restrict columns
 * ```
 */
final class DataExporter
{
    private readonly ExportPathGuard $pathGuard;

    /**
     * Default column order used for CSV exports when none is provided.
     * Any extra key found in the jobs is appended automatically.
     */
    public const DEFAULT_COLUMNS = ['title', 'company', 'location', 'description', 'date', 'link'];

    public function __construct(?ExportPathGuard $pathGuard = null)
    {
        $this->pathGuard = $pathGuard ?? new ExportPathGuard();
    }

    /**
     * Exports jobs to a file; format inferred from the extension (.json / .csv).
     *
     * @param list<array<string, mixed>> $jobs
     * @param list<string>|null          $columns CSV columns (null = auto-detect)
     *
     * @throws ContextJobsException On unsupported extension or write failure.
     * @throws \JsonException       When JSON serialization fails.
     */
    public function toFile(array $jobs, string $path, ?array $columns = null): void
    {
        $path = $this->pathGuard->assertSafe($path);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        $content = match ($extension) {
            'json' => $this->toJson($jobs),
            'csv' => $this->toCsv($jobs, $columns),
            default => throw new ContextJobsException(\sprintf(
                'Unsupported export extension ".%s" (expected "json" or "csv").',
                $extension,
            )),
        };

        if (false === file_put_contents($path, $content)) {
            throw new ContextJobsException(\sprintf('Unable to write export file "%s".', $path));
        }
    }

    /**
     * Serializes jobs as pretty-printed JSON (UTF-8, unescaped slashes).
     *
     * @param list<array<string, mixed>> $jobs
     *
     * @throws \JsonException When serialization fails.
     */
    public function toJson(array $jobs, int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE): string
    {
        $json = json_encode($jobs, $flags | JSON_THROW_ON_ERROR);

        return $json;
    }

    /**
     * Serializes jobs as a CSV document (comma-separated, quoted fields,
     * Unix line endings, UTF-8 BOM for Excel compatibility).
     *
     * @param list<array<string, mixed>> $jobs
     * @param list<string>|null          $columns Explicit column order; when null the union
     *                                            of all job keys is used (DEFAULT_COLUMNS first).
     *
     * @throws ContextJobsException When the CSV cannot be built.
     */
    public function toCsv(array $jobs, ?array $columns = null): string
    {
        $columns ??= self::resolveColumns($jobs);
        $columns = array_map(
            static fn(string $column): string => ContentSanitizer::sanitizeString($column),
            $columns,
        );
        $stream = fopen('php://temp', 'r+');

        if (false === $stream) {
            throw new ContextJobsException('Unable to open temporary stream for CSV export.');
        }

        try {
            if (false === fwrite($stream, "\xEF\xBB\xBF")) { // UTF-8 BOM so Excel reads accents correctly
                throw new ContextJobsException('Failed to write CSV header BOM.');
            }

            self::writeRow($stream, $columns);

            foreach ($jobs as $job) {
                self::writeRow($stream, array_map(
                    static fn(string $column): string => ContentSanitizer::sanitizeString(
                        self::scalarize($job[$column] ?? null),
                    ),
                    $columns,
                ));
            }

            rewind($stream);
            $csv = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        if (false === $csv) {
            throw new ContextJobsException('Failed to read generated CSV content.');
        }

        return $csv;
    }

    /**
     * Computes the column set: defaults first, then any extra keys present in the data.
     *
     * @param list<array<string, mixed>> $jobs
     *
     * @return list<string>
     */
    private static function resolveColumns(array $jobs): array
    {
        $extraKeys = [];

        foreach ($jobs as $job) {
            foreach (array_keys($job) as $key) {
                $key = (string) $key;
                if (!\in_array($key, self::DEFAULT_COLUMNS, true) && !\in_array($key, $extraKeys, true)) {
                    $extraKeys[] = $key;
                }
            }
        }

        return [...self::DEFAULT_COLUMNS, ...$extraKeys];
    }

    /**
     * Writes one CSV row and normalizes nested values to JSON strings.
     *
     * @param resource $stream
     * @param list<mixed> $values
     */
    private static function writeRow($stream, array $values): void
    {
        if (false === fputcsv($stream, $values, ',', '"', '\\')) {
            throw new ContextJobsException('Failed to write CSV row.');
        }
    }

    private static function scalarize(mixed $value): string
    {
        return match (true) {
            null === $value => '',
            \is_bool($value) => $value ? 'true' : 'false',
            \is_array($value) => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            default => (string) $value,
        };
    }
}
