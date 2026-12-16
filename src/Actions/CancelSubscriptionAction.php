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
            // Once the status says Cancelled, this is the only trace that the
            // subscription was unpaid, and resuming must not erase the debt.
            'past_due_since' => $subscription->status === SubscriptionStatus::PastDue
                ? $subscription->past_due_since ?? $subscription->updated_at ?? now()
                : $subscription->past_due_since,
        ]);

        $billable = $subscription->billable;

        if ($billable !== null) {
            $this->quotaManager->forgetPlan($billable);
        }

        event(new SubscriptionCancelled($subscription, $billable));

        return $subscription->fresh();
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
