# Gating features and counting usage

How to check features, count usage, protect routes, and use the `Quotas` facade and the billable interfaces.

## Checks and counters

```php
$user->hasFeature('api');            // does the plan grant it at all?
$user->canUse('executions');         // granted, and allowance not spent?
$user->hasReachedLimit('executions');

$user->incrementUsage('executions');       // throws if it would exceed the limit
$user->incrementUsage('executions', 5);

$user->usageOf('executions');        // 42
$user->remainingUsage('executions'); // 958, or null when unlimited
$user->hasUnlimited('executions');   // bool
$user->resetUsage('executions');     // manual reset

$user->currentPlan();                // Plan|null, whoever holds the subscription
$user->isSubscribed();
$user->onTrial();
```

`incrementUsage()` is the call that enforces. It re-reads the counter under a row lock, so two concurrent requests on the last unit cannot both succeed:

```php
public function store(Request $request)
{
    $request->user()->incrementUsage('executions');   // UsageLimitExceededException

    // ...
}
```

## Retried jobs

`incrementUsage()` takes no idempotency key: every call consumes. A queued job that increments and is then retried (a timeout, an exception after the increment) consumes twice.

Increment once the work has succeeded. Or record in your own table which operation already consumed, and skip the call on a retry.

## Protecting routes

```php
use VimaTech\LaravelQuotas\Middleware\EnsureFeatureIsAvailable;
use VimaTech\LaravelQuotas\Middleware\EnsureSubscriptionIsActive;

Route::middleware(EnsureSubscriptionIsActive::class)->group(function () {
    Route::middleware(EnsureFeatureIsAvailable::class.':agents')->group(function () {
        // granted the feature, and allowance not spent
    });
});
```

The middlewares share one memoised plan lookup per request, so stacking them costs a single subscription resolution. They tell four refusals apart:

| Situation | API | Browser |
|---|---|---|
| Not authenticated | `401` | redirect to login |
| No active subscription (`EnsureSubscriptionIsActive`) | `402` `no_subscription` | redirect to `upgrade_route` |
| Plan does not grant the feature | `403` `feature_not_in_plan` | redirect to `upgrade_route` |
| Allowance spent | `402` `limit_reached` | redirect to `upgrade_route` |

Set `quotas.middleware.upgrade_route` to your pricing route and a refused browser lands there with a `quotas-error` flash message. Leave it null and you get the status code alone.

An authenticated user that is not an Eloquent model (a `GenericUser` from a custom guard, for instance) holds no subscription and no plan. It gets the `no_subscription` and `feature_not_in_plan` refusals.

## The `Quotas` facade

You can run the same operations without a billable model, through the `Quotas` facade (`VimaTech\LaravelQuotas\Facades\Quotas`, registered as the `Quotas` alias by package discovery):

```php
use VimaTech\LaravelQuotas\Enums\BillingInterval;
use VimaTech\LaravelQuotas\Facades\Quotas;

Quotas::plans();                                  // Collection of active plans
Quotas::plan('pro');                              // Plan, by slug
Quotas::currentPlan($user);                       // Plan|null

Quotas::canUse($user, 'executions');              // bool
Quotas::increment($user, 'executions', 5);        // throws UsageLimitExceededException
Quotas::remaining($user, 'executions');           // int|null, null when unlimited

Quotas::subscribe($user, 'pro', BillingInterval::Yearly);
Quotas::cancel($user, immediately: true);
Quotas::resume($user);
```

`subscribe`, `cancel` and `resume` write to the local subscriptions table. Under a Cashier resolver, `subscribe` throws `LocalSubscriptionsDisabledException`, `cancel` throws `NoActiveSubscriptionException` and `resume` throws `SubscriptionNotCancelledException`.

The facade cannot change a plan. `swap` is shadowed by Laravel's own `Facade::swap()`, which replaces the facade's instance. Call `swapPlan()` on the billable, or `app(\VimaTech\LaravelQuotas\Managers\EntitlementManager::class)->swap($user, 'business')`.

`planManager()`, `quotaManager()` and `subscriptionManager()` return the underlying managers.

## Type-hinting a billable

Two interfaces describe what the trait adds, so your code can say which half it needs:

```php
use VimaTech\LaravelQuotas\Contracts\ManagesLocalSubscription;
use VimaTech\LaravelQuotas\Contracts\QuotaAware;

class User extends Authenticatable implements QuotaAware, ManagesLocalSubscription
{
    use HasQuotas;
}
```

`QuotaAware` is the read side (plan, features, usage). It behaves the same whoever owns the subscription. `ManagesLocalSubscription` is the write side, and it throws under a Cashier resolver. Implement the one you use.
