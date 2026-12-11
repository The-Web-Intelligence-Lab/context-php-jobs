<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Quota;

use PHPUnit\Framework\TestCase;
use WIL\ContextJobs\Quota\QuotaTracker;

final class QuotaTrackerTest extends TestCase
{
    public function testTracksCreditsAndWarnsWhenBalanceIsLow(): void
    {
        $warnings = [];
        $tracker = new QuotaTracker(
            lowCreditThreshold: 20,
            logger: static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            },
        );

        $tracker->observe((object) ['creditsConsumed' => 85, 'creditsRemaining' => 15]);

        self::assertSame(15, $tracker->remaining());
        self::assertTrue($tracker->isLow());
        self::assertFalse($tracker->isExhausted());
        self::assertSame(85, $tracker->snapshot()['creditsConsumed']);
        self::assertCount(1, $warnings);
    }

    public function testTracksExhaustionAndNullMetadata(): void
    {
        $tracker = new QuotaTracker();
        $tracker->observe(null);
        $tracker->observe(['creditsConsumed' => 1, 'creditsRemaining' => 0]);

        self::assertTrue($tracker->isExhausted());
        self::assertSame(0, $tracker->remaining());
        self::assertSame(2, $tracker->snapshot()['requests']);
    }

    public function testParsesRetryAfterAsSecondsAndHttpDate(): void
    {
        self::assertSame(15.0, QuotaTracker::parseRetryAfter('15'));
        self::assertGreaterThan(
            0,
            QuotaTracker::parseRetryAfter(gmdate('D, d M Y H:i:s \\G\\M\\T', time() + 60)),
        );
        self::assertNull(QuotaTracker::parseRetryAfter('not a date'));
        self::assertNull(QuotaTracker::parseRetryAfter(null));
    }

    public function testRecordsAndExpiresRateLimitBackoff(): void
    {
        $tracker = new QuotaTracker();
        $tracker->noteRateLimited('10');

        self::assertGreaterThan(0, $tracker->waitSeconds());
        self::assertGreaterThan(0, $tracker->snapshot()['backoffSeconds']);

        $expired = new QuotaTracker();
        $expired->noteRateLimited('0');
        self::assertLessThanOrEqual(0.1, $expired->waitSeconds());
    }
}
