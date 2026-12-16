<?php

declare(strict_types=1);

namespace VimaTech\LaravelQuotas\Exceptions;

use Throwable;

final class UsageResetFailedException extends QuotasException
{
    /**
     * @param  array<int|string, Throwable>  $failures  keyed by usage id
     */
    private function __construct(
        string $message,
        public readonly array $failures,
        public readonly int $reset,
    ) {
        parent::__construct($message, 0, reset($failures) ?: null);
    }

    /**
     * @param  non-empty-array<int|string, Throwable>  $failures  keyed by usage id
     */
    public static function forCounters(array $failures, int $reset): self
    {
        $count = count($failures);

        return new self(
            "{$count} usage counter(s) could not be reset, {$reset} were. "
            .'Every other counter was swept; see $failures for each error.',
            $failures,
            $reset,
        );
    }
}
