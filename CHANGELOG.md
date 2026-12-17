# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.0.0] - 2026-12-17

This major release closes several ways to get paid access without paying, and fixes how counters behave. Some of it changes what your application sees, so go through the upgrade steps first.

### Upgrading from 1.x

1. Check the behaviour changes below against your code. Each is explained under Fixed.
   - `resumeSubscription()` only undoes a cancellation whose `ends_at` is still in the future. It also refuses when another subscription of the billable is current. A subscription cancelled immediately, a past-due one and a lifetime one can no longer be resumed.
   - `cancelSubscription()` ends a `PastDue` subscription at once, even if an `ends_at` was set ahead. With default arguments it also ends a `Lifetime` subscription at once, and that cannot be undone. To keep a lifetime grant, do not cancel it.
   - Cancelling clears `past_due_since` unless the subscription is `PastDue`, and `trial_ends_at` unless it is `Trialing`.
   - `swapPlan()` keeps every usage counter. `Plan::isUnlimited()` and the usage rows now follow `features`. A future period anchor ends the current period. `UsageResetter::sweep()` raises `UsageResetFailedException`.
2. Update the code that catches exceptions around `UsageResetter::sweep()`: catch `UsageResetFailedException` (or `QuotasException`), and read `$failures` and `$failed`.
3. If you read the absence of a usage row as "the plan does not meter this feature", check the plan instead. Rows are now kept after a swap.
4. If you installed the package with only `illuminate/*` components, install `laravel/framework`. The package now requires it.
5. Review the rows cancelled under 1.x (below). The package does not change them for you.

Rows cancelled under 1.x keep the columns 1.x left on them. Resuming one restores `Trialing` only while its `trial_ends_at` is in the future, otherwise `Active`, and keeps no `past_due_since`. Three kinds of rows deserve a look, against your own billing records. The queries use the default table name: adjust it to `quotas.table_names.subscriptions`.

- Trials cancelled under 1.x kept access until the end of the billing period. To end the ones your records show were never paid at the trial end:

  ```sql
  UPDATE quota_subscriptions SET ends_at = trial_ends_at
  WHERE status = 'cancelled' AND trial_ends_at IS NOT NULL
    AND cancelled_at < trial_ends_at AND ends_at > trial_ends_at
    AND id IN (/* trials never paid */);
  ```

  A trial converted to paid before its end matches the same condition, so the list must come from your records. For those paid rows, clear the trial instead. Then resuming before the old trial date does not bring them back as `Trialing`:

  ```sql
  UPDATE quota_subscriptions SET trial_ends_at = NULL
  WHERE status = 'cancelled' AND id IN (/* paid before the trial ended */);
  ```

- `past_due_since` on a cancelled row no longer affects access or resuming. Keep or clear it as your billing records suggest.
- Past-due subscriptions cancelled at period end under 1.x got their access back until `ends_at`. The candidates carry a `past_due_since`. To close the ones your records show as unpaid:

  ```sql
  UPDATE quota_subscriptions SET ends_at = CURRENT_TIMESTAMP
  WHERE status = 'cancelled' AND ends_at > CURRENT_TIMESTAMP AND past_due_since IS NOT NULL
    AND id IN (/* unpaid */);
  ```

### Added

- `Plan::usageLimit(string $feature): int`: the ceiling a usage counter takes under the plan. It returns the plan's limit, `Usage::UNLIMITED` when the plan grants the feature without one, and `0` when the feature is not in `features`. The package now reads and writes every limit through it.
- `UsageResetFailedException` (extends `QuotasException`), raised by `UsageResetter::sweep()` after every counter has been swept, when some could not be reset. `$failed` counts the failures and `$reset` the counters that were reset. `$failures` holds the first `UsageResetFailedException::KEPT_FAILURES` (20) errors, keyed by usage id, so a resolver that fails every counter of a large table cannot exhaust memory. The first failure is the exception's previous, and the message names it.
- `SubscriptionNotResumableException` (extends `QuotasException`), thrown by `resumeSubscription()`, `EntitlementManager::resume()` and `Quotas::resume()` when the cancelled subscription's term has already ended.
- `AlreadySubscribedException::forResume()`, thrown by the same methods when another subscription of the billable is current.

