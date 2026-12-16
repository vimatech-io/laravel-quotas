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

**This package does not charge anyone.** Laravel Cashier already does that, and
does it well: checkout, payment methods, proration, dunning, invoices, the
Stripe billing portal. What Cashier does not answer is the question your
application asks on every request: *is this account allowed to do this, and has
it used up its allowance?*

That is the entire job here. You keep Cashier for the money; this package reads
whichever subscription Cashier holds, maps it to a plan, and enforces the plan's
features and quotas locally.

**And it is not Pennant.** Laravel Pennant decides whether a flag is on for a
user, and it is the right tool for that. It does not count. There is no usage
counter, no allowance, no billing period, no atomic ceiling. Pennant opens or
closes the door; this package counts how many times you went through it, and
closes the door when the plan says you are done.

## What you get

- **Feature gates**: `$user->hasFeature('api')`, plus route middleware.
- **Usage quotas**: counters enforced atomically under a row lock, so
  concurrent requests cannot both pass the check and overshoot the limit.
- **Automatic periods**: allowances roll over on the subscription's
  anniversary, lazily on read and through a scheduled sweep.
- **A plan catalogue**: features, limits and prices, mapped to your provider's
  price ids.
- **Any billable model**: usage is polymorphic, so `Team` and `Organization`
  work as well as `User`.
- **Cashier Stripe, Cashier Paddle, or neither**: one small interface decides
  where subscriptions come from.

## Requirements

- PHP 8.3+
- Laravel 12 or 13

## Installation

```bash
composer require vimatech/laravel-quotas
```

```bash
php artisan vendor:publish --tag=quotas-config
php artisan vendor:publish --tag=quotas-migrations
php artisan migrate
```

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

You may also point `resolver` at your own class implementing
`SubscriptionResolverInterface`.

#### A plan for billables with no subscription

```php
// config/quotas.php
'subscriptions' => [
    'default_plan' => env('QUOTAS_DEFAULT_PLAN', 'free'),
],
```

`default_plan` is the slug of the plan a billable holds while it has no
subscription, for a free tier. It applies under every resolver, custom ones
included. `isSubscribed()` stays `false` for such a billable: it holds the
default plan, it is not subscribed to it. A billable whose subscription maps to
no plan at all (a `gateway_prices` entry that does not exist) does not fall back
to the default plan either, so a pricing mistake never hides behind free
access. A slug that matches no plan throws `PlanNotFoundException`. Leave it
unset and a billable with no subscription simply has no plan.

#### How the Cashier resolvers work, and what they never do

This package **never talks to Stripe or Paddle** and needs none of their API
keys. Verification is layered, and each layer owns its own question:

1. **The provider** knows whether the card went through, and says so by
   webhook.
2. **Cashier** receives those webhooks and keeps its local `subscriptions`
   table in sync. Its `valid()` method is the authority on whether a
   subscription currently grants access.
3. **This package** reads that local table on each request (no network call,
   ever) and translates the subscribed price ids into one of your plans.

Two consequences worth knowing before you wire it up:

- The provider keys live in **Cashier's** configuration, not here. If a
  Cashier setup works, this package works on top of it with nothing more than
  the `resolver` line above and `gatewayPrices` on your plans.
- The freshness of entitlements is exactly the freshness of Cashier's
  webhooks. If those are not configured, Cashier's table stops moving and this
  package will faithfully enforce stale data: the weak link in that setup is
  the webhook, not the quota. Follow Cashier's own installation guide,
  including `cashier:webhook`.

### 3. Define plans

A plan is a catalogue entry: what it grants, how much of it, and which provider
prices it is sold under.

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

`gatewayPrices` is the link between Cashier and this package: monthly and yearly
prices for the same plan grant the same features. A limit of `-1` means
unlimited; a feature absent from `limits`, or with a `null` limit, is unlimited
too. Only features listed in `features` are granted: a key in `limits` alone
grants nothing.

### 4. Sell the plan through Cashier

Nothing in this package touches the checkout, that stays Cashier's:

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

`incrementUsage()` is the one that enforces. It re-reads the counter under a row
lock, so two concurrent requests on the last unit cannot both succeed:

```php
public function store(Request $request)
{
    $request->user()->incrementUsage('executions');   // UsageLimitExceededException

    // ...
}
```

`incrementUsage()` takes no idempotency key: every call consumes. A queued job
that increments and is then retried (a timeout, an exception after the
increment) consumes twice. Increment once the work has succeeded, or record in
your own table which operation already consumed and skip the call on a retry.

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

