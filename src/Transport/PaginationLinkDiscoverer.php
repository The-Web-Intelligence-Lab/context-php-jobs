<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Transport;

/**
 * Finds visible pagination links in content returned by Context.dev.
 *
 * This is intentionally conservative: ordinary job-detail links are not
 * followed as pagination unless their label/rel or URL clearly indicates a
 * results page.
 */
final class PaginationLinkDiscoverer
{
    /** @return list<string> */
    public function discover(string $content, string $baseUrl): array
    {
        if ('' === trim($content)) {
            return [];
        }

        $candidates = [];

        if (preg_match_all('~<a\b[^>]*\brel=["\'][^"\']*\bnext\b[^"\']*["\'][^>]*\bhref=["\']([^"\']+)["\'][^>]*>.*?</a>~is', $content, $matches)) {
            $candidates = array_merge($candidates, $matches[1]);
        }

        if (preg_match_all('~\[([^\]]+)\]\(([^)\s]+)(?:\s+["\'][^)]*["\'])?\)~i', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (self::looksLikePagination((string) $match[1], (string) $match[2])) {
                    $candidates[] = $match[2];
                }
            }
        }

        if (preg_match_all('~<a\b[^>]*\bhref=["\']([^"\']+)["\'][^>]*>(.*?)</a>~is', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $label = trim(strip_tags((string) $match[2]));

                if (self::looksLikePagination($label, (string) $match[1])) {
                    $candidates[] = $match[1];
                }
            }
        }

        $urls = [];

        foreach ($candidates as $candidate) {
            $url = self::absoluteUrl($baseUrl, trim((string) $candidate));

            if (null !== $url && !in_array($url, $urls, true)) {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    private static function looksLikePagination(string $label, string $href): bool
    {
        $label = strtolower(trim($label));
        $href = strtolower($href);

        if (preg_match('/\b(next|suivant|older|newer|previous|précédent|page suivante|page précédente)\b/u', $label)) {
            return true;
        }

        return 1 === preg_match('~(?:[?&](?:page|p|pg|offset)=\d+|/(?:page|p)/\d+)(?:[/?&#]|$)~i', $href);
    }

    private static function absoluteUrl(string $baseUrl, string $href): ?string
    {
        if ('' === $href || str_starts_with($href, '#') || str_starts_with(strtolower($href), 'javascript:')) {
            return null;
        }

        $href = preg_replace('/#.*$/', '', $href) ?? $href;

        if (filter_var($href, FILTER_VALIDATE_URL)) {
            return $href;
        }

        $base = parse_url($baseUrl);

        if (!is_array($base) || !is_string($base['scheme'] ?? null) || !is_string($base['host'] ?? null)) {
            return null;
        }

        if (str_starts_with($href, '/')) {
            return $base['scheme'] . '://' . $base['host'] . $href;
        }

        $path = rtrim(dirname((string) ($base['path'] ?? '/')), '/') . '/' . $href;

        return $base['scheme'] . '://' . $base['host'] . '/' . ltrim($path, '/');
    }
}
