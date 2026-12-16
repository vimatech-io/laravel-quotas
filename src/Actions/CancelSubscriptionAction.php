<?php

declare(strict_types=1);

namespace VimaTech\LaravelQuotas\Actions;

use Illuminate\Support\Carbon;
use VimaTech\LaravelQuotas\Enums\BillingInterval;
use VimaTech\LaravelQuotas\Enums\SubscriptionStatus;
use VimaTech\LaravelQuotas\Events\SubscriptionCancelled;
use VimaTech\LaravelQuotas\Managers\QuotaManager;
use VimaTech\LaravelQuotas\Models\Subscription;
use VimaTech\LaravelQuotas\Support\LocalSubscriptionGuard;

final class CancelSubscriptionAction
{
    public function __construct(
        private readonly QuotaManager $quotaManager,
    ) {}

    public function execute(Subscription $subscription, bool $immediately = false): Subscription
    {
        LocalSubscriptionGuard::ensureEnabled(__METHOD__);

        $subscription->update([
            'status' => SubscriptionStatus::Cancelled,
            'cancelled_at' => now(),
            'ends_at' => $immediately ? now() : $this->periodEndFor($subscription),
            ...$this->cancelledState($subscription),
        ]);

        $billable = $subscription->billable;

        if ($billable !== null) {
            $this->quotaManager->forgetPlan($billable);
        }

        event(new SubscriptionCancelled($subscription, $billable));

        return $subscription->fresh();
    }

    /**
     * Once the status says Cancelled, past_due_since and trial_ends_at are the
     * only record of what was cancelled, and resuming restores exactly that.
     * A stale value left by an application that recovered a payment or
     * converted a trial must not survive into that record.
     *
     * @return array{past_due_since: Carbon|null, trial_ends_at: Carbon|null}
     */
    private function cancelledState(Subscription $subscription): array
    {
        return match ($subscription->status) {
            SubscriptionStatus::Cancelled => [
                'past_due_since' => $subscription->past_due_since,
                'trial_ends_at' => $subscription->trial_ends_at,
            ],
            SubscriptionStatus::PastDue => [
                'past_due_since' => $subscription->past_due_since ?? $subscription->updated_at ?? now(),
                'trial_ends_at' => null,
            ],
            SubscriptionStatus::Trialing => [
                'past_due_since' => null,
                'trial_ends_at' => $subscription->trial_ends_at,
            ],
            default => ['past_due_since' => null, 'trial_ends_at' => null],
        };
    }

    /**
     * When a cancelled-at-period-end subscription actually stops: the end of
     * what the customer already holds, a paid period or a running trial.
     */
    private function periodEndFor(Subscription $subscription): Carbon
    {
        // A term already fixed by an earlier cancellation, or by the
        // application, is the authority.
        if ($subscription->ends_at !== null) {
            return $subscription->ends_at;
        }

        // A trial was never paid for: the period that runs on after it is not
        // the customer's to keep.
        if ($subscription->status === SubscriptionStatus::Trialing && $subscription->trial_ends_at !== null) {
            return $subscription->trial_ends_at;
        }

        // The period in progress is the one the failed payment was for.
        if ($subscription->status === SubscriptionStatus::PastDue) {
            return now();
        }

        if ($subscription->current_period_end !== null) {
            return $subscription->current_period_end;
        }

        $start = $subscription->current_period_start ?? $subscription->created_at ?? now();

        // Rows written before the interval column existed, or by hand, carry
        // no interval; monthly is the safe reading of "unspecified".
        $interval = $subscription->interval ?? BillingInterval::Monthly;
        $end = $interval->endFrom($start);

        // A lifetime subscription has no period end to wait for.
        return $end === null ? now() : Carbon::instance($end);
    }
}
