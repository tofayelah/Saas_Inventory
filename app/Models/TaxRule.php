<?php

namespace App\Models;

use App\Contracts\TenantAware;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxRule extends Model implements TenantAware
{
    use HasFactory, BelongsToTenant;

    protected $table = 'tax_rules';
    protected $guarded = ['id'];

    protected $casts = [
        'rate_percentage' => 'decimal:3',
        'is_inclusive' => 'boolean',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
    ];
}
