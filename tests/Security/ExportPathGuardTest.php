<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Security;

use PHPUnit\Framework\TestCase;
use WIL\ContextJobs\Exception\ContextJobsException;
use WIL\ContextJobs\Security\ExportPathGuard;

final class ExportPathGuardTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'context-jobs-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->directory)) {
            foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
                is_dir($path) && !is_link($path) ? rmdir($path) : unlink($path);
            }

            rmdir($this->directory);
        }
    }

    public function testReturnsAnAbsolutePathForAnAllowedExport(): void
    {
        $guard = new ExportPathGuard($this->directory);

        self::assertSame(
            $this->directory . DIRECTORY_SEPARATOR . 'jobs.csv',
            $guard->assertSafe('jobs.csv'),
        );
    }

    public function testRejectsTraversalNulAndUnsupportedExtensions(): void
    {
        $guard = new ExportPathGuard($this->directory);

        foreach (['../jobs.csv', "jobs\0.csv", 'jobs.txt'] as $path) {
            try {
                $guard->assertSafe($path);
                self::fail(\sprintf('Expected "%s" to be rejected.', $path));
            } catch (ContextJobsException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testRejectsPathsOutsideTheConfiguredBaseDirectory(): void
    {
        $guard = new ExportPathGuard($this->directory);
        $outside = dirname($this->directory) . DIRECTORY_SEPARATOR . 'outside.csv';

        $this->expectException(ContextJobsException::class);
        $guard->assertSafe($outside);
    }

    public function testRejectsSymlinkTargets(): void
    {
        $target = $this->directory . DIRECTORY_SEPARATOR . 'target.csv';
        $link = $this->directory . DIRECTORY_SEPARATOR . 'link.csv';
        file_put_contents($target, 'existing');

        if (!symlink($target, $link)) {
            self::markTestSkipped('The current platform does not allow creating symlinks.');
        }

        $this->expectException(ContextJobsException::class);
        (new ExportPathGuard($this->directory))->assertSafe('link.csv');
    }
}
