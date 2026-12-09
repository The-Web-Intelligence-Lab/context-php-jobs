<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Security;

/**
 * Output sanitizer for untrusted content returned by the extraction pipeline.
 *
 * The LLM output mirrors whatever text appears on a third-party web page, so
 * every string field must be treated as hostile (stored-XSS if rendered later
 * in an admin UI, CSV injection if opened in Excel/Sheets, log-forging if
 * written to files or monitoring systems).
 *
 * {@see ContentSanitizer::sanitizeValue()} is intentionally lossless for plain
 * data: it strips control characters and neutralizes spreadsheet formulas,
 * while {@see self::escapeHtml()} is available when the consumer renders HTML.
 */
final class ContentSanitizer
{
    /** Maximum length kept per text field (defends against payload flooding). */
    public const MAX_FIELD_LENGTH = 20000;

    /** Spreadsheet formula trigger characters (CSV/Excel injection). */
    private const FORMULA_PREFIXES = ['=', '+', '@'];

    /**
     * Recursively sanitizes an extracted payload (list of jobs, arbitrary arrays).
     *
     * - keys are limited to safe identifier characters (others are dropped);
     * - strings have control chars removed (except \n, \r, \t) and are length-capped;
     * - leading `=`, `+`, `@` or `-…formula-like` sequences get a `'` guard prefix;
     * - non-scalar values (objects, resources) are discarded.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    public static function sanitizeArray(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if (\is_int($key)) {
                $cleanKey = $key;
            } else {
                $safeKey = preg_replace('/[^A-Za-z0-9_\-]/', '', $key) ?? '';

                if ('' === $safeKey) {
                    continue; // Drop keys made only of junk/control characters.
                }

                $cleanKey = $safeKey;
            }

            $clean[$cleanKey] = self::sanitizeValue($value);
        }

        return $clean;
    }

    /**
     * Sanitizes a list of job records returned by the extraction pipeline.
     *
     * @param list<mixed> $jobs
     *
     * @return list<array<string, mixed>>
     */
    public function sanitizeJobs(array $jobs): array
    {
        $clean = [];

        foreach ($jobs as $job) {
            if (\is_array($job)) {
                /** @var array<string, mixed> $sanitized */
                $sanitized = self::sanitizeArray($job);
                $clean[] = $sanitized;
            }
        }

        return $clean;
    }

    /**
     * Sanitizes a single value of any type coming from the API response.
     */
    public static function sanitizeValue(mixed $value): mixed
    {
        return match (true) {
            \is_array($value) => self::sanitizeArray($value),
            \is_string($value) => self::sanitizeString($value),
            \is_bool($value), \is_int($value), \is_float($value) => $value,
            null === $value => null,
            default => null, // Objects / resources / closures never pass through.
        };
    }

    /**
     * Cleans one untrusted string: control chars stripped, NFC-ish whitespace
     * normalized, formula prefixes neutralized, length capped.
     */
    public static function sanitizeString(string $value): string
    {
        // Remove NUL and all C0/C1 control chars except tab/LF/CR.
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';

        // Normalize exotic whitespace (NBSP, zero-width, RTL overrides…) to plain spaces.
        $value = preg_replace('/[\x{00A0}\x{200B}-\x{200F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{FEFF}]/u', ' ', $value) ?? $value;

        $value = self::redactSecrets($value);
        $value = trim($value);

        // CSV/spreadsheet formula injection guard.
        if ('' !== $value
            && (\in_array($value[0], self::FORMULA_PREFIXES, true)
                || (str_starts_with($value, '-') && 1 === preg_match('/^-[+\d@]/', $value)))) {
            $value = "'" . $value;
        }

        if (\strlen($value) > self::MAX_FIELD_LENGTH) {
            $value = substr($value, 0, self::MAX_FIELD_LENGTH);
        }

        return $value;
    }

    /**
     * Escapes a sanitized string for safe embedding in HTML contexts.
     * Use this whenever job content is rendered in a web page.
     */
    public static function escapeHtml(string $value): string
    {
        return htmlspecialchars(self::sanitizeString($value), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * Redacts anything that looks like an API key / bearer token from a string
     * before it reaches logs or exception messages.
     *
     * Known Context.dev shapes (`ctxdev-…`, `sk-…`) plus generic long tokens
     * carried in query strings or headers are replaced with `[REDACTED]`.
     */
    public static function redactSecrets(string $value): string
    {
        $patterns = [
            // Key-valued pairs: api_key=…, Authorization: Bearer …
            '/((?i)(?:api[_-]?key|authorization|x-api-key|bearer|token|secret)\s*[=:]\s*)([^\s&,"\'}]+)/' => '$1[REDACTED]',
            // Context.dev / OpenAI-style raw key shapes anywhere in the text.
            '/\b(ctxdev|sk|pk|rk)-[A-Za-z0-9_\-]{8,}\b/' => '[REDACTED]',
            // Generic high-entropy tokens in URLs (?key=<32+ chars>).
            '/(?i)([?&](?:key|token|secret|apikey)=)[^&\s]+/' => '$1[REDACTED]',
        ];

        $redacted = preg_replace(array_keys($patterns), array_values($patterns), $value) ?? $value;

        return $redacted;
    }
}
