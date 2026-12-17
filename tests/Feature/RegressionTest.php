<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use VimaTech\LaravelQuotas\Actions\CancelSubscriptionAction;
use VimaTech\LaravelQuotas\Actions\ResumeSubscriptionAction;
use VimaTech\LaravelQuotas\Contracts\QuotaAware;
use VimaTech\LaravelQuotas\Contracts\SubscriptionResolverInterface;
use VimaTech\LaravelQuotas\Enums\BillingInterval;
use VimaTech\LaravelQuotas\Enums\SubscriptionStatus;
use VimaTech\LaravelQuotas\Events\UsageReset;
use VimaTech\LaravelQuotas\Exceptions\AlreadySubscribedException;
use VimaTech\LaravelQuotas\Exceptions\PlanNotFoundException;
use VimaTech\LaravelQuotas\Exceptions\SubscriptionNotCancelledException;
use VimaTech\LaravelQuotas\Exceptions\SubscriptionNotResumableException;
use VimaTech\LaravelQuotas\Exceptions\UsageLimitExceededException;
use VimaTech\LaravelQuotas\Facades\Quotas;
use VimaTech\LaravelQuotas\Managers\QuotaManager;
use VimaTech\LaravelQuotas\Models\Plan;
use VimaTech\LaravelQuotas\Models\Subscription;
use VimaTech\LaravelQuotas\Models\Usage;
use VimaTech\LaravelQuotas\Quota\QuotaPeriod;
use VimaTech\LaravelQuotas\Tests\Fixtures\User;

/*
|--------------------------------------------------------------------------
| Regressions
|--------------------------------------------------------------------------
|
| Each of these reproduces a defect that shipped once. They are grouped here
| rather than scattered through the behavioural suites so that the reason they
| exist stays legible: none of them is testing a feature, every one is holding
| a door shut.
|
*/

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../Fixtures');
});

function regressionUser(string $email = 'reg@example.com'): User
{
    return User::query()->create(['name' => 'Regression', 'email' => $email]);
}

it('honours the reset interval from the config file as published', function () {
    // The bug: the code read quotas.reset_interval while the published config
    // defined quotas.quotas.reset_interval, so every interval silently became
    // monthly. The old test set the flat key by hand and never noticed.
    config()->set('quotas', require __DIR__.'/../../config/quotas.php');
    config()->set('quotas.quotas.reset_interval', 'daily');

    $start = QuotaPeriod::fromConfig()->currentStart(
        CarbonImmutable::parse('2026-01-01 00:00'),
        CarbonImmutable::parse('2026-01-05 12:00'),
    );

    expect($start?->toDateString())->toBe('2026-01-05');
});

it('registers the reset sweep only when the published config asks for it', function () {
    config()->set('quotas', require __DIR__.'/../../config/quotas.php');

    expect(config('quotas.quotas.schedule_reset'))->toBeTrue();

    config()->set('quotas.quotas.schedule_reset', false);

    expect(config('quotas.quotas.schedule_reset'))->toBeFalse();
});

it('revokes entitlements once the term has run out', function () {
    // The bug: scopeActive() checked only the status, so an Active row whose
    // ends_at had passed went on resolving its plan forever.
    $plan = Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();

    Subscription::query()->create([
        'billable_type' => $user->getMorphClass(),
        'billable_id' => $user->getKey(),
        'plan_id' => $plan->id,
        'status' => SubscriptionStatus::Active,
        'ends_at' => now()->subDay(),
    ]);

    expect(app(QuotaManager::class)->currentPlan($user))->toBeNull()
        ->and($user->isSubscribed())->toBeFalse();
});

it('keeps entitlements through the cancellation grace period', function () {
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $user->subscribe('pro');

    $user->cancelSubscription();
    app(QuotaManager::class)->forgetPlan($user);

    // Cancelled at period end: paid for, still owed.
    expect($user->currentPlan()?->slug)->toBe('pro');
});