### Changed

- `composer.json` requires `laravel/framework` instead of separate `illuminate/*` components. The package uses `Illuminate\Foundation\Events\Dispatchable` and helpers such as `config()`, `app()`, `event()`, `now()` and `config_path()`, which only the framework ships. A Laravel application already has it, so nothing changes there. A project with only `illuminate/*` components used to install the package and fail at runtime. Now it is refused at install.
- `composer.json`: the package `homepage` is now `https://vimatech.io/open-source/`, and the author entry has a `homepage` (`https://adelzemzemi.com/`). Packagist metadata only.

### Fixed

- Cancelling a trialing local subscription at period end set `ends_at` to the end of the billing period, one month or one year away. A 7-day trial cancelled on day one kept access for 31 days. It now ends when the trial ends. Resuming a cancelled subscription whose trial is still running now restores it as `Trialing`. Before, it came back `Active`, which never looks at `trial_ends_at`, so the trial never expired. Rows cancelled before this release keep the `ends_at` they were given.
- **Behaviour change.** Cancelling a `PastDue` local subscription at period end set `ends_at` to the end of the unpaid period, and a `Cancelled` row with a future `ends_at` counts as active. A subscriber whose access was cut for non-payment got it back by cancelling. A past-due subscription now ends immediately when cancelled, even if the application had set an `ends_at` ahead.
- **Behaviour change.** `resumeSubscription()` wrote `Active` whatever the subscription was when it was cancelled. It also cleared `past_due_since` and opened a fresh period once the paid one had lapsed. Cancelling then resuming handed out access nobody paid for: a past-due subscriber got an active subscription, a trial resumed after its end date never expired, and any subscription resumed after its term got a new period. Resuming now undoes a cancellation whose term is still running, and nothing else:
  - It throws `SubscriptionNotResumableException` once `ends_at` has passed. That is immediately the case for an immediate cancellation and for a past-due or lifetime subscription, which could all be resumed before.
  - It throws `AlreadySubscribedException` when another subscription of the billable is current. Before, it left two active subscriptions.
  - The subscription comes back `Trialing` while its `trial_ends_at` is in the future and `Active` otherwise. `past_due_since` is cleared and the billing period is never changed. A past-due cancellation now ends at once, so it is never resumable.
  - Cancelling keeps `past_due_since` only on a `PastDue` row (it records it from `updated_at` when it was never set) and `trial_ends_at` only on a `Trialing` row. Otherwise it clears them, so a value left behind after your application recovered a payment or converted a trial early no longer describes the cancelled row. Cancelling an already cancelled row leaves them unchanged. Rows cancelled under 1.x keep the columns they had: see "Upgrading from 1.x".
