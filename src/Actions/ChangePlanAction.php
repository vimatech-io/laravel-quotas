<?php

declare(strict_types=1);

namespace VimaTech\LaravelQuotas\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use VimaTech\LaravelQuotas\Events\PlanChanged;
use VimaTech\LaravelQuotas\Managers\QuotaManager;
use VimaTech\LaravelQuotas\Models\Plan;
use VimaTech\LaravelQuotas\Models\Subscription;
use VimaTech\LaravelQuotas\Models\Usage;
use VimaTech\LaravelQuotas\Support\LocalSubscriptionGuard;

final class ChangePlanAction
{
    public function __construct(
        private readonly QuotaManager $quotaManager,
    ) {}

    public function execute(Subscription $subscription, Plan $newPlan): Subscription
    {
        LocalSubscriptionGuard::ensureEnabled(__METHOD__);

        $oldPlan = $subscription->plan;
        $billable = $subscription->billable;

        // The plan swap and the limits it implies are one change. Committing
        // the first without the second leaves a billable on a plan whose
        // ceilings never arrived.
        DB::transaction(function () use ($subscription, $newPlan, $billable): void {
            $subscription->update(['plan_id' => $newPlan->id]);

            if ($billable instanceof Model) {
                $this->syncUsageLimits($billable, $newPlan);
            }
        });

        if ($billable instanceof Model) {
            // Outside the limits loop and outside the transaction, because it
            // depends on neither: the memoised plan is stale the moment
            // plan_id changes, whether or not the new plan has a single limit
            // to iterate over.
            $this->quotaManager->forgetPlan($billable);
        }

        event(new PlanChanged($subscription, $oldPlan, $newPlan));

        return $subscription->fresh();
    }

    /**
     * Bring the billable's usage rows in line with the plan it is now on.
     *
     * Rows are never deleted: a counter dropped on a downgrade and recreated
     * at zero on the way back up would refill an allowance already spent in
     * this period. A feature the new plan does not grant keeps its count and
     * advertises no allowance.
     */
    private function syncUsageLimits(Model $billable, Plan $newPlan): void
    {
        $counters = Usage::query()->forBillable($billable)->get();

        foreach ($counters as $usage) {
            $usage->update(['limit' => $newPlan->usageLimit($usage->feature)]);

            $this->quotaManager->clearCache($billable, $usage->feature);
        }

        $missing = array_diff(array_keys($newPlan->limits ?? []), $counters->pluck('feature')->all());

        foreach ($missing as $feature) {
            Usage::query()->create([
                ...Usage::counterKey($billable, $feature),
                ...Usage::freshCounter($newPlan->usageLimit($feature)),
            ]);

            $this->quotaManager->clearCache($billable, $feature);
        }
    }
}