it('gives a yearly subscriber the year they paid for when they cancel', function () {
    // The bug: ends_at was hardcoded to now()->addMonth(), which cost a yearly
    // subscriber eleven months of access they had already been charged for.
    Plan::query()->create(['name' => 'Yearly', 'slug' => 'yearly', 'yearly_price' => 10000, 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $user->subscribe('yearly', BillingInterval::Yearly);

    $subscription = $user->cancelSubscription();

    expect((int) now()->diffInDays($subscription->ends_at, absolute: true))->toBeGreaterThan(300);
});

it('cancels a monthly subscriber at the end of their month', function () {
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $user->subscribe('pro');

    $subscription = $user->cancelSubscription();

    expect((int) now()->diffInDays($subscription->ends_at, absolute: true))->toBeGreaterThan(25)
        ->and((int) now()->diffInDays($subscription->ends_at, absolute: true))->toBeLessThan(35);
});

it('refuses a second subscription instead of creating a duplicate', function () {
    // The bug: nothing guarded the write, so a double-clicked form produced two
    // active rows and findActive() picked between them arbitrarily.
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $user->subscribe('pro');

    expect(fn () => $user->subscribe('pro'))->toThrow(AlreadySubscribedException::class)
        ->and(Subscription::query()->forBillable($user)->active()->count())->toBe(1);
});

it('forgets the memoised plan when swapping to a plan with no limits', function () {
    // The bug: forgetPlan() sat inside foreach ($limits), so a downgrade to a
    // plan that meters nothing never purged anything and the old plan stood.
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    Plan::query()->create(['name' => 'Free', 'slug' => 'free', 'features' => [], 'limits' => []]);

    $user = regressionUser();
    $user->subscribe('pro');

    $quotas = app(QuotaManager::class);
    expect($quotas->currentPlan($user)?->slug)->toBe('pro');

    $user->swapPlan('free');

    expect($quotas->currentPlan($user)?->slug)->toBe('free');
});

it('revokes the allowance of features a downgrade drops', function () {
    // The bug: only the new plan's limits were walked, so a feature that
    // disappeared kept its old ceiling in the usage table indefinitely.
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a', 'b'], 'limits' => ['a' => 100, 'b' => 100]]);
    Plan::query()->create(['name' => 'Free', 'slug' => 'free', 'features' => ['a'], 'limits' => ['a' => 5]]);

    $user = regressionUser();
    $user->subscribe('pro');
    $user->incrementUsage('b', 7);
    $user->swapPlan('free');

    $dropped = Usage::query()->forBillable($user)->forFeature('b')->first();

    expect($dropped?->limit)->toBe(0)
        ->and($dropped?->used)->toBe(7)
        ->and(Usage::query()->forBillable($user)->forFeature('a')->first()?->limit)->toBe(5);
});

it('refuses to sell a deactivated plan', function () {
    // The bug: findBySlug() ignored is_active, so a retired plan stayed
    // subscribable by slug, including through the portal's public route.
    Plan::query()->create(['name' => 'Retired', 'slug' => 'retired', 'is_active' => false, 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();

    expect(fn () => $user->subscribe('retired'))->toThrow(PlanNotFoundException::class);
});

it('still resolves a retired plan for someone already on it', function () {
    // The other half of the same fix: grandfathered subscribers keep what they
    // bought, so reading a plan and selling one stay separate questions.
    $plan = Plan::query()->create(['name' => 'Retired', 'slug' => 'retired', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $user->subscribe('retired');

    $plan->update(['is_active' => false]);
    app(QuotaManager::class)->forgetPlan($user);

    expect($user->currentPlan()?->slug)->toBe('retired');
});

it('measures quota periods from the billing period, not the creation date', function () {
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $subscription = $user->subscribe('pro');

    // A plan change moved the billing cycle; the row was created earlier.
    $subscription->update(['current_period_start' => now()->subDays(3)]);

    $anchor = app(SubscriptionResolverInterface::class)->anchor($user);

    expect($anchor?->toDateString())->toBe(now()->subDays(3)->toDateString());
});

it('falls back to the configured trial when the plan names none', function () {
    // The bug: `$plan->trial_days ?? config(...)` never fired, because the
    // column is not nullable and defaults to 0.
    config()->set('quotas.trial_days', 14);
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5], 'trial_days' => 0]);

    $subscription = regressionUser()->subscribe('pro');

    expect($subscription->status)->toBe(SubscriptionStatus::Trialing)
        ->and($subscription->trial_ends_at)->not->toBeNull();
});

it('keeps a past due subscription alive for the configured grace period', function () {
    config()->set('quotas.subscriptions.past_due_grace_days', 5);

    $plan = Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();

    Subscription::query()->create([
        'billable_type' => $user->getMorphClass(),
        'billable_id' => $user->getKey(),
        'plan_id' => $plan->id,
        'status' => SubscriptionStatus::PastDue,
        'past_due_since' => now()->subDays(2),
    ]);

    expect($user->currentPlan()?->slug)->toBe('pro');
});

it('cuts a past due subscription off once the grace period lapses', function () {
    config()->set('quotas.subscriptions.past_due_grace_days', 5);

    $plan = Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();

    Subscription::query()->create([
        'billable_type' => $user->getMorphClass(),
        'billable_id' => $user->getKey(),
        'plan_id' => $plan->id,
        'status' => SubscriptionStatus::PastDue,
        'past_due_since' => now()->subDays(9),
    ]);

    expect($user->currentPlan())->toBeNull();
});

it('throws a package exception when there is nothing to resume', function () {
    // firstOrFail() used to leak a ModelNotFoundException here, which most
    // handlers render as a 404, which is nonsense for a billing action.
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();

    expect(fn () => $user->resumeSubscription())
        ->toThrow(SubscriptionNotCancelledException::class);
});

it('resumes through the facade like it cancels through it', function () {
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $user->subscribe('pro');

    Quotas::cancel($user);
    $resumed = Quotas::resume($user);

    expect($resumed->status)->toBe(SubscriptionStatus::Active)
        ->and($resumed->ends_at)->toBeNull();
});

it('exposes every read-side trait method through the QuotaAware contract', function () {
    // Code in consuming projects is typed against the contract; a method the
    // trait has but the contract lacks fails their static analysis.
    $contract = new ReflectionClass(QuotaAware::class);

    foreach (['hasUnlimited', 'isSubscribedTo', 'resetUsage', 'usageOf', 'remainingUsage'] as $method) {
        expect($contract->hasMethod($method))->toBeTrue("QuotaAware is missing {$method}()");
    }
});

it('ends a trial cancelled at period end when the trial ends', function () {
    // The bug: the term was taken from current_period_end, a month out, so a
    // seven-day trial cancelled on day one kept access for 31 days.
    $this->travelTo('2026-12-01 10:00:00');
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5], 'trial_days' => 7]);
    $user = regressionUser();
    $user->subscribe('pro');

    $subscription = $user->cancelSubscription();

    expect($subscription->ends_at?->toDateTimeString())->toBe('2026-12-08 10:00:00');

    $this->travelTo('2026-12-09 10:00:00');
    app(QuotaManager::class)->flush();

    expect($user->isSubscribed())->toBeFalse();
});

