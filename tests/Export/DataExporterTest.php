<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Export;

use PHPUnit\Framework\TestCase;
use WIL\ContextJobs\Exception\ContextJobsException;
use WIL\ContextJobs\Export\DataExporter;
use WIL\ContextJobs\Security\ExportPathGuard;

final class DataExporterTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'context-jobs-export-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
            is_file($path) || is_link($path) ? unlink($path) : rmdir($path);
        }

        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testCreatesCsvWithSafeHeadersAndCells(): void
    {
        $csv = (new DataExporter())->toCsv([[
            'title' => '=1+2',
            'company' => 'Acme',
        ]], ['title', 'company']);

        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        self::assertStringContainsString("'=1+2", $csv);
        self::assertStringContainsString('Acme', $csv);
    }

    public function testSerializesJsonAndNestedCsvValues(): void
    {
        $exporter = new DataExporter();
        $jobs = [['title' => 'Engineer', 'tags' => ['php', 'remote']]];

        self::assertStringContainsString('"title": "Engineer"', $exporter->toJson($jobs));
        $csvRows = explode("\n", $exporter->toCsv($jobs));
        $csvData = str_getcsv($csvRows[1], ',', '"', '\\');

        self::assertSame(['php', 'remote'], json_decode($csvData[6], true, flags: JSON_THROW_ON_ERROR));
    }

    public function testWritesOnlyGuardedJsonAndCsvPaths(): void
    {
        $exporter = new DataExporter(new ExportPathGuard($this->directory));
        $jobs = [['title' => 'Engineer']];
        $csvPath = $this->directory . DIRECTORY_SEPARATOR . 'jobs.csv';
        $jsonPath = $this->directory . DIRECTORY_SEPARATOR . 'jobs.json';

        $exporter->toFile($jobs, $csvPath);
        $exporter->toFile($jobs, $jsonPath);

        self::assertFileExists($csvPath);
        self::assertFileExists($jsonPath);
        self::assertStringContainsString('"title"', (string) file_get_contents($jsonPath));
    }

    public function testRejectsUnsupportedAndTraversalFilePaths(): void
    {
        $exporter = new DataExporter();

        try {
            $exporter->toFile([], 'jobs.txt');
            self::fail('Expected unsupported extension to be rejected.');
        } catch (ContextJobsException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }

        $this->expectException(ContextJobsException::class);
        $exporter->toFile([], '../jobs.csv');
    }
}
