<?php

declare(strict_types=1);

namespace VimaTech\LaravelQuotas\Exceptions;

use Throwable;

final class UsageResetFailedException extends QuotasException
{
    /**
     * How many failures are kept with their exception. A misconfigured
     * resolver fails every counter, and keeping every trace of a large table
     * would exhaust memory before the sweep could report anything.
     */
    public const KEPT_FAILURES = 20;

    /**
     * @param  array<int|string, Throwable>  $failures  the first failures, keyed by usage id
     */
    private function __construct(
        string $message,
        public readonly array $failures,
        public readonly int $failed,
        public readonly int $reset,
    ) {
        parent::__construct($message, 0, $failures === [] ? null : $failures[array_key_first($failures)]);
    }

    /**
     * @param  non-empty-array<int|string, Throwable>  $failures  the first failures, keyed by usage id
     */
    public static function forCounters(array $failures, int $failed, int $reset): self
    {
        $firstId = array_key_first($failures);

        return new self(
            "{$failed} usage counter(s) could not be reset and {$reset} were reset. "
            ."First error, on usage counter #{$firstId}: {$failures[$firstId]->getMessage()}",
            $failures,
            $failed,
            $reset,
        );
    }
}
