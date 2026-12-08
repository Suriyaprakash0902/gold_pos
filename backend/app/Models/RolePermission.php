<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class RolePermission extends Model
{
    use BelongsToTenant;

    protected $table = 'role_permissions';

    protected $guarded = ['id', 'tenant_id'];

    public $timestamps = false;
}