- Cancelling a `Lifetime` local subscription at period end wrote `ends_at = null`. The active scope reads a cancelled row without `ends_at` as over, so access already stopped at once, but the row claimed an open term. `ends_at` is now the moment of cancellation. Access is unchanged. The cancellation is irreversible: `resumeSubscription()` refuses a subscription whose term has ended.
- **Behaviour change.** `Plan::isUnlimited()` returned `false` for a feature absent from `limits` or with a `null` limit, which the package treats as unlimited everywhere else. It disagreed with `hasUnlimited()` and `QuotaManager::isUnlimited()`. It now returns `true` for a granted feature without a ceiling, and `false` for a feature the plan does not list in `features`, even one with a `-1` limit. `QuotaManager::isUnlimited()` now delegates to it.
- A `null` limit in a plan was written as `0` on the usage row by `subscribe()` and `swapPlan()`, so an unlimited feature looked spent (`hasReachedLimit()` true, `remaining()` 0). It is now written as `Usage::UNLIMITED`. The next increment of that feature corrects existing rows by writing the plan's ceiling to the row.
- **Behaviour change.** `swapPlan()` deleted the usage rows of features the new plan does not meter, and swapping back recreated them at zero. A quota spent in the current period was refilled by swapping down and back up (6 consumed on a limit of 3). The rows are now kept with their count. A feature the new plan does not grant keeps its `used` with a `limit` of `0`, and a feature granted without a ceiling takes `Usage::UNLIMITED`. A kept counter still rolls over with its period, so `quotas:reset` and reads dispatch `UsageReset` for it, even for a feature the current plan no longer grants. A listener that tells the customer their allowance is back should check `hasFeature()` first.
- **Behaviour change.** `subscribe()` and `swapPlan()` wrote a key present in a plan's `limits` but not in its `features` onto the usage row with that limit, although the package grants nothing for it and `incrementUsage()` refuses it. The row now holds a limit of `0`.
- `swapPlan()` racing the first increment of a feature could fail with a raw unique-key violation (seen on MySQL), because both created the missing usage row. `subscribe()`, `swapPlan()` and `incrementUsage()` now create a usage row through one Eloquent `createOrFirst()`. It catches only the unique-key violation of a row created concurrently (inside a savepoint when a transaction is open) and uses that row.
- A usage row created by `swapPlan()` had no `reset_at`, which reads as a counter from an earlier period. The first read reset it and dispatched a spurious `UsageReset`. The swap now opens the row in the current period.
- **Behaviour change.** A period anchor in the future (a `current_period_start` set ahead, or a resolver anchor slightly ahead of the application clock) made the current period start at that anchor. Every counter then read as belonging to an earlier period, so each increment reset it and the ceiling was never enforced (10 increments accepted on a limit of 3). The current period now ends at the future anchor and starts one interval before it, so counters roll over when the anchor is reached. `periodEndsAt()` returns the anchor in that case, where it used to return one interval after it.
- **Behaviour change.** `quotas:reset` stopped at the first counter it could not reset. Under a Cashier resolver, one billable without a `subscription()` method threw inside the chunk and no later counter was reset. Each counter is now reset on its own. The command lists the first 20 failures with their error, counts the rest, reports the exception to the application's exception handler and exits with a failure code. `UsageResetter::sweep()` now raises `UsageResetFailedException` after the sweep, where it used to raise the first error mid-sweep. Code catching a specific exception around it must catch `UsageResetFailedException` (or `QuotasException`) and read `$failures` and `$failed`.
- Concurrent `subscribe()` calls for one billable were not serialised. On PostgreSQL several active subscriptions could be created for one billable. On MySQL the losing requests failed with a raw unique-key violation on the usage rows instead of `AlreadySubscribedException`. `subscribe()` now locks the billable's row inside its transaction and reads the current subscription with a locking read, so the second call sees the first subscription and is refused. This holds even inside a caller's transaction that has already read on MySQL, where a plain read answers from that earlier snapshot. `swapPlan()`, `resumeSubscription()` and the creation of a missing usage counter take the same lock first, so concurrent writers for one billable queue up instead of deadlocking. Before, two first increments inside caller transactions deadlocked on MySQL, and a subscribe racing a swap deadlocked on MySQL and PostgreSQL. The lock is a `SELECT ... FOR UPDATE` on the billable's row, held until the enclosing transaction commits. It needs the billable model and the subscriptions table on the same connection. Otherwise the checks run unlocked, as before.
- `EnsureSubscriptionIsActive` and `EnsureFeatureIsAvailable` failed with a `TypeError` (a 500) when the authenticated user was not an Eloquent model, such as the `GenericUser` of a custom guard. That user now gets the `402 no_subscription` and `403 feature_not_in_plan` refusals.
- Documentation:
  - Under the Cashier resolvers, quota periods are measured from the subscription's `created_at`, not from `current_period_start`. Neither Cashier Stripe nor Cashier Paddle has that column, so a billing cycle moved at the provider does not move the anchor. The README and the `CashierResolver::anchor()` docblock said otherwise. The code is unchanged: if your application adds and maintains a `current_period_start` column on Cashier's table, it is still used.
  - `incrementUsage()` has no idempotency key, so a retried queued job consumes twice.
  - Cached counters are not keyed by database connection. With one database per tenant and one shared cache store, give each tenant its own `quotas.cache.prefix` or store, or disable the cache.
  - A read racing a write can store the count from before the write after the entry was invalidated. So `canUse()`, `usageOf()`, `remainingUsage()` and `EnsureFeatureIsAvailable` can lag by up to the TTL. `incrementUsage()` is unaffected. The README and the `cache` comment in `config/quotas.php` said the TTL only bounded changes made outside this package.
  - The README's standing-limits example defaulted a missing limit to `0`, which refused every project to a plan that grants the feature without a ceiling. It now checks `hasFeature()` and `isUnlimited()` first.