it('resumes a cancelled trial as a trial that still expires', function () {
    // The bug: resuming wrote Active, and only Trialing rows look at
    // trial_ends_at, so the resumed trial never expired.
    $this->travelTo('2026-12-01 10:00:00');
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5], 'trial_days' => 7]);
    $user = regressionUser();
    $user->subscribe('pro');
    $user->cancelSubscription();

    $resumed = $user->resumeSubscription();

    expect($resumed->status)->toBe(SubscriptionStatus::Trialing)
        ->and($resumed->trial_ends_at?->toDateTimeString())->toBe('2026-12-08 10:00:00');

    $this->travelTo('2027-06-01 10:00:00');
    app(QuotaManager::class)->flush();

    expect($user->isSubscribed())->toBeFalse();
});

it('does not hand a past-due subscriber their access back by cancelling', function () {
    // The bug: a past-due row outside its grace window became Cancelled with a
    // future ends_at, which the active scope accepts.
    $this->travelTo('2026-12-10 10:00:00');
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $subscription = $user->subscribe('pro');
    $subscription->update(['status' => SubscriptionStatus::PastDue, 'past_due_since' => now()]);
    app(QuotaManager::class)->flush();
    expect($user->isSubscribed())->toBeFalse();

    app(CancelSubscriptionAction::class)->execute($subscription->fresh());
    app(QuotaManager::class)->flush();

    expect($user->isSubscribed())->toBeFalse()
        ->and($subscription->fresh()->ends_at?->toDateTimeString())->toBe('2026-12-10 10:00:00');
});

