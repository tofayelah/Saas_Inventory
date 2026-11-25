<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Tenant extends Team
{
    /**
     * Explicitly bind to teams table for 100% backward compatibility.
     *
     * @var string
     */
    protected $table = 'teams';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'name',
        'personal_team',
        'status',
        'uuid',
        'slug',
        'database_type',
        'subscription_plan',
        'subscription_expires_at',
        'legal_name',
        'email',
        'phone',
        'tax_id',
        'vat_bin',
        'address_line1',
        'address_line2',
        'city',
        'state',
        'postal_code',
        'country',
        'currency_symbol',
        'currency_code',
        'invoice_prefix',
        'po_prefix',
        'invoice_bg_path',
        'report_bg_path',
        'invoice_margin_top',
        'invoice_margin_bottom',
        'report_margin_top',
        'report_margin_bottom',
        'suspended_at',
        'suspension_reason',
        'cancelled_at',
    ];

    /**
     * Boot model events for Tenant.
     */
    protected static function booted(): void
    {
        static::creating(function ($tenant) {
            if (empty($tenant->uuid)) {
                $tenant->uuid = (string) Str::uuid();
            }
            if (empty($tenant->slug) && !empty($tenant->name)) {
                $baseSlug = Str::slug($tenant->name);
                $slug = $baseSlug ?: 'tenant';
                $counter = 1;
                while (static::where('slug', $slug)->exists()) {
                    $slug = "{$baseSlug}-{$counter}";
                    $counter++;
                }
                $tenant->slug = $slug;
            }
            if (empty($tenant->status)) {
                $tenant->status = 'active';
            }
            if (empty($tenant->database_type)) {
                $tenant->database_type = 'shared';
            }
        });
    }

    /**
     * Get route key name for implicit model binding.
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * Relationship: Tenant-scoped settings.
     */
    public function settings(): HasMany
    {
        return $this->hasMany(TenantSetting::class, 'team_id');
    }

    /**
     * Check if tenant is currently in provisioning state.
     */
    public function isProvisioning(): bool
    {
        return $this->status === 'provisioning';
    }

    /**
     * Check if tenant is active (or in trial).
     */
    public function isActive(): bool
    {
        return in_array($this->status, ['active', 'trial'], true);
    }

    /**
     * Check if tenant is suspended.
     */
    public function isSuspended(): bool
    {
        return in_array($this->status, ['suspended', 'cancelled', 'archived'], true);
    }

    /**
     * Check if tenant is cancelled.
     */
    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    /**
     * Check if tenant is archived.
     */
    public function isArchived(): bool
    {
        return $this->status === 'archived';
    }

    /**
     * Determine if tenant is allowed to execute operational business actions.
     */
    public function canOperate(): bool
    {
        return $this->isActive() && !$this->isSuspended();
    }
}
