<?php

declare(strict_types=1);

namespace VimaTech\LaravelQuotas\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use VimaTech\LaravelQuotas\Support\BillableLock;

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
     * The billable's counter for a feature, created in the current period if
     * it is missing. The only way this package creates a counter.
     *
     * @internal
     */
    public static function open(Model $billable, string $feature, int $limit): self
    {
        $key = static::counterKey($billable, $feature);

        return static::query()->where($key)->first()
            ?? static::query()->getConnection()->transaction(function () use ($billable, $key, $limit): self {
                // Without it, writers that lost the insert inside their own
                // transaction each hold a shared lock on the new row and
                // deadlock when they lock it for update.
                BillableLock::acquire($billable);

                try {
                    return static::query()->createOrFirst($key, static::freshCounter($limit));
                } catch (UniqueConstraintViolationException) {
                    // Committed after this transaction's snapshot: under
                    // REPEATABLE READ only a locking read sees it.
                    return static::query()->where($key)->lockForUpdate()->firstOrFail();
                }
            });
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
