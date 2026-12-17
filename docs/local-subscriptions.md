# Local subscriptions

How to subscribe, swap, cancel and resume without a payment provider, and how those calls behave under concurrency.

With `resolver => 'local'`, this package stores subscriptions itself. Use it for manually granted seats, internal tenants and free tiers. It is the only resolver that supports several billable types at once.

```php
use VimaTech\LaravelQuotas\Enums\BillingInterval;

$user->subscribe('pro');                                  // monthly
$user->subscribe('pro', BillingInterval::Yearly);         // yearly
$user->swapPlan('enterprise');
$user->cancelSubscription();              // at the end of the period paid for
$user->cancelSubscription(immediately: true);
$user->resumeSubscription();
$user->currentSubscription();             // Subscription|null
```

## Cancelling

The billing interval is what "cancel at period end" measures against. A yearly subscriber who cancels on day one keeps the year they paid for.

Three kinds of subscription have no paid period to keep:

- A trial cancelled at period end stops when the trial ends.
- A past-due subscription stops at once.
- A lifetime subscription stops at once.

Cancelling a lifetime subscription is irreversible, even with the default `cancelSubscription()`. It has no period end to wait for, so it ends at once, and an ended subscription cannot be resumed. Only cancel a lifetime grant you mean to revoke.

## Resuming

`resumeSubscription()` undoes a cancellation whose term is still running, and nothing else. The subscription comes back as a trial while its trial date is still ahead, and active otherwise. It keeps its billing period.

It throws:

- `SubscriptionNotResumableException` once the term has ended. That is immediately the case for an immediate, past-due or lifetime cancellation.
- `AlreadySubscribedException` when another subscription of the billable is current.

If your application moves a subscription out of `PastDue` or `Trialing` itself (a recovered payment, a trial converted early), the next cancellation clears the `past_due_since` and `trial_ends_at` that no longer describe it.

## Subscribing and swapping

`subscribe()` starts the plan's trial for every new subscription, including for a billable that already had one. This package does not track trials across subscriptions. If you want one trial per customer, check `$user->subscriptions()` before subscribing them again.

`swapPlan()` keeps every usage counter with its count. A feature the new plan does not grant keeps its count with a limit of `0`, so swapping down and back up within a period does not hand the allowance back.

Three refusals are deliberate:

- `subscribe()` throws `AlreadySubscribedException` when an active subscription already exists. Two of them for one billable is not a state this package can reason about, and a double-clicked form is enough to produce it.
- `subscribe()` and `swapPlan()` throw `PlanNotFoundException` for a deactivated plan: a plan you took off the catalogue must not stay purchasable by slug. Plans already subscribed to keep resolving after they are retired.
- Under a Cashier resolver, creating and cancelling subscriptions is Cashier's job. The local table is empty there, so these calls throw:

| Call | Exception under a Cashier resolver |
|---|---|
| `subscribe()` | `LocalSubscriptionsDisabledException` |
| `cancelSubscription()` | `NoActiveSubscriptionException` |
| `swapPlan()` | `NoActiveSubscriptionException` |
| `resumeSubscription()` | `SubscriptionNotCancelledException` |

## Concurrency

Concurrent calls for one billable are serialised by locking the billable's row. This needs the billable model and the subscriptions table on the same database connection. On separate connections the check still runs, but two simultaneous requests can both pass it.

The lock is a `SELECT ... FOR UPDATE` on the billable's row (your `users` row, say), held until the transaction commits. When you call `subscribe()` inside your own transaction, that is the end of yours. `swapPlan()`, `resumeSubscription()` and the first `incrementUsage()` of a feature that has no counter yet take the same lock.

Any other transaction that holds or updates that row makes them wait, and they make it wait. Keep transactions that write the billable short.

### On MariaDB 11.8 and later

`innodb_snapshot_isolation` is on by default. If your transaction read before calling `subscribe()` or the first `incrementUsage()` of a feature, the call can fail with a `DeadlockException` instead of the package's own exception. Retry your transaction. Calls outside a transaction of yours are not affected. The race tests run on MySQL and PostgreSQL in CI, not on MariaDB.
