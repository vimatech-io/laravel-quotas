<?php

declare(strict_types=1);

namespace VimaTech\LaravelQuotas\Exceptions;

use VimaTech\LaravelQuotas\Models\Subscription;

final class SubscriptionNotResumableException extends QuotasException
{
    public static function trialEnded(Subscription $subscription): self
    {
        return new self(
            "Subscription [{$subscription->id}] was cancelled during a trial that ended on "
            ."{$subscription->trial_ends_at?->toDateTimeString()}. Resuming it would grant access nobody paid for: "
            .'subscribe the billable again instead.'
        );
    }
}
