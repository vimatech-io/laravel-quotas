<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use VimaTech\LaravelQuotas\Managers\QuotaManager;
use VimaTech\LaravelQuotas\Models\Plan;
use VimaTech\LaravelQuotas\Models\Usage;
use VimaTech\LaravelQuotas\Tests\Fixtures\User;

beforeEach(function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('The pcntl extension is required for the concurrency test.');
    }

    $driver = getenv('QUOTAS_TEST_DRIVER');

    if (! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
        $this->markTestSkipped('Set QUOTAS_TEST_DRIVER to mysql, mariadb or pgsql to run the concurrency test. It drops and recreates the users, quota_plans, quota_subscriptions and quota_usages tables of that database.');
    }

    config()->set('database.connections.concurrency', [
        'driver' => $driver,
        'host' => getenv('QUOTAS_TEST_HOST') ?: '127.0.0.1',
        'port' => getenv('QUOTAS_TEST_PORT') ?: null,
        'database' => getenv('QUOTAS_TEST_DATABASE') ?: 'quotas',
        'username' => getenv('QUOTAS_TEST_USERNAME') ?: 'root',
        'password' => getenv('QUOTAS_TEST_PASSWORD') ?: '',
        'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
        'prefix' => '',
    ]);
    config()->set('database.default', 'concurrency');
    config()->set('quotas.cache.enabled', false);
    DB::purge('concurrency');

    foreach (['quota_usages', 'quota_subscriptions', 'quota_plans', 'users'] as $table) {
        Schema::dropIfExists($table);
    }

    foreach (glob(__DIR__.'/../../database/migrations/*.php') ?: [] as $migration) {
        (require $migration)->up();
    }

    (require __DIR__.'/../Fixtures/create_users_table.php')->up();

    Plan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'features' => ['exports', 'seats'], 'limits' => ['exports' => 3, 'seats' => 5]]);
    Plan::query()->create(['name' => 'Max', 'slug' => 'max', 'features' => ['exports', 'seats', 'domains'], 'limits' => ['exports' => 30, 'domains' => 2]]);
});

afterEach(function (): void {
    config()->set('database.default', 'testing');
});

/**
 * Runs each operation in its own process at the same instant and returns how
 * each one ended, sorted.
 *
 * @param  array<int, Closure(User): mixed>  $operations
 * @return array<int, string>
 */
function quotasRace(User $user, array $operations, bool $insideCallerTransaction): array
{
    DB::disconnect('concurrency');
    $start = microtime(true) + 0.1;
    $children = [];

    foreach ($operations as $index => $operation) {
        $file = sys_get_temp_dir().'/quotas-race-'.getmypid().'-'.$index;
        $pid = pcntl_fork();

        if ($pid === 0) {
            DB::purge('concurrency');
            app(QuotaManager::class)->flush();
            DB::listen(fn () => usleep(random_int(0, 3000)));

            while (microtime(true) < $start) {
                usleep(100);
            }

            try {
                // The plain read opens the caller's snapshot before the package takes its locks.
                $act = fn () => $operation(User::query()->findOrFail($user->id));
                $insideCallerTransaction ? DB::transaction($act) : $act();
                $outcome = 'ok';
            } catch (Throwable $e) {
                $outcome = class_basename($e).($e instanceof PDOException || $e instanceof QueryException ? ':'.$e->getCode() : '');
            }

            file_put_contents($file, $outcome);
            exit(0);
        }

        $children[$pid] = $file;
    }

    $outcomes = [];

    foreach ($children as $pid => $file) {
        pcntl_waitpid($pid, $status);
        $outcomes[] = file_get_contents($file) ?: 'no outcome';
        unlink($file);
    }

    DB::reconnect('concurrency');
    sort($outcomes);

    return $outcomes;
}

function quotasIterations(): int
{
    return (int) (getenv('QUOTAS_TEST_ITERATIONS') ?: 20);
}

function quotasRaceUser(): User
{
    return User::query()->create(['name' => 'Racer', 'email' => uniqid('racer', true).'@example.com']);
}

dataset('caller transaction', [
    'standalone' => false,
    'inside a caller transaction that read first' => true,
]);

it('creates one subscription when a billable subscribes from several requests at once', function (bool $insideCallerTransaction): void {
    for ($i = 0; $i < quotasIterations(); $i++) {
        $user = quotasRaceUser();

        $outcomes = quotasRace($user, array_fill(0, 4, fn (User $u) => $u->subscribe('pro')), $insideCallerTransaction);

        expect($outcomes)->toBe(['AlreadySubscribedException', 'AlreadySubscribedException', 'AlreadySubscribedException', 'ok'])
            ->and(DB::table('quota_subscriptions')->where('billable_id', $user->id)->count())->toBe(1)
            ->and(DB::table('quota_usages')->where('billable_id', $user->id)->orderBy('feature')->pluck('used', 'feature')->all())
            ->toBe(['exports' => 0, 'seats' => 0]);
    }
})->with('caller transaction');

it('opens one counter and enforces its limit when a feature is first used from several requests at once', function (bool $insideCallerTransaction): void {
    for ($i = 0; $i < quotasIterations(); $i++) {
        $user = quotasRaceUser();
        $user->subscribe('pro');
        Usage::query()->forBillable($user)->delete();

        $outcomes = quotasRace($user, array_fill(0, 4, fn (User $u) => $u->incrementUsage('exports')), $insideCallerTransaction);

        expect($outcomes)->toBe(['UsageLimitExceededException', 'ok', 'ok', 'ok'])
            ->and(DB::table('quota_usages')->where('billable_id', $user->id)->where('feature', 'exports')->pluck('used')->all())->toBe([3]);
    }
})->with('caller transaction');

it('refuses a subscribe that races a plan swap of the same billable', function (bool $insideCallerTransaction): void {
    for ($i = 0; $i < quotasIterations(); $i++) {
        $user = quotasRaceUser();
        $user->subscribe('pro');

        $outcomes = quotasRace($user, [
            fn (User $u) => $u->swapPlan('max'),
            fn (User $u) => $u->subscribe('max'),
        ], $insideCallerTransaction);

        expect($outcomes)->toBe(['AlreadySubscribedException', 'ok'])
            ->and(DB::table('quota_subscriptions')->where('billable_id', $user->id)->count())->toBe(1)
            ->and(DB::table('quota_usages')->where('billable_id', $user->id)->orderBy('feature')->pluck('limit', 'feature')->all())
            ->toBe(['domains' => 2, 'exports' => 30, 'seats' => Usage::UNLIMITED]);
    }
})->with('caller transaction');
