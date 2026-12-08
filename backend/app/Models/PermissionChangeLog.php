<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PermissionChangeLog extends Model
{
    use BelongsToTenant;

    protected $table = 'permission_change_logs';

    protected $guarded = ['id', 'tenant_id'];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'added' => 'array',
            'removed' => 'array',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
