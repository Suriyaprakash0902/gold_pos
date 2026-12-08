<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ExportJob extends Model
{
    use BelongsToTenant;

    protected $table = 'export_jobs';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'location_ids' => 'array',
            'completed_at' => 'datetime',
        ];
    }
}