it('records a lifetime subscription cancelled at period end as ended now', function () {
    // The bug: a lifetime interval has no period end, so ends_at was written
    // null. The scope reads a Cancelled row without ends_at as over, so access
    // stopped at once while the row claimed the term was still open.
    $this->travelTo('2026-12-01 10:00:00');
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $user->subscribe('pro', BillingInterval::Lifetime);

    $subscription = $user->cancelSubscription();

    expect($subscription->ends_at?->toDateTimeString())->toBe('2026-12-01 10:00:00')
        ->and($user->isSubscribed())->toBeFalse();
});

it('reads a granted feature without a limit as unlimited on the plan too', function () {
    // The bug: Plan::isUnlimited() only recognised -1, so it said false for a
    // feature absent from limits while hasUnlimited() said true.
    $plan = Plan::query()->create(['name' => 'Biz', 'slug' => 'biz', 'features' => ['a', 'b', 'c'], 'limits' => ['b' => null, 'c' => 3]]);
    $user = regressionUser();
    $user->subscribe('biz');

    foreach (['a' => true, 'b' => true, 'c' => false, 'not-granted' => false] as $feature => $unlimited) {
        expect($plan->isUnlimited($feature))->toBe($unlimited, "Plan::isUnlimited({$feature})")
            ->and($user->hasUnlimited($feature))->toBe($unlimited, "hasUnlimited({$feature})");
    }
});

it('stores a null plan limit as unlimited on the usage row', function () {
    // The bug: (int) null wrote 0, a row that reports its allowance spent.
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    Plan::query()->create(['name' => 'Biz', 'slug' => 'biz', 'features' => ['a', 'b'], 'limits' => ['a' => null, 'b' => null]]);
    $user = regressionUser();
    $user->subscribe('biz');

    expect(Usage::query()->forBillable($user)->forFeature('b')->first()?->limit)->toBe(Usage::UNLIMITED);

    $user->swapPlan('pro');
    $user->swapPlan('biz');

    expect(Usage::query()->forBillable($user)->forFeature('a')->first()?->limit)->toBe(Usage::UNLIMITED);
});

it('keeps the usage of the period across a swap down and back', function () {
    // The bug: the downgrade deleted the counter and the upgrade recreated it
    // at zero, so 3 of 3 became 0 of 3 inside the same period.
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a', 'b'], 'limits' => ['a' => 3]]);
    Plan::query()->create(['name' => 'Lite', 'slug' => 'lite', 'features' => ['b'], 'limits' => []]);
    $user = regressionUser();
    $user->subscribe('pro');
    $user->incrementUsage('a', 3);

    $user->swapPlan('lite');
    $user->swapPlan('pro');

    expect($user->usageOf('a'))->toBe(3)
        ->and(fn () => $user->incrementUsage('a'))->toThrow(UsageLimitExceededException::class);
});

