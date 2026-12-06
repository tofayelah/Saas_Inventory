<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Module extends Model
{
    protected $fillable = [
        'code',
        'name',
        'description',
        'category',
        'is_core',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_core' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    /**
     * Get the plan module assignments for this module.
     */
    public function planModules(): HasMany
    {
        return $this->hasMany(PlanModule::class);
    }

    /**
     * Get the subscription plans associated with this module.
     */
    public function plans(): BelongsToMany
    {
        return $this->belongsToMany(Plan::class, 'plan_modules')
            ->withPivot(['is_enabled', 'limits_json'])
            ->withTimestamps();
    }

    /**
     * Get the tenant-specific module overrides for this module.
     */
    public function tenantOverrides(): HasMany
    {
        return $this->hasMany(TenantModuleOverride::class);
    }
}
