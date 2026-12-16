<?php

declare(strict_types=1);

namespace VimaTech\LaravelQuotas\Support;

use Illuminate\Database\Eloquent\Model;
use VimaTech\LaravelQuotas\Models\Subscription;

/**
 * Serialises the writes that create a billable's subscription or counters.
 * Every writer locks the billable's row before any subscription or usage row,
 * so concurrent writers for one billable queue up instead of deadlocking.
 *
 * @internal
 */
final class BillableLock
{
    /**
     * A lock taken on another connection would not cover the package's
     * transaction, so a billable stored elsewhere is not locked.
     */
    public static function acquire(Model $billable): void
    {
        if ($billable->getConnection()->getName() !== (new Subscription)->getConnection()->getName()) {
            return;
        }

        $billable->newQueryWithoutScopes()
            ->whereKey($billable->getKey())
            ->lockForUpdate()
            ->value($billable->getKeyName());
    }

    /**
     * The read locks too: under REPEATABLE READ a plain read answers from the
     * caller's snapshot and misses a subscription committed since.
     */
    public static function currentSubscription(Model $billable, ?Subscription $except = null): ?Subscription
    {
        self::acquire($billable);

        return Subscription::query()
            ->forBillable($billable)
            ->active()
            ->when($except, fn ($query) => $query->whereKeyNot($except->getKey()))
            ->latest()
            ->lockForUpdate()
            ->first();
    }
}