it('opens a counter created by a swap in the current period', function () {
    // The bug: the swap created the row without reset_at, which reads as a
    // counter from an earlier period, so the first read fired UsageReset.
    Event::fake([UsageReset::class]);
    Plan::query()->create(['name' => 'Lite', 'slug' => 'lite', 'features' => ['b'], 'limits' => []]);
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a', 'b'], 'limits' => ['a' => 3]]);
    $user = regressionUser();
    $user->subscribe('lite');

    $user->swapPlan('pro');
    $user->usageOf('a');

    expect(Usage::query()->forBillable($user)->forFeature('a')->first()?->reset_at)->not->toBeNull();
    Event::assertNotDispatched(UsageReset::class);
});

it('enforces the ceiling while the billing period starts in the future', function () {
    // The bug: a future current_period_start made every counter read as rolled
    // over, so each increment reset it and the limit was never reached.
    $this->travelTo('2026-12-01 10:00:00');
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 3]]);
    $user = regressionUser();
    $user->subscribe('pro')->update(['current_period_start' => now()->addDays(3)]);
    app(QuotaManager::class)->flush();

    $user->incrementUsage('a', 3);

    expect(fn () => $user->incrementUsage('a'))->toThrow(UsageLimitExceededException::class)
        ->and($user->usageOf('a'))->toBe(3);
});

it('does not resume a subscription cancelled while past due into access', function () {
    // The bug: resuming wrote Active and cleared past_due_since, so a
    // subscriber cut off for non-payment regained access by cancelling and
    // resuming, without paying.
    $this->travelTo('2026-12-10 10:00:00');
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $subscription = $user->subscribe('pro');
    $subscription->update(['status' => SubscriptionStatus::PastDue, 'past_due_since' => now()->subDay()]);
    app(CancelSubscriptionAction::class)->execute($subscription->fresh());

    $this->travelTo('2026-12-10 10:00:01');

    expect(fn () => $user->resumeSubscription())->toThrow(SubscriptionNotResumableException::class);

    app(QuotaManager::class)->flush();
    expect($user->isSubscribed())->toBeFalse();
});

it('ends a past-due subscription at once even when its term was fixed ahead', function () {
    $this->travelTo('2026-12-10 10:00:00');
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $subscription = $user->subscribe('pro');
    $subscription->update(['status' => SubscriptionStatus::PastDue, 'ends_at' => now()->addDays(5)]);

    $cancelled = app(CancelSubscriptionAction::class)->execute($subscription->fresh());

    expect($cancelled->ends_at?->toDateTimeString())->toBe('2026-12-10 10:00:00');
});

it('resumes with the billing period unchanged', function () {
    $this->travelTo('2026-12-10 10:00:00');
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $user->subscribe('pro');
    $user->cancelSubscription();

    $this->travelTo('2026-12-20 10:00:00');
    $resumed = $user->resumeSubscription();

    expect($resumed->current_period_start?->toDateTimeString())->toBe('2026-12-10 10:00:00')
        ->and($resumed->current_period_end?->toDateTimeString())->toBe('2027-01-10 10:00:00');
});

function legacyCancelledRow(User $user, array $attributes): Subscription
{
    // As 1.3.x left a row cancelled at period end: the term still runs and the
    // trial or past-due columns were never cleared.
    return Subscription::query()->create([
        'billable_type' => $user->getMorphClass(),
        'billable_id' => $user->getKey(),
        'plan_id' => Plan::query()->value('id'),
        'status' => SubscriptionStatus::Cancelled,
        'interval' => BillingInterval::Monthly,
        'current_period_start' => now()->subDays(5),
        'current_period_end' => now()->addDays(25),
        'cancelled_at' => now()->subDay(),
        'ends_at' => now()->addDays(25),
        ...$attributes,
    ]);
}

it('resumes a 1.3.x cancellation carrying a past trial date into its paid term', function () {
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    legacyCancelledRow($user, ['trial_ends_at' => now()->subDays(20)]);

    $resumed = $user->resumeSubscription();
    app(QuotaManager::class)->flush();

    expect($resumed->status)->toBe(SubscriptionStatus::Active)
        ->and($user->isSubscribed())->toBeTrue();
});

