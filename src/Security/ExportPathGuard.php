<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Security;

use WIL\ContextJobs\Exception\ContextJobsException;

/**
 * Guard for local export paths: prevents path traversal and symlink escapes.
 *
 * Rules (see SECURITY.md §Exports):
 *  - the path must not contain NUL bytes or `..` segments;
 *  - only `.json` / `.csv` extensions are accepted;
 *  - when a base directory is configured, the fully resolved real path of the
 *    target's parent directory must stay inside it (readlink-checked), so
 *    `jobs.csv -> /etc/passwd` style attacks are refused;
 *  - writing over an existing file that is a symlink is refused.
 */
final class ExportPathGuard
{
    private const ALLOWED_EXTENSIONS = ['json', 'csv'];

    public function __construct(
        private readonly ?string $baseDir = null,
    ) {}

    /**
     * Validates the destination path and returns it in normalized form.
     *
     * @throws \WIL\ContextJobs\Exception\ContextJobsException On any violation.
     */
    public function assertSafe(string $path): string
    {
        $exceptionClass = \WIL\ContextJobs\Exception\ContextJobsException::class;

        if (str_contains($path, "\0")) {
            throw new $exceptionClass('Export path must not contain NUL bytes.');
        }

        $path = \trim($path);

        if ('' === $path) {
            throw new $exceptionClass('Export path must not be empty.');
        }

        // Reject traversal segments anywhere in the raw input.
        if (preg_match('#(^|[\\\\/])\\.\\.([\\\\/]|$)#', $path)) {
            throw new $exceptionClass('Export path must not contain ".." traversal segments.');
        }

        $extension = \strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (!\in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            throw new $exceptionClass(\sprintf(
                'Unsupported export extension ".%s" (expected "json" or "csv").',
                $extension,
            ));
        }

        $absolute = $this->resolve($path);
        $parent = \dirname($absolute);

        // If the file exists, refuse to write through a symlink.
        if (is_link($absolute)) {
            throw new $exceptionClass('Export path points at a symbolic link; refusing to write.');
        }

        if (null !== $this->baseDir) {
            $baseReal = realpath($this->baseDir);

            if (false === $baseReal) {
                throw new $exceptionClass(\sprintf('Export base directory "%s" does not exist.', $this->baseDir));
            }

            $parentReal = realpath($parent);

            // Parent may not exist yet — walk up to the nearest existing ancestor.
            if (false === $parentReal) {
                $probe = $parent;

                while (!is_dir($probe) && '' !== \dirname($probe) && $probe !== \dirname($probe)) {
                    $probe = \dirname($probe);
                }

                $parentReal = realpath($probe);
            }

            if (false === $parentReal || !self::isWithin($parentReal, $baseReal)) {
                throw new $exceptionClass('Export path resolves outside the configured base directory.');
            }
        }

        return $absolute;
    }

    private function resolve(string $path): string
    {
        if ($this->isAbsolute($path)) {
            return self::normalize($path);
        }

        $root = $this->baseDir ?? (getcwd() ?: '.');

        return self::normalize($root . \DIRECTORY_SEPARATOR . $path);
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || 1 === preg_match('#^[A-Za-z]:[\\\\/]#', $path); // Windows drive letter
    }

    /**
     * Lexical normalization (removes "." segments, collapses separators) without
     * touching the filesystem — safe because ".." was already rejected.
     */
    private static function normalize(string $path): string
    {
        $separator = \DIRECTORY_SEPARATOR;
        $parts = preg_split('#[\\\\/]+#', $path) ?: [];
        $out = [];

        foreach ($parts as $part) {
            if ('' === $part || '.' === $part) {
                continue;
            }

            $out[] = $part;
        }

        $normalized = ($path[0] ?? '') === '/' ? $separator . implode($separator, $out) : implode($separator, $out);

        // Preserve Windows drive prefix (C:\…).
        if (1 === preg_match('#^([A-Za-z]):#', $path, $m)) {
            $normalized = $m[1] . ':' . $separator . ltrim($normalized, $separator);
        }

        return $normalized;
    }

    private static function isWithin(string $candidate, string $base): bool
    {
        return $candidate === $base || str_starts_with($candidate, $base . \DIRECTORY_SEPARATOR);
    }
}