Both middlewares share one memoised plan lookup per request, so stacking them
costs a single subscription resolution.

They distinguish four refusals, because they are different screens and three
of them are a sale:

| Situation | API | Browser |
|---|---|---|
| Not authenticated | `401` | redirect to login |
| No active subscription (`EnsureSubscriptionIsActive`) | `402` `no_subscription` | redirect to `upgrade_route` |
| Plan does not grant the feature | `403` `feature_not_in_plan` | redirect to `upgrade_route` |
| Allowance spent | `402` `limit_reached` | redirect to `upgrade_route` |

An authenticated user that is not an Eloquent model (a `GenericUser` from a
custom guard, for instance) holds no subscription and no plan, so it gets the
`no_subscription` and `feature_not_in_plan` refusals.

Set `quotas.middleware.upgrade_route` to your pricing route and a turned-away
browser lands there with a `quotas-error` flash message. Leave it null and the
status code stands on its own.

## How quotas reset

Allowances are measured from the subscription's anniversary, not from the
calendar. Subscribe on the 20th and the allowance returns on the 20th, not on
the 1st because the month happened to turn over. An anniversary on the 31st
clamps to the last day of shorter months, the same rule providers apply.

Resets happen two ways:

- **Lazily**, the first time a counter is read or incremented in a new period.
  This is what makes correctness independent of your scheduler.
- **Through a sweep**, so counters nobody touches also return to zero and
  dashboards read correctly:

```bash
php artisan quotas:reset
```

The command is registered on the scheduler daily. Turn that off with
`quotas.quotas.schedule_reset` if you would rather run it yourself.

