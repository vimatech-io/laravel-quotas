# How quotas reset

When an allowance comes back, how to change the cadence, and where the anniversary comes from.

Allowances are measured from the subscription's anniversary, not from the calendar. Subscribe on the 20th and the allowance returns on the 20th. An anniversary on the 31st clamps to the last day of shorter months, as providers do.

Resets happen two ways:

- Lazily, the first time a counter is read or incremented in a new period. Correctness never depends on your scheduler.
- Through a sweep, so counters nobody touches also return to zero and dashboards read correctly:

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

## When a counter cannot be reset

A counter that cannot be reset does not stop the sweep. One example: under a Cashier resolver, a billable model without Cashier's `Billable` trait. Every other counter is still reset. The command then lists the first 20 failures and counts the rest. It reports a `UsageResetFailedException` to your exception handler and exits with a failure code.

## Where the anniversary comes from

- `local`: the subscription's `current_period_start`, falling back to its `created_at`.
- `cashier-stripe` and `cashier-paddle`: the Cashier subscription's `created_at`.

Cashier's `subscriptions` table has no billing period column, and this package never calls the provider. So when the billing cycle moves at Stripe or Paddle (a plan change that resets the cycle, a new billing anchor), quotas keep renewing on the creation anniversary, not on the invoice date.

If your app adds a `current_period_start` column to Cashier's `subscriptions` table and keeps it in sync from the provider's webhooks, the resolver uses it instead. A feature anchored to the calendar does not depend on the anniversary at all.

## Renewing on the calendar

A feature can renew on the calendar instead of the subscription's anniversary, whoever holds the subscription:

```php
'quotas' => [
    // Executions renew on the 1st of the month, in the application
    // timezone, even when the subscription anniversary falls on another day:
    'feature_anchors' => ['executions' => 'calendar'],
],
```

A feature absent from `feature_anchors` keeps following the subscription. An unknown anchor value throws `InvalidArgumentException`.

## Knowing when the allowance comes back

```php
use VimaTech\LaravelQuotas\Managers\QuotaManager;

app(QuotaManager::class)->periodEndsAt($user, 'executions'); // CarbonImmutable|null
```

`periodEndsAt()` returns the moment a feature's allowance next resets, following both `feature_intervals` and `feature_anchors`. It is `null` on the `manual` interval, where nothing rolls over on its own.
