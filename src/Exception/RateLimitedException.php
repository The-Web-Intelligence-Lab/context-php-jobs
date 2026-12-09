<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Exception;

/**
 * Thrown when the API keeps answering HTTP 429 after all respectful retries
 * (Retry-After aware) have been exhausted.
 */
final class RateLimitedException extends ContextJobsException
{
    public function __construct(
        string $message,
        public readonly ?float $retryAfterSeconds = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 429, $previous);
    }
}