## [1.3.2] - 2026-10-05

### Changed

- The message of `LocalSubscriptionsDisabledException` changes its punctuation: the dash before "this package only reads the result" is now a colon. The exception class and when it is thrown are unchanged; only code comparing the exact message text is affected.
- The author email in `composer.json` is now `hello@adelzemzemi.com`.

### Fixed

- The `Quotas` facade no longer declares a `swap()` method. `Quotas::swap()` always resolved to Laravel's own `Facade::swap()`, which returns null, leaves the plan unchanged and replaces the facade root with the argument. To change plans, call `swapPlan()` on the billable or `app(EntitlementManager::class)->swap()`.

## [1.3.1] - 2026-09-27

### Fixed

- A counter read without a lock, by a read or by the `quotas:reset` sweep, was reset from that stale copy. If an increment had rolled the counter over in between, its usage was overwritten with zero and `UsageReset` was dispatched twice. The reset now decides again on the locked row, as the increment does.

## [1.3.0] - 2026-09-27

### Added

- `quotas.quotas.feature_anchors`: a feature set to `calendar` renews at the start of the calendar period (the 1st of the month for `monthly`) in the application timezone, even for billables whose subscription has another anniversary. Features not listed keep the subscription anniversary. An unknown value throws `InvalidArgumentException`.
- `quotas.subscriptions.default_plan` (`QUOTAS_DEFAULT_PLAN`): the slug of the plan a billable holds while it has no subscription, for a free tier. It applies under every resolver, custom ones included. `isSubscribed()` stays false for such a billable, and a billable whose subscription maps to no plan does not receive it, so a missing `gateway_prices` entry is not hidden behind the free tier. A slug matching no plan throws `PlanNotFoundException`. Unset, nothing changes.
- `QuotaManager::periodEndsAt(Model $billable, string $feature): ?CarbonImmutable`, the instant the allowance of a feature comes back for a billable. Null on the `manual` interval.

### Fixed