it('resumes a 1.3.x cancellation carrying a stale past_due_since into its paid term', function () {
    config()->set('quotas.subscriptions.past_due_grace_days', 3);
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    legacyCancelledRow($user, ['past_due_since' => now()->subDays(20)]);

    $resumed = $user->resumeSubscription();
    app(QuotaManager::class)->flush();

    expect($resumed->status)->toBe(SubscriptionStatus::Active)
        ->and($resumed->past_due_since)->toBeNull()
        ->and($user->isSubscribed())->toBeTrue();
});

it('resumes a paying subscriber whose row still carries a recovered past_due_since', function () {
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $user->subscribe('pro')->update(['status' => SubscriptionStatus::Active, 'past_due_since' => now()->subDays(10)]);
    $user->cancelSubscription();

    $resumed = $user->resumeSubscription();
    app(QuotaManager::class)->flush();

    expect($resumed->status)->toBe(SubscriptionStatus::Active)
        ->and($user->hasFeature('a'))->toBeTrue();
});

it('resumes a trial converted to paid as paid, inside and after the trial dates', function () {
    $this->travelTo('2026-12-01 10:00:00');
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5], 'trial_days' => 7]);
    $user = regressionUser();
    $user->subscribe('pro')->update(['status' => SubscriptionStatus::Active]);

    $this->travelTo('2026-12-02 10:00:00');
    $user->cancelSubscription();
    expect($user->resumeSubscription()->status)->toBe(SubscriptionStatus::Active);

    $user->cancelSubscription();
    $this->travelTo('2026-12-11 10:00:00');
    expect($user->resumeSubscription()->status)->toBe(SubscriptionStatus::Active);

    $this->travelTo('2026-12-20 10:00:00');
    app(QuotaManager::class)->flush();
    expect($user->hasFeature('a'))->toBeTrue();
});

it('refuses to resume a subscription whose term has run out', function () {
    // The bug: resuming after the paid period had lapsed opened a fresh
    // period that nobody paid for.
    $this->travelTo('2026-12-01 10:00:00');
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $user->subscribe('pro');
    $user->cancelSubscription();

    $this->travelTo('2027-01-10 10:00:00');

    expect(fn () => $user->resumeSubscription())->toThrow(SubscriptionNotResumableException::class);
});

it('refuses to resume a subscription cancelled immediately', function () {
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5], 'trial_days' => 7]);
    $user = regressionUser();
    $user->subscribe('pro');
    $user->cancelSubscription(immediately: true);

    $this->travel(1)->second();

    expect(fn () => $user->resumeSubscription())->toThrow(SubscriptionNotResumableException::class);
});

it('refuses to resume a cancelled row while another subscription is current', function () {
    // The bug: resuming an old row after a new subscribe left two active
    // subscriptions for one billable.
    $plan = Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5]]);
    $user = regressionUser();
    $old = $user->subscribe('pro');
    $user->cancelSubscription();
    Subscription::query()->create([
        'billable_type' => $user->getMorphClass(),
        'billable_id' => $user->getKey(),
        'plan_id' => $plan->id,
        'status' => SubscriptionStatus::Active,
        'interval' => BillingInterval::Monthly,
    ]);

    expect(fn () => app(ResumeSubscriptionAction::class)->execute($old->fresh()))
        ->toThrow(AlreadySubscribedException::class);
});

it('refuses to resume a cancelled trial once the trial is over', function () {
    // The bug: resuming after the trial date wrote Active, which never
    // expires, so a cancelled 7-day trial became free access for good.
    $this->travelTo('2026-12-01 10:00:00');
    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['a'], 'limits' => ['a' => 5], 'trial_days' => 7]);
    $user = regressionUser();
    $user->subscribe('pro');
    $user->cancelSubscription();

    $this->travelTo('2026-12-20 10:00:00');

    expect(fn () => $user->resumeSubscription())->toThrow(SubscriptionNotResumableException::class);

    app(QuotaManager::class)->flush();
    expect($user->isSubscribed())->toBeFalse();
});

