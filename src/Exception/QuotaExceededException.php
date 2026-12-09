<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Exception;

/**
 * Thrown when the Context.dev account has insufficient credits for a request,
 * or when {@see \WIL\ContextJobs\ContextJobsClient::$blockOnLowQuota} is enabled
 * and the remaining credit balance is below the configured warning threshold.
 */
final class QuotaExceededException extends ContextJobsException
{
    public function __construct(
        string $message,
        public readonly ?int $creditsRemaining = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 429, $previous);
    }
}