A counter that cannot be reset (under a Cashier resolver, a billable model
without Cashier's `Billable` trait, for instance) does not stop the sweep. Every
other counter is still reset; the command then lists the first 20 failures,
counts the rest, reports a `UsageResetFailedException` to your exception
handler and exits with a failure code.

```php
'quotas' => [
    'reset_interval' => 'monthly',   // daily, weekly, monthly, yearly, manual
    'schedule_reset' => true,

    // Features that follow their own cadence instead of the default:
    // AI tokens back every week next to exports that stay monthly:
    'feature_intervals' => ['ai_tokens' => 'weekly'],
],
```

Where the anniversary comes from depends on the resolver:

- **`local`**: the subscription's `current_period_start`, falling back to its
  `created_at`.
- **`cashier-stripe` and `cashier-paddle`**: the Cashier subscription's
  `created_at`. Cashier's `subscriptions` table has no billing period column,
  and this package never calls the provider, so when the billing cycle moves
  at Stripe or Paddle (a plan change that resets the cycle, a new billing
  anchor) quotas keep renewing on the creation anniversary rather than on the
  invoice date. If your application adds a `current_period_start` column to
  Cashier's `subscriptions` table and keeps it in sync from the provider's
  webhooks, the resolver uses it instead. A feature anchored to the calendar
  (below) does not depend on the anniversary at all.

`manual` never rolls over on its own: you call `$user->resetUsage('feature')`.

A feature can also renew on the calendar instead of the subscription's
anniversary, whoever holds the subscription:

```php
'quotas' => [
    // Executions renew on the 1st of the month, in the application
    // timezone, even for a billable whose subscription anniversary falls on
    // a different day:
    'feature_anchors' => ['executions' => 'calendar'],
],
```

A feature absent from `feature_anchors` keeps following the subscription. An
unknown anchor value throws `InvalidArgumentException`.

### Knowing when the allowance comes back

```php
use VimaTech\LaravelQuotas\Managers\QuotaManager;

app(QuotaManager::class)->periodEndsAt($user, 'executions'); // CarbonImmutable|null
```

`periodEndsAt()` reports the instant a feature's allowance is next due to reset,
respecting both `feature_intervals` and `feature_anchors`. It is `null` on the
`manual` interval, since nothing there rolls over on its own.

## Standing limits: counting things that exist, not things consumed

Not every number in a pricing grid is a consumable. "2 000 AI tokens a month"
is one: it spends down and comes back. "3 projects" is not: deleting a project
must free a slot immediately, and no period should ever refill it.

Usage counters only go up and reset by period, so they are the wrong tool for
standing limits. For those, the plan carries the ceiling and your own tables
carry the count:

```php
$plan = $user->currentPlan();

if ($plan === null || ! $plan->hasFeature('projects')) {
    throw FeatureNotAvailableException::notGranted('projects');
}

if (! $plan->isUnlimited('projects') && $user->projects()->count() >= $plan->usageLimit('projects')) {
    throw FeatureNotAvailableException::limitReached('projects');
}
```

`usageLimit()` returns the plan's limit for the feature, `Usage::UNLIMITED`
(`-1`) when the plan grants it without naming one, and `0` for a feature not
listed in `features`. `isUnlimited()` is true only for a feature the
plan grants with no ceiling. Gate on these two, not on `getLimit()`, which
returns the raw value stored in `limits` (`null` when there is none) whether or
not the plan grants the feature. Do not default a missing limit to `0`: a
feature absent from `limits` is unlimited, not forbidden.

Deletion needs no quota code at all: the count drops, the slot is free.

## Without a payment provider

With `resolver => 'local'`, this package stores subscriptions itself. Useful for
manually granted seats, internal tenants and free tiers, and the only resolver
supporting several billable types at once:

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

The interval is what "cancel at period end" measures against: a yearly
subscriber who cancels on day one keeps the year they were charged for. Three
subscriptions hold no paid period to keep: a trial cancelled at period end
stops when the trial ends, and a past-due or lifetime subscription stops at
once.

**Cancelling a lifetime subscription is irreversible**, even with the default
`cancelSubscription()`: it has no period end to wait for, so it ends at once,
and an ended subscription cannot be resumed. Only cancel a lifetime grant you
mean to revoke.

`resumeSubscription()` undoes a cancellation whose term is still running, and
nothing else. The subscription comes back as a trial while its trial date is
still ahead, and active otherwise, and keeps its billing period. It throws
`SubscriptionNotResumableException` once the term has ended, which is at once
for an immediate, past-due or lifetime cancellation, and
`AlreadySubscribedException` when another subscription of the billable is
current.

If your application moves a subscription out of `PastDue` or `Trialing` itself
(a recovered payment, a trial converted early), the next cancellation clears the
`past_due_since` and `trial_ends_at` that no longer describe it.

`subscribe()` starts the plan's trial for every new subscription, including
for a billable that already had one: this package does not track trials
across subscriptions. If one trial per customer matters, check
`$user->subscriptions()` before subscribing them again.

If your application moves a subscription out of `PastDue` or `Trialing` itself
(a recovered payment, a trial converted early), the next cancellation clears the
`past_due_since` and `trial_ends_at` that no longer describe it.

`swapPlan()` keeps every usage counter with its count. A feature the new plan
does not grant keeps its count with a limit of `0`, so swapping down and back up
within a period does not hand the allowance back.

Two refusals are deliberate. `subscribe()` throws
`AlreadySubscribedException` when an active subscription already exists: two
of them for one billable is not a state this package can reason about, and a
double-clicked form is enough to produce it. Concurrent calls are serialised by
locking the billable's row, which needs the billable model and the
subscriptions table on the same database connection; on separate connections
the check still runs, but two simultaneous requests can both pass it.

That lock is a `SELECT ... FOR UPDATE` on the billable's row (your `users` row,
say), held until the transaction commits; when you call `subscribe()` inside
your own transaction, that is the end of yours. `swapPlan()`, `resumeSubscription()`
and the first `incrementUsage()` of a feature that has no counter yet take the
same lock. Any other transaction that holds or updates that row makes them
wait, and they make it wait: keep transactions that write the billable short.

And both `subscribe()` and
`swapPlan()` throw `PlanNotFoundException` for a deactivated plan: a plan you
have taken off the catalogue must not stay purchasable by slug. Plans already
subscribed to keep resolving after they are retired, so nobody loses what they
bought.

Under a Cashier resolver, `subscribe()` throws
`LocalSubscriptionsDisabledException`: creating and cancelling subscriptions is
Cashier's job there, not this package's. That refusal is deliberate: a local
"subscription" nobody is paying for is exactly the bug this design exists to
prevent. `cancelSubscription()` and `swapPlan()` look up the local subscription
first, and that table is empty under Cashier, so they throw
`NoActiveSubscriptionException`; `resumeSubscription()` throws
`SubscriptionNotCancelledException` for the same reason.

## Events

| Event | Dispatched when |
|---|---|
| `UsageLimitReached` | a counter reaches its limit |
| `UsageReset` | a counter rolls over into a new period |
| `SubscriptionCreated` | a local subscription is created |
| `SubscriptionCancelled` | a local subscription is cancelled |
| `PlanChanged` | a local subscription's plan is swapped |

The last three fire for the `local` resolver only. Under Cashier, listen to
Cashier's own webhook events.

`UsageReset` fires for every counter that rolls over, including the counter of
a feature the billable's current plan no longer grants (a counter is kept across
plan changes). A listener announcing that an allowance is back should check
`$billable->hasFeature($event->feature)` first.

