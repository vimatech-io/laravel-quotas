<?php

declare(strict_types=1);

namespace VimaTech\LaravelQuotas\Actions;

use Illuminate\Database\Eloquent\Model;
use VimaTech\LaravelQuotas\Enums\BillingInterval;
use VimaTech\LaravelQuotas\Enums\SubscriptionStatus;
use VimaTech\LaravelQuotas\Exceptions\SubscriptionNotCancelledException;
use VimaTech\LaravelQuotas\Exceptions\SubscriptionNotResumableException;
use VimaTech\LaravelQuotas\Managers\QuotaManager;
use VimaTech\LaravelQuotas\Models\Subscription;
use VimaTech\LaravelQuotas\Support\LocalSubscriptionGuard;

final class ResumeSubscriptionAction
{
    public function __construct(
        private readonly QuotaManager $quotaManager,
    ) {}

    /**
     * @throws SubscriptionNotCancelledException
     * @throws SubscriptionNotResumableException
     */
    public function execute(Subscription $subscription): Subscription
    {
        LocalSubscriptionGuard::ensureEnabled(__METHOD__);

        if (! $subscription->isCancelled()) {
            throw SubscriptionNotCancelledException::forSubscription($subscription);
        }

        // Resuming undoes the cancellation and grants nothing more: an unpaid
        // subscription stays unpaid and a trial keeps its end date.
        if ($subscription->past_due_since !== null) {
            $subscription->update([
                'status' => SubscriptionStatus::PastDue,
                'cancelled_at' => null,
                'ends_at' => null,
            ]);
        } elseif ($this->wasCancelledDuringTrial($subscription)) {
            if (! $subscription->trial_ends_at->isFuture()) {
                throw SubscriptionNotResumableException::trialEnded($subscription);
            }

            $subscription->update([
                'status' => SubscriptionStatus::Trialing,
                'cancelled_at' => null,
                'ends_at' => null,
            ]);
        } else {
            $this->resumeActive($subscription);
        }

        $billable = $subscription->billable;

        if ($billable instanceof Model) {
            $this->quotaManager->forgetPlan($billable);
        }

        return $subscription->fresh();
    }

    /**
     * @phpstan-assert-if-true !null $subscription->trial_ends_at
     */
    private function wasCancelledDuringTrial(Subscription $subscription): bool
    {
        return $subscription->trial_ends_at !== null
            && $subscription->cancelled_at !== null
            && $subscription->cancelled_at->lessThan($subscription->trial_ends_at);
    }

    private function resumeActive(Subscription $subscription): void
    {
        $start = now();
        $interval = $subscription->interval ?? BillingInterval::Monthly;
        $periodRunning = $subscription->current_period_end?->isFuture() ?? false;

        // Resuming inside the period already paid for keeps it; resuming after
        // it has lapsed starts a fresh one, so the customer is not handed a
        // period that ended in the past.
        $subscription->update([
            'status' => SubscriptionStatus::Active,
            'cancelled_at' => null,
            'ends_at' => null,
            'current_period_start' => $periodRunning ? $subscription->current_period_start : $start,
            'current_period_end' => $periodRunning ? $subscription->current_period_end : $interval->endFrom($start),
        ]);
    }
}
