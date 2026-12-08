<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLocation;
use Illuminate\Database\Eloquent\Model;

class InvoiceSequence extends Model
{
    use BelongsToLocation;

    protected $table = 'invoice_sequences';

    protected $guarded = ['id', 'tenant_id'];
}
