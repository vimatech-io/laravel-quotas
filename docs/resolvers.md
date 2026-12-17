# Subscription resolvers

Where subscriptions come from: Cashier Stripe, Cashier Paddle, the local table, or your own class.

| Resolver | Subscriptions live in | Use when |
|---|---|---|
| `cashier-stripe` | `laravel/cashier` | Stripe charges your customers |
| `cashier-paddle` | `laravel/cashier-paddle` | Paddle charges your customers |
| `local` | this package's own table | seats granted by hand, self-hosted licences, internal tenants, free tiers |

```php
// config/quotas.php
'subscriptions' => [
    'resolver' => 'cashier-stripe',   // or 'cashier-paddle', or 'local'
],
```

## How the Cashier resolvers work

This package never talks to Stripe or Paddle and needs none of their API keys. Each layer answers its own question:

1. The provider knows whether the card went through, and says so by webhook.
2. Cashier receives those webhooks and keeps its local `subscriptions` table in sync. Its `valid()` method decides whether a subscription currently grants access.
3. This package reads that local table on each request (no network call, ever) and translates the subscribed price ids into one of your plans.

- The provider keys live in Cashier's configuration, not here.
- Entitlements are only as fresh as Cashier's webhooks. If they are not configured, Cashier's table stops moving and this package enforces stale data. Follow Cashier's installation guide, including `cashier:webhook`.

You sell the plan through Cashier. This package never touches the checkout:

```php
return $user->newSubscription('default', 'price_pro_monthly')
    ->trialDays(14)
    ->checkout([
        'success_url' => route('billing.success'),
        'cancel_url' => route('billing.cancel'),
    ]);
```

Under a Cashier resolver, creating and cancelling subscriptions is Cashier's job, so the local subscription calls throw. See [Local subscriptions](local-subscriptions.md).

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

## Reading the local table too

Say your resolver also reads this package's own subscriptions table. For example, a Paddle resolver with a lifetime-deal fallback, or a Stripe resolver with manually granted internal tenants. Then declare the `LocalSubscriptionSource` marker as well.

It lets `subscribe()`, `swapPlan()` and `cancelSubscription()` write the local table while your resolver is active. Without it they throw, so a resolver that only reads a payment provider cannot hand out local subscriptions nobody pays for.

```php
final class PaddleWithLocalFallbackResolver implements LocalSubscriptionSource, SubscriptionResolverInterface
{
    // try Paddle first, fall back to the local table
}
```
