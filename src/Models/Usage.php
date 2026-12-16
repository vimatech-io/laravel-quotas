<?php

declare(strict_types=1);

namespace VimaTech\LaravelQuotas\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $billable_type
 * @property int|string $billable_id
 * @property string $feature
 * @property int $used
 * @property int $limit
 * @property Carbon|null $reset_at
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Usage extends Model
{
    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    /**
     * Sentinel stored in the "limit" column meaning "no ceiling".
     */
    public const UNLIMITED = -1;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'used' => 'integer',
            'limit' => 'integer',
            'reset_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function getTable(): string
    {
        return config('quotas.table_names.usages', 'quota_usages');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function billable(): MorphTo
    {
        return $this->morphTo('billable');
    }

    /**
     * @internal
     *
     * @return array{billable_type: string, billable_id: mixed, feature: string}
     */
    public static function counterKey(Model $billable, string $feature): array
    {
        return [
            'billable_type' => $billable->getMorphClass(),
            'billable_id' => $billable->getKey(),
            'feature' => $feature,
        ];
    }

    /**
     * The state of a counter opened in the current period.
     *
     * @internal
     *
     * @return array{used: int, limit: int, reset_at: Carbon}
     */
    public static function freshCounter(int $limit): array
    {
        return ['used' => 0, 'limit' => $limit, 'reset_at' => now()];
    }

    /**
     * Create the counter if it is missing, tolerating a concurrent creation.
     *
     * Relies on the unique index over (billable_type, billable_id, feature):
     * the insert skips a conflicting row instead of raising, so a racing
     * creation neither fails nor poisons an enclosing transaction.
     *
     * @internal
     */
    public static function open(Model $billable, string $feature, int $limit): void
    {
        if (static::query()->forBillable($billable)->forFeature($feature)->exists()) {
            return;
        }

        $now = now();

        static::query()->insertOrIgnore([
            ...static::counterKey($billable, $feature),
            ...static::freshCounter($limit),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function isUnlimited(): bool
    {
        return $this->limit === self::UNLIMITED;
    }

    public function hasReachedLimit(): bool
    {
        if ($this->isUnlimited()) {
            return false;
        }

        return $this->used >= $this->limit;
    }

    public function remaining(): int
    {
        if ($this->isUnlimited()) {
            return PHP_INT_MAX;
        }

        return max(0, $this->limit - $this->used);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForFeature(Builder $query, string $feature): Builder
    {
        return $query->where('feature', $feature);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForBillable(Builder $query, Model $billable): Builder
    {
        return $query->where('billable_type', $billable->getMorphClass())
            ->where('billable_id', $billable->getKey());
    }
}
