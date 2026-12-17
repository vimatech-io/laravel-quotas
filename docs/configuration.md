# Configuration and cache

The keys in `config/quotas.php` that matter most, and how the usage cache behaves.

Publish the file with `php artisan vendor:publish --tag=quotas-config`. The full list, with comments, is in `config/quotas.php`.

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

See [Subscription resolvers](resolvers.md), [Plans](plans.md) and [How quotas reset](resets.md) for what each key does.

## Cache

A write invalidates the cached counter once its transaction commits, and nothing is cached from inside a transaction. A rollback can never leave a stale count behind.

### If your gates must never lag

Lower `ttl`, or disable the cache. Otherwise, rely on `incrementUsage()` to enforce the limit.

### The remaining race

A read that loaded the counter just before a concurrent write committed can store that older count after the invalidation. Within the TTL, `canUse()`, `usageOf()`, `remainingUsage()` and `EnsureFeatureIsAvailable` are advisory. They may let a request through that `incrementUsage()` then refuses. `incrementUsage()` reads the locked row, never the cache, so rely on it.

### Inside a transaction

An application that wraps every request in a transaction, or a test suite using `RefreshDatabase`, reads every counter from the database. The cache only serves reads made outside a transaction.

### One database per tenant

A cached counter is keyed by `quotas.cache.prefix`, the billable's morph class, its key and the feature. It is not keyed by database connection. With one database per tenant and one shared cache store, two tenants whose billables have the same class and id share a counter.

Give each tenant its own key space when tenancy starts. Use a per-tenant `quotas.cache.prefix` or `quotas.cache.store`, or a cache store your tenancy package already prefixes per tenant. Otherwise set `quotas.cache.enabled` to `false`.
