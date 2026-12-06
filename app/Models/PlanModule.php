<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanModule extends Model
{
    protected $fillable = [
        'plan_id',
        'module_id',
        'is_enabled',
        'limits_json',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'limits_json' => 'array',
    ];

    /**
     * Get the subscription plan owning this module assignment.
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * Get the module definition referenced by this assignment.
     */
    public function module(): BelongsTo
    {
        return $this->belongsTo(Module::class);
    }
}
