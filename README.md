<a href="https://vimatech.io/open-source">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://vimatech.io/packages/header/laravel-quotas/dark.webp">
    <img alt="Laravel Quotas" src="https://vimatech.io/packages/header/laravel-quotas/light.webp">
  </picture>
</a>

# Feature entitlements and usage quotas for Laravel SaaS

[![CI](https://github.com/vimatech-io/laravel-quotas/actions/workflows/ci.yml/badge.svg)](https://github.com/vimatech-io/laravel-quotas/actions/workflows/ci.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/vimatech/laravel-quotas.svg)](https://packagist.org/packages/vimatech/laravel-quotas)
[![Total Downloads](https://img.shields.io/packagist/dt/vimatech/laravel-quotas.svg)](https://packagist.org/packages/vimatech/laravel-quotas)
[![License](https://img.shields.io/packagist/l/vimatech/laravel-quotas.svg)](https://packagist.org/packages/vimatech/laravel-quotas)

Laravel Quotas decides what an account can do and how much of it can be used, from the plan the account holds. It reads subscriptions from Cashier or from its own table, and enforces features and usage limits locally.

## Why Laravel Quotas?

**This package does not charge anyone.** Laravel Cashier already does that: checkout, payment methods, proration, dunning, invoices, the billing portal. What Cashier does not answer is the question your app asks on every request: *can this account do this, and has it used up its allowance?*

That is the whole job here. You keep Cashier for the money. This package reads the subscription Cashier holds, maps it to a plan, and enforces the plan's features and quotas locally.

It is not Pennant either. Pennant decides whether a flag is on for a user, and it is the right tool for that. It does not count: no usage counter, no allowance, no billing period, no atomic ceiling. Pennant opens or closes the door. This package counts how many times you went through, and closes the door when the plan says you are done.

## Features

| Feature | Supported |
|---|---|
| Feature gates: `$user->hasFeature('api')`, plus route middleware | Yes |
| Usage quotas, enforced atomically under a row lock, so two concurrent requests cannot both pass the check and overshoot the limit | Yes |
| Automatic periods: allowances roll over on the subscription's anniversary, lazily on read and through a scheduled sweep | Yes |
| Plan catalogue: features, limits and prices, mapped to your provider's price ids | Yes |
| Any billable model: usage is polymorphic, so `Team` and `Organization` work as well as `User` | Yes |
| Cashier Stripe, Cashier Paddle, or neither: one small interface decides where subscriptions come from | Yes |
| Charging customers, checkout, invoices | No (use Cashier) |
| Calling Stripe or Paddle | No |

## Requirements

- PHP 8.3, 8.4 or 8.5
- Laravel 12 or 13

## Installation

```bash
composer require vimatech/laravel-quotas:^2.0
```

```bash
php artisan vendor:publish --tag=quotas-config
php artisan vendor:publish --tag=quotas-migrations
php artisan migrate
```

## Upgrading

Coming from 1.x? Version 2.0 changes how cancelling, resuming and swapping plans work. Follow the [upgrade steps in the changelog](https://github.com/vimatech-io/laravel-quotas/blob/main/CHANGELOG.md#200---2026-12-17). They include three SQL queries to clean up rows cancelled under 1.x.

What you will notice: `resumeSubscription()` now throws `SubscriptionNotResumableException` for a subscription that was cancelled immediately, was past due, or was a lifetime grant. In 1.x the call succeeded and gave the access back.

## Quick start

### 1. Add the trait to your billable model

```php
use VimaTech\LaravelQuotas\Traits\HasQuotas;

class User extends Authenticatable
{
    use HasQuotas;   // sits alongside Laravel\Cashier\Billable without colliding
}
```

### 2. Choose where subscriptions come from

```php
// config/quotas.php
'subscriptions' => [
    'resolver' => 'cashier-stripe',   // or 'cashier-paddle', or 'local'
],
```

| Resolver | Subscriptions live in | Use when |
|---|---|---|
| `cashier-stripe` | `laravel/cashier` | Stripe charges your customers |
| `cashier-paddle` | `laravel/cashier-paddle` | Paddle charges your customers |
| `local` | this package's own table | seats granted by hand, self-hosted licences, internal tenants, free tiers |

You can also point `resolver` at your own class (see [Writing your own resolver](#writing-your-own-resolver)).

### 3. Define plans

```php
use VimaTech\LaravelQuotas\DTOs\PlanData;
use VimaTech\LaravelQuotas\Managers\PlanManager;

app(PlanManager::class)->create(new PlanData(
    name: 'Pro',
    slug: 'pro',
    monthlyPrice: 2900,               // display only; the provider owns real pricing
    features: ['agents', 'api', 'webhooks'],
    limits: ['executions' => 1000, 'agents' => 10],
    gatewayPrices: ['stripe' => ['price_pro_monthly', 'price_pro_yearly']],
    trialDays: 14,
));
```

### 4. Sell the plan through Cashier

This package never touches the checkout. That stays Cashier's:

```php
return $user->newSubscription('default', 'price_pro_monthly')
    ->trialDays(14)
    ->checkout([
        'success_url' => route('billing.success'),
        'cancel_url' => route('billing.cancel'),
    ]);
```

### 5. Gate features and count usage

```php
$user->hasFeature('api');            // does the plan grant it at all?
$user->canUse('executions');         // granted, and allowance not spent?
$user->hasReachedLimit('executions');

$user->incrementUsage('executions');       // throws if it would exceed the limit
$user->incrementUsage('executions', 5);

$user->usageOf('executions');        // 42
$user->remainingUsage('executions'); // 958, or null when unlimited
$user->hasUnlimited('executions');   // bool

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

### 6. Protect routes

```php
use VimaTech\LaravelQuotas\Middleware\EnsureFeatureIsAvailable;
use VimaTech\LaravelQuotas\Middleware\EnsureSubscriptionIsActive;

Route::middleware(EnsureSubscriptionIsActive::class)->group(function () {
    Route::middleware(EnsureFeatureIsAvailable::class.':agents')->group(function () {
        // granted the feature, and allowance not spent
    });
});
```

## Plans: features and limits

`gatewayPrices` links Cashier to this package: the monthly and yearly prices of a plan grant the same features.

- Only features listed in `features` are granted. A key in `limits` alone grants nothing.
- A limit of `-1` means unlimited.
- A feature absent from `limits`, or with a `null` limit, is unlimited too.

## A plan for billables with no subscription

```php
// config/quotas.php
'subscriptions' => [
    'default_plan' => env('QUOTAS_DEFAULT_PLAN', 'free'),
],
```

`default_plan` is the slug of the plan a billable holds while it has no subscription. Use it for a free tier. It applies under every resolver, custom ones included.

- `isSubscribed()` stays `false` for such a billable: it holds the default plan, it is not subscribed to it.
- A billable whose subscription maps to no plan (a `gateway_prices` entry that does not exist) does not fall back to the default plan. A pricing mistake never hides behind free access.
- A slug that matches no plan throws `PlanNotFoundException`.
- Leave it unset and a billable with no subscription has no plan.

## How the Cashier resolvers work

This package **never talks to Stripe or Paddle** and needs none of their API keys. Each layer answers its own question:

1. **The provider** knows whether the card went through, and says so by webhook.
2. **Cashier** receives those webhooks and keeps its local `subscriptions` table in sync. Its `valid()` method decides whether a subscription currently grants access.
3. **This package** reads that local table on each request (no network call, ever) and translates the subscribed price ids into one of your plans.

Two things to know before you wire it up:

- The provider keys live in **Cashier's** configuration, not here. If Cashier works, this package works on top of it with the `resolver` line and the `gatewayPrices` on your plans.
- Entitlements are only as fresh as Cashier's webhooks. If they are not configured, Cashier's table stops moving and this package enforces stale data. Follow Cashier's installation guide, including `cashier:webhook`.

## Retried jobs

`incrementUsage()` takes no idempotency key: every call consumes. A queued job that increments and is then retried (a timeout, an exception after the increment) consumes twice.

Increment once the work has succeeded. Or record in your own table which operation already consumed, and skip the call on a retry.

## Route refusals

The middlewares share one memoised plan lookup per request, so stacking them costs a single subscription resolution. They tell four refusals apart, because each one is a different screen and three of them are a sale:

| Situation | API | Browser |
|---|---|---|
| Not authenticated | `401` | redirect to login |
| No active subscription (`EnsureSubscriptionIsActive`) | `402` `no_subscription` | redirect to `upgrade_route` |
| Plan does not grant the feature | `403` `feature_not_in_plan` | redirect to `upgrade_route` |
| Allowance spent | `402` `limit_reached` | redirect to `upgrade_route` |

Set `quotas.middleware.upgrade_route` to your pricing route and a refused browser lands there with a `quotas-error` flash message. Leave it null and you get the status code alone.

An authenticated user that is not an Eloquent model (a `GenericUser` from a custom guard, for instance) holds no subscription and no plan. It gets the `no_subscription` and `feature_not_in_plan` refusals.

## How quotas reset

Allowances are measured from the subscription's anniversary, not from the calendar. Subscribe on the 20th and the allowance returns on the 20th. An anniversary on the 31st clamps to the last day of shorter months, as providers do.

Resets happen two ways:

- **Lazily**, the first time a counter is read or incremented in a new period. Correctness never depends on your scheduler.
- **Through a sweep**, so counters nobody touches also return to zero and dashboards read correctly:

```bash
php artisan quotas:reset
```

The command is registered on the scheduler daily. Turn that off with `quotas.quotas.schedule_reset` if you would rather run it yourself.

```php
'quotas' => [
    'reset_interval' => 'monthly',   // daily, weekly, monthly, yearly, manual
    'schedule_reset' => true,

    // Features that follow their own cadence instead of the default.
    // Here, AI tokens come back every week while exports stay monthly:
    'feature_intervals' => ['ai_tokens' => 'weekly'],
],
```

`manual` never rolls over on its own: you call `$user->resetUsage('feature')`.

### When a counter cannot be reset

A counter that cannot be reset does not stop the sweep. One example: under a Cashier resolver, a billable model without Cashier's `Billable` trait. Every other counter is still reset. The command then lists the first 20 failures and counts the rest. It reports a `UsageResetFailedException` to your exception handler and exits with a failure code.

### Where the anniversary comes from

- **`local`**: the subscription's `current_period_start`, falling back to its `created_at`.
- **`cashier-stripe` and `cashier-paddle`**: the Cashier subscription's `created_at`.

Cashier's `subscriptions` table has no billing period column, and this package never calls the provider. So when the billing cycle moves at Stripe or Paddle (a plan change that resets the cycle, a new billing anchor), quotas keep renewing on the creation anniversary, not on the invoice date.

If your app adds a `current_period_start` column to Cashier's `subscriptions` table and keeps it in sync from the provider's webhooks, the resolver uses it instead. A feature anchored to the calendar (below) does not depend on the anniversary at all.

### Renewing on the calendar

A feature can renew on the calendar instead of the subscription's anniversary, whoever holds the subscription:

```php
'quotas' => [
    // Executions renew on the 1st of the month, in the application
    // timezone, even when the subscription anniversary falls on another day:
    'feature_anchors' => ['executions' => 'calendar'],
],
```

A feature absent from `feature_anchors` keeps following the subscription. An unknown anchor value throws `InvalidArgumentException`.

### Knowing when the allowance comes back

```php
use VimaTech\LaravelQuotas\Managers\QuotaManager;

app(QuotaManager::class)->periodEndsAt($user, 'executions'); // CarbonImmutable|null
```

`periodEndsAt()` returns the moment a feature's allowance next resets, following both `feature_intervals` and `feature_anchors`. It is `null` on the `manual` interval, where nothing rolls over on its own.

## Standing limits: counting things that exist, not things consumed

Not every number in a pricing grid is consumed. "2,000 AI tokens a month" is: it spends down and comes back. "3 projects" is not: deleting a project must free a slot at once, and no period should refill it.

Usage counters only go up and reset by period, so they are the wrong tool for standing limits. Let the plan carry the ceiling and your own tables carry the count:

```php
$plan = $user->currentPlan();

if ($plan === null || ! $plan->hasFeature('projects')) {
    throw FeatureNotAvailableException::notGranted('projects');
}

if (! $plan->isUnlimited('projects') && $user->projects()->count() >= $plan->usageLimit('projects')) {
    throw FeatureNotAvailableException::limitReached('projects');
}
```

`usageLimit()` returns the plan's limit for the feature. It returns `Usage::UNLIMITED` (`-1`) when the plan grants the feature without naming a limit, and `0` for a feature not listed in `features`. `isUnlimited()` is true only for a feature the plan grants with no ceiling.

Gate on these two, not on `getLimit()`. It returns the raw value stored in `limits` (`null` when there is none), whether or not the plan grants the feature. Do not default a missing limit to `0`: a feature absent from `limits` is unlimited, not forbidden.

Deleting needs no quota code: the count drops and the slot is free.

## Without a payment provider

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

### Cancelling

The billing interval is what "cancel at period end" measures against. A yearly subscriber who cancels on day one keeps the year they paid for.

Three kinds of subscription have no paid period to keep:

- A trial cancelled at period end stops when the trial ends.
- A past-due subscription stops at once.
- A lifetime subscription stops at once.

**Cancelling a lifetime subscription is irreversible**, even with the default `cancelSubscription()`. It has no period end to wait for, so it ends at once, and an ended subscription cannot be resumed. Only cancel a lifetime grant you mean to revoke.

### Resuming

`resumeSubscription()` undoes a cancellation whose term is still running, and nothing else. The subscription comes back as a trial while its trial date is still ahead, and active otherwise. It keeps its billing period.

It throws:

- `SubscriptionNotResumableException` once the term has ended. That is immediately the case for an immediate, past-due or lifetime cancellation.
- `AlreadySubscribedException` when another subscription of the billable is current.

If your application moves a subscription out of `PastDue` or `Trialing` itself (a recovered payment, a trial converted early), the next cancellation clears the `past_due_since` and `trial_ends_at` that no longer describe it.

### Subscribing and swapping

`subscribe()` starts the plan's trial for every new subscription, including for a billable that already had one. This package does not track trials across subscriptions. If you want one trial per customer, check `$user->subscriptions()` before subscribing them again.

`swapPlan()` keeps every usage counter with its count. A feature the new plan does not grant keeps its count with a limit of `0`, so swapping down and back up within a period does not hand the allowance back.

Three refusals are deliberate:

- `subscribe()` throws `AlreadySubscribedException` when an active subscription already exists. Two of them for one billable is not a state this package can reason about, and a double-clicked form is enough to produce it.
- `subscribe()` and `swapPlan()` throw `PlanNotFoundException` for a deactivated plan: a plan you took off the catalogue must not stay purchasable by slug. Plans already subscribed to keep resolving after they are retired, so nobody loses what they bought.
- Under a Cashier resolver, creating and cancelling subscriptions is Cashier's job. A local "subscription" nobody pays for is the bug this design exists to prevent. The local table is empty there, so these calls throw:

| Call | Exception under a Cashier resolver |
|---|---|
| `subscribe()` | `LocalSubscriptionsDisabledException` |
| `cancelSubscription()` | `NoActiveSubscriptionException` |
| `swapPlan()` | `NoActiveSubscriptionException` |
| `resumeSubscription()` | `SubscriptionNotCancelledException` |

### Concurrency

Concurrent calls for one billable are serialised by locking the billable's row. This needs the billable model and the subscriptions table on the same database connection. On separate connections the check still runs, but two simultaneous requests can both pass it.

The lock is a `SELECT ... FOR UPDATE` on the billable's row (your `users` row, say), held until the transaction commits. When you call `subscribe()` inside your own transaction, that is the end of yours. `swapPlan()`, `resumeSubscription()` and the first `incrementUsage()` of a feature that has no counter yet take the same lock.

Any other transaction that holds or updates that row makes them wait, and they make it wait. Keep transactions that write the billable short.

#### On MariaDB 11.8 and later

`innodb_snapshot_isolation` is on by default. If your transaction read before calling `subscribe()` or the first `incrementUsage()` of a feature, the call can fail with a `DeadlockException` instead of the package's own exception. Retry your transaction. Calls outside a transaction of yours are not affected. The race tests run on MySQL and PostgreSQL in CI, not on MariaDB.

## Events

| Event | Dispatched when |
|---|---|
| `UsageLimitReached` | a counter reaches its limit |
| `UsageReset` | a counter rolls over into a new period |
| `SubscriptionCreated` | a local subscription is created |
| `SubscriptionCancelled` | a local subscription is cancelled |
| `PlanChanged` | a local subscription's plan is swapped |

The last three fire for the `local` resolver only. Under Cashier, listen to Cashier's own webhook events.

`UsageReset` fires for every counter that rolls over, including the counter of a feature the billable's current plan no longer grants (counters are kept across plan changes). A listener that announces an allowance is back should check `$billable->hasFeature($event->feature)` first.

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

## Writing your own resolver

Four methods, no payment logic:

```php
use VimaTech\LaravelQuotas\Contracts\SubscriptionResolverInterface;

final class LicenceServerResolver implements SubscriptionResolverInterface
{
    public function resolvePlan(Model $billable): ?Plan { /* ... */ }
    public function isSubscribed(Model $billable): bool { /* ... */ }
    public function onTrial(Model $billable): bool { /* ... */ }
    public function anchor(Model $billable): ?CarbonImmutable { /* ... */ }
}
```

```php
'subscriptions' => ['resolver' => LicenceServerResolver::class],
```

`anchor()` returns the date quota periods are measured from. Derive it from data you already hold: it runs on ordinary requests and must never make a network call.

### Reading the local table too

Say your resolver also reads this package's own subscriptions table. For example, a Paddle resolver with a lifetime-deal fallback, or a Stripe resolver with manually granted internal tenants. Then declare the `LocalSubscriptionSource` marker as well.

It lets `subscribe()`, `swapPlan()` and `cancelSubscription()` write the local table while your resolver is active. Without it they throw, so a resolver that only reads a payment provider cannot hand out local subscriptions nobody pays for.

```php
final class PaddleWithLocalFallbackResolver implements LocalSubscriptionSource, SubscriptionResolverInterface
{
    // try Paddle first, fall back to the local table
}
```

## Configuration

The full list is in `config/quotas.php`. The keys that matter most:

```php
'subscriptions' => [
    'resolver' => env('QUOTAS_RESOLVER', 'local'),
    'cashier_type' => env('QUOTAS_CASHIER_TYPE', 'default'),
    'default_plan' => env('QUOTAS_DEFAULT_PLAN'),
],

'quotas' => [
    'reset_interval' => env('QUOTAS_RESET_INTERVAL', 'monthly'),
    'schedule_reset' => env('QUOTAS_SCHEDULE_RESET', true),
],

'middleware' => [
    // Name your pricing route and a refused browser request lands there
    // instead of an error page. API requests always get the status code.
    'upgrade_route' => env('QUOTAS_UPGRADE_ROUTE'),
],

'cache' => [
    'enabled' => true,
    'ttl' => 60,   // usage counters are read far more often than they change
],
```

### Cache

A write invalidates the cached counter once its transaction commits, and nothing is cached from inside a transaction. A rollback can never leave a stale count behind.

#### If your gates must never lag

Lower `ttl`, or disable the cache. Otherwise, rely on `incrementUsage()` to enforce the limit, as the next part explains.

#### The remaining race

A read that loaded the counter just before a concurrent write committed can store that older count after the invalidation. Within the TTL, `canUse()`, `usageOf()`, `remainingUsage()` and `EnsureFeatureIsAvailable` are advisory. They may let a request through that `incrementUsage()` then refuses. `incrementUsage()` reads the locked row, never the cache, so rely on it.

#### Inside a transaction

An application that wraps every request in a transaction, or a test suite using `RefreshDatabase`, reads every counter from the database. The cache only serves reads made outside a transaction.

#### One database per tenant

A cached counter is keyed by `quotas.cache.prefix`, the billable's morph class, its key and the feature. It is not keyed by database connection. With one database per tenant and one shared cache store, two tenants whose billables have the same class and id share a counter.

Give each tenant its own key space when tenancy starts. Use a per-tenant `quotas.cache.prefix` or `quotas.cache.store`, or a cache store your tenancy package already prefixes per tenant. Otherwise set `quotas.cache.enabled` to `false`.

## Testing

```bash
composer test        # Pest
composer analyse     # PHPStan level 6
composer format      # Pint
```

The Cashier resolvers are tested against fixtures that reproduce Cashier's surface, so the suite runs without Cashier installed.

## Changelog

See the [changelog](https://github.com/vimatech-io/laravel-quotas/blob/main/CHANGELOG.md).

## Contributing

Contributions are welcome. Run `composer test`, `composer analyse` and `composer format` before you open a pull request. See [CONTRIBUTING](https://github.com/vimatech-io/laravel-quotas/blob/main/CONTRIBUTING.md).

## Security

Do not open a public issue for a vulnerability. Follow the [security policy](https://github.com/vimatech-io/laravel-quotas/blob/main/SECURITY.md).

## License

MIT. See the [license file](https://github.com/vimatech-io/laravel-quotas/blob/main/LICENSE.md).

## Credits

Built and maintained by [Vimatech](https://vimatech.io).
Created by [Adel Zemzemi](https://adelzemzemi.com/?utm_source=github&utm_medium=package&utm_campaign=laravel-quotas), Senior Laravel Consultant for SaaS.
