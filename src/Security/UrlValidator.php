<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Security;

use WIL\ContextJobs\Exception\InvalidUrlException;

/**
 * Strict, SSRF-aware URL validator.
 *
 * Enforces the rules defined in SECURITY.md (SSRF section):
 *  - only `http` / `https` schemes are allowed (no file://, gopher://, phar://…);
 *  - no embedded credentials (`https://user:pass@host/`);
 *  - the host must resolve to a **public** IP address — private, loopback,
 *    link-local (incl. the cloud metadata endpoint 169.254.169.254), reserved,
 *    multicast and IPv6 unique-local addresses are rejected;
 *  - obfuscated literal IPs (decimal, octal, hex forms) are normalized before
 *    the check, so `http://2130706433/` (= 127.0.0.1) is blocked too;
 *  - DNS names that resolve to any non-public address are blocked (every
 *    A/AAAA record returned is checked, mitigating simple DNS-rebinding).
 *
 * Note: Context.dev fetches pages server-side, so this validation is a
 * defense-in-depth measure: it rejects obviously malicious input early,
 * protects against accidental internal targeting when CONTEXT_DEV_BASE_URL
 * is overridden, and keeps logged URLs clean of credentials.
 */
final class UrlValidator
{
    /** Maximum accepted URL length (guards against abusive payloads / log flooding). */
    public const MAX_LENGTH = 2048;

    /** Allowed schemes for job-board scraping. */
    private const ALLOWED_SCHEMES = ['http', 'https'];

    /** Optional allow-list of hostnames (lowercase). Empty = allow all public hosts. @var list<string> */
    private readonly array $allowedHosts;

    /** Optional deny-list of hostnames (lowercase), matched exactly or as parent domain. @var list<string> */
    private readonly array $blockedHosts;

    /**
     * @param list<string> $allowedHosts When non-empty, ONLY these hosts (exact match) are accepted.
     * @param list<string> $blockedHosts These hosts and any subdomain of them are always rejected.
     */
    public function __construct(array $allowedHosts = [], array $blockedHosts = [])
    {
        $this->allowedHosts = array_map(\strtolower(...), $allowedHosts);
        $this->blockedHosts = array_map(\strtolower(...), $blockedHosts);
    }

    /**
     * Validates the URL and returns its trimmed form.
     *
     * @throws InvalidUrlException On any violation. The message never echoes
     *                             credentials or full query strings.
     */
    public function validate(string $url): string
    {
        $url = \trim($url);

        if ('' === $url) {
            throw new InvalidUrlException('The URL must not be empty.');
        }

        if (\strlen($url) > self::MAX_LENGTH) {
            throw new InvalidUrlException(\sprintf('The URL exceeds the maximum length of %d characters.', self::MAX_LENGTH));
        }

        $parts = parse_url($url);

        if (false === $parts) {
            throw new InvalidUrlException('The URL could not be parsed.');
        }

        $scheme = \strtolower((string) ($parts['scheme'] ?? ''));

        if (!\in_array($scheme, self::ALLOWED_SCHEMES, true)) {
            throw new InvalidUrlException(\sprintf(
                'URL scheme "%s" is not allowed; only http and https are supported.',
                '' === $scheme ? '(none)' : $scheme,
            ));
        }

        // Credentials in the URL are a phishing/leak vector — reject outright.
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidUrlException('URLs containing credentials (user:pass@host) are not allowed.');
        }

        $host = \strtolower(\rawurldecode((string) ($parts['host'] ?? '')));

        if ('' === $host) {
            throw new InvalidUrlException('The URL must contain a valid host.');
        }

        // Strip the FQDN root label which bypasses naive comparisons.
        $host = rtrim($host, '.');

        // Reject control characters / whitespace smuggling and invalid hostname syntax.
        if (1 !== preg_match('/^[a-z0-9._\-\[\]:]+$/', $host)) {
            throw new InvalidUrlException('The URL host contains invalid characters.');
        }

        if ([] !== $this->allowedHosts && !\in_array($host, $this->allowedHosts, true)) {
            throw new InvalidUrlException(\sprintf('Host "%s" is not in the configured allow-list.', $host));
        }

        if ($this->isBlockedHost($host)) {
            throw new InvalidUrlException(\sprintf('Host "%s" is blocked by policy.', $host));
        }

        // Bare IP literal (IPv4 or bracketed IPv6): normalize + check directly.
        $ipLiteral = trim($host, '[]');

        if (filter_var($ipLiteral, FILTER_VALIDATE_IP)) {
            if (!self::isPublicIp(self::normalizeIpLiteral($ipLiteral))) {
                throw new InvalidUrlException(\sprintf('Host "%s" resolves to a non-public IP address.', $host));
            }

            return $url;
        }

