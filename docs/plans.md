# Plans, features and limits

How to define plans, what a limit means, give a plan to billables with no subscription, and count things that exist rather than things consumed.

## Defining a plan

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