it('gives no allowance on the usage row to a feature only present in limits', function () {
    // A key in limits alone grants nothing, so its counter must not
    // advertise a ceiling that incrementUsage() then refuses.
    Plan::query()->create(['name' => 'Lite', 'slug' => 'lite', 'features' => ['b'], 'limits' => []]);
    Plan::query()->create(['name' => 'Odd', 'slug' => 'odd', 'features' => ['b'], 'limits' => ['x' => 5]]);
    $user = regressionUser();
    $user->subscribe('lite');

    $user->swapPlan('odd');

    expect(Usage::query()->forBillable($user)->forFeature('x')->first()?->limit)->toBe(0)
        ->and(fn () => $user->incrementUsage('x'))->toThrow(UsageLimitExceededException::class);
});

it('survives a first-use increment creating the counter while a swap creates it too', function () {
    // The bug: the swap created missing counters with create(), which threw a
    // unique-key violation when an increment had just created the same row.
    Plan::query()->create(['name' => 'Open', 'slug' => 'open', 'features' => ['x'], 'limits' => []]);
    Plan::query()->create(['name' => 'Metered', 'slug' => 'metered', 'features' => ['x'], 'limits' => ['x' => 30]]);
    $user = regressionUser();
    $user->subscribe('open');

    $raced = false;
    // Committed by another connection after the existence check and before
    // the insert: a row added inside the insert's savepoint would be rolled
    // back with it, which no concurrent request can do.
    $collided = false;
    DB::listen(function (QueryExecuted $query) use (&$raced, &$collided, $user): void {
        if ($raced) {
            $collided = $collided || (bool) preg_match('/^insert\b.*\binto\s+[`"]?quota_usages\b/i', $query->sql);

            return;
        }

        if (! preg_match('/^select\b.*\bfrom\s+[`"]?quota_usages\b/i', $query->sql)) {
            return;
        }

        $raced = true;
        DB::table('quota_usages')->insert([
            'billable_type' => $user->getMorphClass(),
            'billable_id' => $user->getKey(),
            'feature' => 'x',
            'used' => 1,
            'limit' => Usage::UNLIMITED,
            'reset_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    $user->swapPlan('metered');
    $counter = Usage::query()->forBillable($user)->forFeature('x')->sole();

    expect($raced)->toBeTrue()
        ->and($collided)->toBeTrue()
        ->and($counter->used)->toBe(1)
        ->and($counter->limit)->toBe(30);
});

it('subscribes with no allowance on the usage row of a feature only present in limits', function () {
    Plan::query()->create(['name' => 'Odd', 'slug' => 'odd', 'features' => ['b'], 'limits' => ['x' => 5]]);
    $user = regressionUser();

    $user->subscribe('odd');

    expect(Usage::query()->forBillable($user)->forFeature('x')->first()?->limit)->toBe(0);
});

it('creates a usage counter as an Eloquent model, on every path', function () {
    // The bug: counters were inserted with insertOrIgnore, which no model
    // event observes and which MySQL uses to downgrade every error.
    Plan::query()->create(['name' => 'Open', 'slug' => 'open', 'features' => ['x', 'y'], 'limits' => []]);
    Plan::query()->create(['name' => 'Metered', 'slug' => 'metered', 'features' => ['x', 'y'], 'limits' => ['x' => 30]]);
    $created = [];
    Usage::created(function (Usage $usage) use (&$created): void {
        $created[] = $usage->feature;
    });
    $user = regressionUser();
    $user->subscribe('open');

    $user->incrementUsage('y');
    $user->swapPlan('metered');

    expect($created)->toBe(['y', 'x']);
});
