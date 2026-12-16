<?php

declare(strict_types=1);

namespace VimaTech\LaravelQuotas\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Stands in for a Cashier subscription model, and accepts only the columns
 * Cashier Stripe and Cashier Paddle actually create on their subscriptions
 * table, plus the items relation. A test setting any other attribute would
 * prove behaviour no real Cashier install can produce.
 */
class FakeCashierSubscription extends Model
{
    protected $guarded = [];

    public bool $isValid = true;

    public bool $isOnTrial = false;

    public function setAttribute($key, $value)
    {
        if (! in_array($key, $this->columns(), true)) {
            throw new LogicException("Cashier's subscriptions table has no [{$key}] column.");
        }

        return parent::setAttribute($key, $value);
    }

    /**
     * @return array<int, string>
     */
    protected function columns(): array
    {
        return [
            'id', 'type', 'quantity', 'trial_ends_at', 'ends_at', 'created_at', 'updated_at', 'items',
            'user_id', 'stripe_id', 'stripe_status', 'stripe_price',
            'billable_type', 'billable_id', 'paddle_id', 'status', 'paused_at',
        ];
    }

    public function valid(): bool
    {
        return $this->isValid;
    }

    public function onTrial(): bool
    {
        return $this->isOnTrial;
    }
}
