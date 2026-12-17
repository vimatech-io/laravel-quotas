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

This package does not charge anyone. Laravel Cashier does that: checkout, payment methods, invoices, the billing portal. You keep Cashier for the money.

What your app asks on every request is: can this account do this, and has it used up its allowance? This package reads the subscription Cashier holds, maps it to a plan, and answers locally.

Pennant decides whether a flag is on. It has no usage counter, allowance or billing period. This package counts, and refuses when the plan says you are done.

## Features

| Feature | Supported |
|---|---|
| Feature gates: `$user->hasFeature('api')`, plus route middleware | Yes |
| Usage quotas enforced atomically under a row lock | Yes |
| Automatic periods that roll over on the subscription's anniversary | Yes |
| Plan catalogue: features, limits and prices mapped to your provider's price ids | Yes |
| Any billable model (`User`, `Team`, `Organization`) | Yes |
| Cashier Stripe, Cashier Paddle, or neither | Yes |
| Charging customers, checkout, invoices | No (use Cashier) |
| Calling Stripe or Paddle | No |

## Requirements

- PHP 8.3, 8.4 or 8.5
- Laravel 12 or 13

## Installation

Install the package:

```bash
composer require vimatech/laravel-quotas:^2.0
```

Publish the config and migrations, then migrate:

```bash
php artisan vendor:publish --tag=quotas-config
php artisan vendor:publish --tag=quotas-migrations
php artisan migrate
```

## Quick start

Add the trait to your billable model. It sits alongside Cashier's `Billable` without colliding:

```php
use VimaTech\LaravelQuotas\Traits\HasQuotas;

class User extends Authenticatable
{
    use HasQuotas;
}
```

Choose where subscriptions come from in `config/quotas.php`: `cashier-stripe`, `cashier-paddle` or `local`.

```php
'subscriptions' => [
    'resolver' => 'cashier-stripe',
],
```

Define a plan:

```php
use VimaTech\LaravelQuotas\DTOs\PlanData;
use VimaTech\LaravelQuotas\Managers\PlanManager;

app(PlanManager::class)->create(new PlanData(
    name: 'Pro',
    slug: 'pro',
    monthlyPrice: 2900,               // display only; the provider owns real pricing
    features: ['agents', 'api'],
    limits: ['executions' => 1000],
    gatewayPrices: ['stripe' => ['price_pro_monthly', 'price_pro_yearly']],
    trialDays: 14,
));
```

Gate features and count usage:

```php
$user->hasFeature('api');                 // does the plan grant it?
$user->canUse('executions');              // granted, and allowance not spent?
$user->incrementUsage('executions');      // throws UsageLimitExceededException at the limit
$user->remainingUsage('executions');      // 958, or null when unlimited
```

Protect a route:

```php
use VimaTech\LaravelQuotas\Middleware\EnsureFeatureIsAvailable;

Route::middleware(EnsureFeatureIsAvailable::class.':agents')->group(function () {
    // granted the feature, and allowance not spent
});
```

Must know:

- `incrementUsage()` takes no idempotency key. A retried job that already incremented consumes twice, so increment after the work succeeds.
- `canUse()`, `usageOf()` and the middleware read a cache and are advisory. Only `incrementUsage()` enforces the limit.
- Cancelling a lifetime local subscription ends it at once and cannot be undone.

## Documentation

- [Gating features and counting usage](https://github.com/vimatech-io/laravel-quotas/blob/main/docs/usage.md): checks, counters, route middleware and refusals, the `Quotas` facade.
- [Plans, features and limits](https://github.com/vimatech-io/laravel-quotas/blob/main/docs/plans.md): plan fields, default plan, limits for things that exist rather than are consumed.
- [Subscription resolvers](https://github.com/vimatech-io/laravel-quotas/blob/main/docs/resolvers.md): Cashier Stripe and Paddle, the local table, writing your own.
- [Local subscriptions](https://github.com/vimatech-io/laravel-quotas/blob/main/docs/local-subscriptions.md): subscribe, swap, cancel and resume without a provider, locking, MariaDB 11.8.
- [How quotas reset](https://github.com/vimatech-io/laravel-quotas/blob/main/docs/resets.md): anniversaries, intervals, calendar anchors, the `quotas:reset` sweep.
- [Events](https://github.com/vimatech-io/laravel-quotas/blob/main/docs/events.md): events and when they fire.
- [Configuration and cache](https://github.com/vimatech-io/laravel-quotas/blob/main/docs/configuration.md): main config keys and cache behaviour, including multi-database tenancy.

## Testing

```bash
composer test        # Pest
composer analyse     # PHPStan level 6
composer format      # Pint
```

## Changelog

See the [changelog](https://github.com/vimatech-io/laravel-quotas/blob/main/CHANGELOG.md). Upgrade notes for each major version are in it.

## Contributing

Contributions are welcome. Run `composer test`, `composer analyse` and `composer format` before you open a pull request. See [CONTRIBUTING](https://github.com/vimatech-io/laravel-quotas/blob/main/CONTRIBUTING.md).

## Security

Do not open a public issue for a vulnerability. Follow the [security policy](https://github.com/vimatech-io/laravel-quotas/blob/main/SECURITY.md).

## License

MIT. See the [license file](https://github.com/vimatech-io/laravel-quotas/blob/main/LICENSE.md).

## Credits

Built and maintained by [Vimatech](https://vimatech.io).
Created by [Adel Zemzemi](https://adelzemzemi.com/?utm_source=github&utm_medium=package&utm_campaign=laravel-quotas), senior software and AI engineer, Laravel specialist.
