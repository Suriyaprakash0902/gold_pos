<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sale extends Model
{
    use BelongsToLocation;

    protected $table = 'sales';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'intra_state' => 'boolean',
            'customer_snapshot' => 'array',
            'calc_snapshot' => 'array',
            'rate_snapshot' => 'array',
            'finalized_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'valid_until' => 'date',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class, 'sale_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SaleReturn::class, 'sale_id');
    }

    public function exchanges(): HasMany
    {
        return $this->hasMany(ExchangeTransaction::class, 'sale_id');
    }
}
