<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class IdempotencyKey extends Model
{
    use BelongsToTenant;

    protected $table = 'idempotency_keys';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'response_body' => 'array',
        ];
    }
}