## The `Quotas` facade

The same operations are available without a billable model, through the `Quotas`
facade (`VimaTech\LaravelQuotas\Facades\Quotas`, registered as the `Quotas`
alias by package discovery):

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

`subscribe`, `cancel` and `resume` write to the local subscriptions table. Under
a Cashier resolver `subscribe` throws `LocalSubscriptionsDisabledException`,
`cancel` throws `NoActiveSubscriptionException` and `resume` throws
`SubscriptionNotCancelledException`. The facade cannot change a plan: `swap` is
shadowed by Laravel's own `Facade::swap()`, which replaces the facade's
instance instead. Call `swapPlan()` on the billable, or
`app(\VimaTech\LaravelQuotas\Managers\EntitlementManager::class)->swap($user, 'business')`.
`planManager()`, `quotaManager()` and `subscriptionManager()` return the
underlying managers.

## Type-hinting a billable

Two interfaces describe what the trait adds, so your own code can be explicit
about which half it needs:

```php
use VimaTech\LaravelQuotas\Contracts\ManagesLocalSubscription;
use VimaTech\LaravelQuotas\Contracts\QuotaAware;

class User extends Authenticatable implements QuotaAware, ManagesLocalSubscription
{
    use HasQuotas;
}
```

`QuotaAware` is the read side (plan, features, usage) and behaves the same
whoever owns the subscription. `ManagesLocalSubscription` is the write side, and
throws under a Cashier resolver. Implement whichever you actually use.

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

`anchor()` returns the date quota periods are measured from. Derive it from data
you already hold: it is consulted on ordinary requests and must never make a
network call.

If your resolver also reads this package's own subscriptions table (a Paddle
resolver with an AppSumo-lifetime fallback, a Stripe resolver with manually
granted internal tenants), declare the `LocalSubscriptionSource` marker as
well. That is what authorises `subscribe()`, `swapPlan()` and
`cancelSubscription()` to write the local table while your resolver is active;
without it they throw, because a resolver reading a payment provider alone must
not be able to hand out local subscriptions nobody pays for.

```php
final class PaddleWithSumoResolver implements LocalSubscriptionSource, SubscriptionResolverInterface
{
    // try Paddle first, fall back to the local table
}
```

## Configuration

See `config/quotas.php`. The keys that matter most:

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
    // instead of on an error page. API requests always get the status code.
    'upgrade_route' => env('QUOTAS_UPGRADE_ROUTE'),
],

'cache' => [
    'enabled' => true,
    'ttl' => 60,   // usage counters are read far more often than they change
],
```

A write invalidates the cached counter once its transaction commits, and
nothing is cached from inside a transaction in the first place, so a rollback
can never leave a stale count behind. A read that loaded the counter just
before a concurrent write committed can still store that older count after the
invalidation: within the TTL, `canUse()`, `usageOf()`, `remainingUsage()` and
`EnsureFeatureIsAvailable` are advisory and may let a request through that
`incrementUsage()` then refuses. `incrementUsage()` reads the locked row, never
the cache, and is the one to rely on. Lower `ttl`, or disable the cache, if
your gates must never lag.

An application that wraps every request in a transaction, or a test suite
using `RefreshDatabase`, therefore reads every counter from the database: the
cache only serves reads made outside a transaction.

A cached counter is keyed by `quotas.cache.prefix`, the billable's morph class,
its key and the feature, and nothing else: not the database connection. An
application with one database per tenant and one shared cache store therefore
shares counters between two tenants whose billables have the same class and
id. Give each tenant its own key space when tenancy is initialised: a
per-tenant `quotas.cache.prefix` or `quotas.cache.store`, or a cache store your
tenancy package already prefixes per tenant. Otherwise set
`quotas.cache.enabled` to `false`.

## Testing

```bash
composer test        # Pest
composer analyse     # PHPStan level 6
composer format      # Pint
```

The Cashier resolvers are covered by fixtures reproducing Cashier's surface, so
the suite runs without Cashier installed.

## Contributing

Contributions are welcome.

Please ensure:
- Tests pass (`composer test`)
- PHPStan passes (`composer analyse`)
- Code style is formatted with Pint (`composer format`)

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security Vulnerabilities

Please review our [Security Policy](SECURITY.md) for reporting vulnerabilities.

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.

## Credits

Built and maintained by [Vimatech](https://vimatech.io).
Created by [Adel Zemzemi](https://adelzemzemi.com/?utm_source=github&utm_medium=package&utm_campaign=laravel-quotas), Laravel SaaS architect.
