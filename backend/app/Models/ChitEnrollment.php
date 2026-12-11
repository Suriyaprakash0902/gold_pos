<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChitEnrollment extends Model
{
    use BelongsToLocation;

    protected $table = 'chit_enrollments';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d', 'maturity_date' => 'date:Y-m-d', 'redeemed_at' => 'datetime', 'closed_at' => 'datetime',
            'allow_early_redemption' => 'boolean', 'installments_paid' => 'integer', 'duration_months' => 'integer',
        ];
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(ChitScheme::class, 'chit_scheme_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function purity(): BelongsTo
    {
        return $this->belongsTo(Purity::class, 'purity_id');
    }

    public function installments(): HasMany
    {
        return $this->hasMany(ChitInstallment::class, 'chit_enrollment_id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'redeemed_sale_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