        // Disallow localhost-style names even if /etc/hosts maps them elsewhere,
        // and single-label names (never publicly resolvable).
        if ('localhost' === $host || str_ends_with($host, '.localhost') || !str_contains($host, '.')) {
            throw new InvalidUrlException(\sprintf('Host "%s" is not a publicly resolvable domain name.', $host));
        }

        foreach (self::resolveHost($host) as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new InvalidUrlException(\sprintf(
                    'Host "%s" resolves to the non-public IP address "%s".',
                    $host,
                    $ip,
                ));
            }
        }

        return $url;
    }

    /**
     * Returns true when the host (or one of its parent domains) is on the deny-list.
     */
    private function isBlockedHost(string $host): bool
    {
        foreach ($this->blockedHosts as $blocked) {
            if ($host === $blocked || str_ends_with($host, '.' . $blocked)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves a hostname to its IP addresses.
     *
     * @return list<string>
     *
     * @throws InvalidUrlException When the host cannot be resolved at all.
     */
    private static function resolveHost(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $ips = [];

        foreach ((array) $records as $record) {
            if (\is_array($record) && isset($record['IP'])) {
                $ips[] = (string) $record['IP'];
            } elseif (\is_array($record) && isset($record['ipv6'])) {
                $ips[] = (string) $record['ipv6'];
            }
        }

        if ([] === $ips) {
            $fallback = gethostbynamel($host);
            $ips = \is_array($fallback) ? $fallback : [];
        }

        if ([] === $ips) {
            throw new InvalidUrlException(\sprintf('Host "%s" could not be resolved.', $host));
        }

        return $ips;
    }

    /**
     * Normalizes obfuscated IPv4 literals (decimal, octal, hex, partial forms)
     * into dotted-quad notation so private-range checks cannot be bypassed.
     */
    public static function normalizeIpLiteral(string $ip): string
    {
        $ip = trim($ip, '[]');

        // Plain IPv6 — nothing to normalize.
        if (str_contains($ip, ':')) {
            return $ip;
        }

        $parts = explode('.', $ip);
        $decoded = [];

        foreach ($parts as $part) {
            if ('' === $part) {
                return $ip;
            }

            $value = match (true) {
                1 === preg_match('/^0x[0-9a-f]+$/i', $part) => hexdec(substr($part, 2)),
                1 === preg_match('/^0\d+$/', $part) => octdec($part),
                1 === preg_match('/^\d+$/', $part) => (int) $part,
                default => null,
            };

            if (null === $value || $value < 0 || $value > 4294967295) {
                return $ip;
            }

            $decoded[] = $value;
        }

        // Expand short forms per POSIX inet_aton semantics (1.2 -> 1.2.0.0, last part wide).
        $expanded = match (\count($decoded)) {
            1 => [($decoded[0] >> 24) & 0xFF, ($decoded[0] >> 16) & 0xFF, ($decoded[0] >> 8) & 0xFF, $decoded[0] & 0xFF],
            2 => [$decoded[0], ($decoded[1] >> 16) & 0xFF, ($decoded[1] >> 8) & 0xFF, $decoded[1] & 0xFF],
            3 => [$decoded[0], $decoded[1], ($decoded[2] >> 8) & 0xFF, $decoded[2] & 0xFF],
            default => $decoded,
        };

        if (4 !== \count($expanded)) {
            return $ip;
        }

        $normalized = implode('.', $expanded);

        return filter_var($normalized, FILTER_VALIDATE_IP) ? $normalized : $ip;
    }

    /**
     * True when the IP is globally routable (not private/reserved/special-use).
     */
    public static function isPublicIp(string $ip): bool
    {
        $ip = trim($ip, '[]');

        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $lower = \strtolower($ip);

            // IPv6 unique-local fc00::/7.
            if (str_starts_with($lower, 'f')) {
                return false;
            }

            // IPv4-mapped (::ffff:x.x.x.x) — re-check the embedded v4 address.
            if (1 === preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $lower, $m)) {
                return self::isPublicIp($m[1]);
            }

            return true;
        }

        $octets = array_map('intval', explode('.', self::normalizeIpLiteral($ip)));

        // Special-use ranges that FILTER flags may miss depending on libc version:
        // 0.0.0.0/8 "this network", 100.64.0.0/10 CGNAT, 192.0.0.0/24 IETF,
        // 198.18.0.0/15 benchmarking, 240.0.0.0/4 reserved (covered by RES_RANGE).
        return !(
            0 === $octets[0]
            || (100 === $octets[0] && $octets[1] >= 64 && $octets[1] <= 127)
            || (192 === $octets[0] && 0 === $octets[1] && 0 === $octets[2])
            || (198 === $octets[0] && ($octets[1] === 18 || $octets[1] === 19))
        );
    }
}