- **Behaviour change.** A `weekly` period measured on the calendar (a feature anchored to it, or a billable without a subscription) started on the first day of the week of the current Carbon locale, so two requests in different locales could disagree on the period and grant the allowance twice in one week. Calendar weeks now start on Monday. If your application relied on a Sunday or other locale-dependent week start, quota periods measured on the calendar now begin on Monday.
- A usage count read inside a database transaction was cached for every process. When the transaction rolled back, the cache kept reporting the uncommitted count until the TTL expired. Counts are no longer cached from inside a transaction, and invalidations wait for the commit, so another process cannot re-cache the old count in between.
- `UsageLimitReached` and `UsageReset` implement `ShouldDispatchAfterCommit`. An increment rolled back by an enclosing transaction no longer announces a limit that was never reached.
- A counter rolled over by `incrementUsage()` now dispatches `UsageReset`, as the read path already did.
- A cached count could outlive the period it was counted in by up to the cache TTL, so `canUse()` kept refusing for up to a minute after the allowance came back. Cached counts now expire at the end of their period.
- The subscription anchor memoised by the reset logic was not cleared by `forgetPlan()` or at the end of the request. A worker that had measured a period from one billing cycle kept measuring from it after the cycle moved.
- A custom resolver composing `CashierStripeResolver` or `CashierPaddleResolver` through the container received the `default` Cashier subscription type instead of `quotas.subscriptions.cashier_type`.
- `isSubscribedTo()` requires a subscription, so it does not report a billable on the default plan as subscribed to it.
- `IncrementUsageAction::execute()`, `incrementUsage()` and `EntitlementManager::increment()` declared only `UsageLimitExceededException`, so static analysis reported a `catch` of `PlanNotFoundException`, `BillableNotCashierReadyException` or `InvalidArgumentException` around them as dead code, although each can be thrown. Their `@throws` now list all four, and `currentPlan()`, `hasFeature()`, `canUse()`, `hasReachedLimit()`, `remaining()`, `remainingUsage()`, `isUnlimited()`, `hasUnlimited()` and `EnsureFeatureIsAvailable` declare the ones they can raise. The lists cover this package's exceptions: database errors and exceptions thrown by a custom resolver are not listed.
- `Plan::$monthly_price` was declared `int`, although the column is nullable and `PlanData` leaves it `null` by default. Static analysis therefore reported a `null` check on a plan without a monthly price as always true. It is now declared `int|null`, like `yearly_price`.

### Changed

- `QuotaManager` takes a `PlanManager` as a fourth constructor argument. Code resolving it from the container is unaffected.
- **Behaviour change.** `UsageLimitReached` and `UsageReset` are dispatched after the outermost transaction commits, and not at all if it rolls back. A listener that ran inside the caller's transaction now runs after the commit, and an exception it throws surfaces from `DB::transaction()` once the usage is already committed. If a listener depends on running before the commit, or on rolling back the caller's transaction by throwing, move that work into the transaction yourself.

## [1.2.0] - 2026-09-01

### Added

- `QuotaManager::flush()`, which drops every memoised entitlement answer at once.

### Fixed

- Memoised entitlements and the plan catalogue are cleared when the application terminates instead of relying on `scoped()` bindings being dropped between requests. Laravel clears scoped bindings in one place only (between queue jobs), so under a worker loop written without Octane the managers outlived the request that built them. A subscription cancelled between two requests was still reported as active, and a gateway price added after a worker had loaded the catalogue could not be resolved.

### Changed

- A test now pins the migrations to `publishesMigrations()`, which the package already used. It was the only package publishing migrations correctly, and nothing stopped that from being undone.
- `composer analyse` runs PHPStan with `--memory-limit=512M`, matching the other packages. Without it the analysis crashed against the default 128M limit rather than reporting anything.
- Added the shared project files the other packages carry: `CONTRIBUTING.md`, `SECURITY.md`, `.github/workflows/ci.yml` and `.github/dependabot.yml`. `LICENSE` is renamed `LICENSE.md` and its copyright line aligned; the MIT terms are unchanged.

## [1.1.0] - 2026-08-21

### Added

- `LocalSubscriptionSource`, a marker interface a custom resolver declares when
  the local subscriptions table is one of its sources. Local writes
  (`subscribe()`, `swapPlan()`, `cancelSubscription()`) are authorised by the
  marker rather than by the shipped local resolver's concrete class, so a
  composite resolver (Paddle plus AppSumo-lifetime redemptions, Stripe plus
  manually granted tenants) can serve two subscription sources in one
  application. Covered by an end-to-end scenario test.

## [1.0.0] - 2026-08-21

First release. Feature entitlements and usage quotas for Laravel SaaS
applications. This package does not charge anyone: it reads whichever system
owns the subscription and enforces the plan's features and quotas against it.

