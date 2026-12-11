<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChitScheme extends Model
{
    use BelongsToTenant;

    protected $table = 'chit_schemes';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'allow_early_redemption' => 'boolean', 'duration_months' => 'integer'];
    }

    public function purity(): BelongsTo
    {
        return $this->belongsTo(Purity::class, 'purity_id');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(ChitEnrollment::class, 'chit_scheme_id');
    }
}
