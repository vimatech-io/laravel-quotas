<?php

declare(strict_types=1);

namespace VimaTech\LaravelQuotas\Exceptions;

use VimaTech\LaravelQuotas\Models\Subscription;

final class SubscriptionNotResumableException extends QuotasException
{
    public static function ended(Subscription $subscription): self
    {
        $endedAt = $subscription->ends_at?->toDateTimeString() ?? 'its cancellation';

        return new self(
            "Subscription [{$subscription->id}] ended on {$endedAt}. Only a subscription cancelled "
            .'at period end can be resumed, and only until that period ends.'
        );
    }
}
