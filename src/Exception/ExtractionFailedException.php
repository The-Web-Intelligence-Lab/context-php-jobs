<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Exception;

/**
 * Thrown when the Context.dev API call fails (network, auth, rate limit…)
 * or when the JSON extraction output could not be produced / parsed.
 *
 * The original SDK exception (ContextDev\Core\Exceptions\APIException and
 * its subclasses) is always preserved as the previous exception.
 */
final class ExtractionFailedException extends ContextJobsException {}
