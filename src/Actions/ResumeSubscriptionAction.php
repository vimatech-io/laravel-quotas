<?php

declare(strict_types=1);

namespace VimaTech\LaravelQuotas\Actions;

use Illuminate\Database\Eloquent\Model;
use VimaTech\LaravelQuotas\Enums\SubscriptionStatus;
use VimaTech\LaravelQuotas\Exceptions\AlreadySubscribedException;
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
     * @throws AlreadySubscribedException
     */
    public function execute(Subscription $subscription): Subscription
    {
        LocalSubscriptionGuard::ensureEnabled(__METHOD__);

        if (! $subscription->isCancelled()) {
            throw SubscriptionNotCancelledException::forSubscription($subscription);
        }

        if (! $subscription->isOnGracePeriod()) {
            throw SubscriptionNotResumableException::ended($subscription);
        }

        $current = Subscription::query()
            ->where('billable_type', $subscription->billable_type)
            ->where('billable_id', $subscription->billable_id)
            ->active()
            ->whereKeyNot($subscription->getKey())
            ->first();

        if ($current !== null) {
            throw AlreadySubscribedException::forResume($subscription, $current);
        }

        // A past-due cancellation ends at once, so a row still on its grace
        // period was paid for, or is a trial still running. A trial date or a
        // past_due_since left behind by 1.x must not take that term away.
        $subscription->update([
            'status' => $subscription->trial_ends_at?->isFuture()
                ? SubscriptionStatus::Trialing
                : SubscriptionStatus::Active,
            'past_due_since' => null,
            'cancelled_at' => null,
            'ends_at' => null,
        ]);

        $billable = $subscription->billable;

        if ($billable instanceof Model) {
            $this->quotaManager->forgetPlan($billable);
        }

        return $subscription->fresh();
    }
}
