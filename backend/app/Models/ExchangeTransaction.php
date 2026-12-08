<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExchangeTransaction extends Model
{
    use BelongsToLocation;

    protected $table = 'exchange_transactions';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(ExchangeItem::class, 'exchange_transaction_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
