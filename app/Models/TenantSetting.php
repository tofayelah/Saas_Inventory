<?php

namespace App\Models;

use App\Contracts\TenantAware;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TenantSetting extends Model implements TenantAware
{
    use HasFactory, BelongsToTenant;

    protected $table = 'tenant_settings';

    protected $fillable = [
        'team_id',
        'module_code',
        'key',
        'value',
    ];

    protected $casts = [
        'value' => 'array',
    ];

    /**
     * Retrieve a setting value for the current tenant.
     */
    public static function get(string $key, mixed $default = null, string $module = 'core'): mixed
    {
        $setting = static::where('module_code', $module)
            ->where('key', $key)
            ->first();

        return $setting ? $setting->value : $default;
    }

    /**
     * Store or update a setting value for the current tenant.
     */
    public static function set(string $key, mixed $value, string $module = 'core'): static
    {
        return static::updateOrCreate(
            [
                'module_code' => $module,
                'key' => $key,
            ],
            [
                'value' => $value,
            ]
        );
    }
}
