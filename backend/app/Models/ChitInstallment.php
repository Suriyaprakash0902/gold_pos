<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChitInstallment extends Model
{
    use BelongsToLocation;

    protected $table = 'chit_installments';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'installment_no' => 'integer'];
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(ChitEnrollment::class, 'chit_enrollment_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