### Entitlements

- `SubscriptionResolverInterface` decides where entitlements come from, with
  three shipped implementations (`local`, `cashier-stripe`, `cashier-paddle`),
  plus support for naming your own. Cashier is read through duck typing and is
  never a hard dependency.
- A plan catalogue (`quota_plans`) carrying features, limits, prices and a
  `gateway_prices` map, so a monthly and a yearly provider price resolve to the
  same plan.
- `HasQuotas` trait for any Eloquent model: billables are polymorphic, several
  types can coexist. Two contracts split its surface: `QuotaAware` (read side,
  identical under every resolver) and `ManagesLocalSubscription` (write side,
  local resolver only).
- A `Quotas` facade with the same surface: `plans`, `plan`, `currentPlan`,
  `subscribe`, `swap`, `cancel`, `resume`, `canUse`, `increment`, `remaining`.

### Usage quotas

- Counters enforced atomically against the locked database row, never against
  a cached value: concurrent requests cannot pass the check together and
  overshoot a limit.
- Quota periods measured from the subscription's billing anniversary, with
  no-overflow clamping for anniversaries that land past the end of a shorter
  month. Intervals: `daily`, `weekly`, `monthly`, `yearly`, `manual`; an
  unknown value throws rather than being silently reinterpreted.
- Per-feature reset intervals (`quotas.quotas.feature_intervals`), so one
  feature can come back weekly while the rest stay monthly.
- Resets happen lazily on every read and increment, so correctness never depends
  on the scheduler, plus a daily `quotas:reset` sweep so untouched counters
  and dashboards stay fresh.
- Short-lived counter cache with immediate invalidation on write, and a
  configurable prefix for applications sharing a cache store.

### Local subscriptions

- A polymorphic subscriptions table for accounts nobody charges through a
  provider: manually granted seats, internal tenants, free tiers. The only
  resolver supporting several billable types at once.
- Billing intervals (`monthly`, `yearly`, `lifetime`) recorded per
  subscription, with `current_period_start` / `current_period_end`. Cancelling
  at period end keeps whatever term the customer paid for.
- Duplicate subscriptions are refused (`AlreadySubscribedException`), and
  deactivated plans cannot be subscribed to while remaining resolvable for
  grandfathered subscribers.
- A configurable grace window for failed payments
  (`quotas.subscriptions.past_due_grace_days`).
- Writes to the local table throw `LocalSubscriptionsDisabledException` under a
  Cashier resolver, where creating and cancelling subscriptions is Cashier's
  job: a local subscription nobody pays for is exactly the failure mode this
  package exists to prevent.

### Route protection

- `EnsureSubscriptionIsActive` and `EnsureFeatureIsAvailable:feature`
  middlewares, sharing one memoised subscription resolution per request.
- Three distinct refusals: `401` unauthenticated, `403` when the plan does not
  grant the feature, `402` when the allowance is spent, with an optional
  browser redirect to `quotas.middleware.upgrade_route`.

### Events and exceptions

- `UsageLimitReached`, `UsageReset`, `SubscriptionCreated`,
  `SubscriptionCancelled`, `PlanChanged`.
- Every exception extends `QuotasException`, so one catch handles anything
  quota-related.

[Unreleased]: https://github.com/vimatech-io/laravel-quotas/compare/v2.0.0...HEAD
[2.0.0]: https://github.com/vimatech-io/laravel-quotas/compare/v1.3.2...v2.0.0
[1.3.2]: https://github.com/vimatech-io/laravel-quotas/compare/v1.3.1...v1.3.2
[1.3.1]: https://github.com/vimatech-io/laravel-quotas/compare/v1.3.0...v1.3.1
[1.3.0]: https://github.com/vimatech-io/laravel-quotas/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/vimatech-io/laravel-quotas/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/vimatech-io/laravel-quotas/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/vimatech-io/laravel-quotas/releases/tag/v1.0.0
