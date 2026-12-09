<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Quota;

/**
 * Tracks Context.dev credit consumption and rate-limit state across calls.
 *
 * Quota source of truth (per the official SDK response models):
 *  - every successful scrape response carries `keyMetadata.creditsConsumed` and
 *    `keyMetadata.creditsRemaining` (`ContextDev\Web\WebScrapeResponse\KeyMetadata`);
 *  - HTTP 429 responses may carry a standard `Retry-After` header, which the
 *    client honors before any further request is attempted.
 *
 * The tracker exposes:
 *  - {@see self::remaining()} — last known credit balance;
 *  - {@see self::isLow()} — whether the balance fell under the warning threshold;
 *  - {@see self::waitSeconds()} — how long a caller must wait before retrying.
 */
final class QuotaTracker
{
    /** Estimated credits consumed by one structured JSON extraction. */
    public const ESTIMATED_CREDITS_PER_REQUEST = 5;

    private ?int $creditsRemaining = null;

    private int $creditsConsumedTotal = 0;

    private int $requestCount = 0;

    /** Monotonic time (microseconds) until which requests must be held off. */
    private float $retryUntil = 0.0;

    private readonly ?\Closure $logger;

    /**
     * @param int   $lowCreditThreshold Warn (and optionally block) below this remaining balance.
     * @param callable(string):void|null $logger Receives human-readable warnings (never secrets).
     */
    public function __construct(
        public readonly int $lowCreditThreshold = 10,
        ?callable $logger = null,
    ) {
        $this->logger = null === $logger ? null : \Closure::fromCallable($logger);
    }

    /**
     * Records the outcome of a successful API call from its keyMetadata block.
     *
     * @param array{creditsConsumed?: int, creditsRemaining?: int}|object|null $keyMetadata
     */
    public function observe(array|object|null $keyMetadata): void
    {
        ++$this->requestCount;

        if (null === $keyMetadata) {
            return;
        }

        $consumed = \is_array($keyMetadata)
            ? ($keyMetadata['creditsConsumed'] ?? null)
            : ($keyMetadata->creditsConsumed ?? null);
        $remaining = \is_array($keyMetadata)
            ? ($keyMetadata['creditsRemaining'] ?? null)
            : ($keyMetadata->creditsRemaining ?? null);

        if (\is_int($consumed)) {
            $this->creditsConsumedTotal += $consumed;
        }

        if (\is_int($remaining)) {
            $this->creditsRemaining = $remaining;

            if ($this->isLow()) {
                $this->warn(\sprintf(
                    'Context.dev credits remaining: %d (low-credit threshold: %d).',
                    $remaining,
                    $this->lowCreditThreshold,
                ));
            }
        }
    }

    /**
     * Registers an HTTP 429 / Retry-After signal so subsequent calls back off.
     *
     * @param string|null $retryAfterHeader Raw `Retry-After` value (delta-seconds or HTTP-date).
     */
    public function noteRateLimited(?string $retryAfterHeader, float $defaultBackoff = 2.0): void
    {
        $seconds = self::parseRetryAfter($retryAfterHeader) ?? $defaultBackoff;
        $this->retryUntil = \microtime(true) + $seconds;

        $this->warn(\sprintf('Rate limited by Context.dev; backing off for %.1fs.', $seconds));
    }

    /**
     * Seconds the caller should still wait before issuing the next request (0 when clear).
     */
    public function waitSeconds(): float
    {
        $remaining = $this->retryUntil - \microtime(true);

        return $remaining > 0 ? $remaining : 0.0;
    }

    /**
     * Last known remaining credit balance, or null when no response carried metadata yet.
     */
    public function remaining(): ?int
    {
        return $this->creditsRemaining;
    }

    /**
     * True when the balance is known and at/below the low-credit threshold.
     */
    public function isLow(): bool
    {
        return null !== $this->creditsRemaining && $this->creditsRemaining <= $this->lowCreditThreshold;
    }

    /**
     * True when the known balance cannot even cover one more estimated request.
     */
    public function isExhausted(int $creditsRequired = self::ESTIMATED_CREDITS_PER_REQUEST): bool
    {
        return null !== $this->creditsRemaining
            && $this->creditsRemaining < $creditsRequired;
    }

    /**
     * Snapshot for logging/monitoring — never contains credentials.
     *
     * @return array{requests: int, creditsConsumed: int, creditsRemaining: int|null, low: bool, backoffSeconds: float}
     */
    public function snapshot(): array
    {
        return [
            'requests' => $this->requestCount,
            'creditsConsumed' => $this->creditsConsumedTotal,
            'creditsRemaining' => $this->creditsRemaining,
            'low' => $this->isLow(),
            'backoffSeconds' => $this->waitSeconds(),
        ];
    }

    /**
     * Parses a Retry-After header value: delta-seconds or an HTTP date.
     */
    public static function parseRetryAfter(?string $value): ?float
    {
        if (null === $value || '' === \trim($value)) {
            return null;
        }

        $value = \trim($value);

        if (1 === preg_match('/^\d+$/', $value)) {
            return (float) $value;
        }

        $timestamp = strtotime($value);

        if (false === $timestamp) {
            return null;
        }

        return \max(0.0, $timestamp - \time());
    }

    private function warn(string $message): void
    {
        if (null !== $this->logger) {
            ($this->logger)($message);
        }
    }
}
