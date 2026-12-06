<?php

namespace App\Models;

use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Events\TeamCreated;
use Laravel\Jetstream\Events\TeamDeleted;
use Laravel\Jetstream\Events\TeamUpdated;
use Laravel\Jetstream\Team as JetstreamTeam;

class Team extends JetstreamTeam
{
    /** @use HasFactory<TeamFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'personal_team',
        'status',
        'subscription_plan',
        'subscription_expires_at',
        'legal_name',
        'email',
        'phone',
        'tax_id',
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
    ];

    /**
     * Get single-line or multi-line formatted company address.
     */
    public function formattedAddress(): string
    {
        return collect([
            $this->address_line1,
            $this->address_line2,
            $this->city,
            $this->state,
            $this->postal_code,
            $this->country,
        ])->filter()->join(', ');
    }

    /**
     * Get display business name (legal name or team name fallback).
     */
    public function displayName(): string
    {
        return $this->legal_name ?: $this->name;
    }

    /**
     * Determine if tenant account is currently suspended, cancelled, or archived.
     */
    public function isSuspended(): bool
    {
        return in_array($this->status, ['suspended', 'cancelled', 'archived'], true);
    }

    /**
     * Determine if tenant account is active.
     */
    public function isActive(): bool
    {
        return in_array($this->status, ['active', 'trial'], true);
    }

    /**
     * Determine if tenant account is cancelled.
     */
    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    /**
     * Determine if tenant account is archived.
     */
    public function isArchived(): bool
    {
        return $this->status === 'archived';
    }

    /**
     * Determine if tenant is allowed to execute business operations.
     */
    public function canOperate(): bool
    {
        return $this->isActive() && !$this->isSuspended();
    }

    /**
     * Get absolute filesystem path to invoice background image (Private Storage - SEC-G3-REV-04).
     */
    public function getInvoiceBgAbsolutePath(): ?string
    {
        if ($this->invoice_bg_path) {
            if (Storage::disk('private')->exists($this->invoice_bg_path)) {
                return Storage::disk('private')->path($this->invoice_bg_path);
            }
            if (Storage::disk('public')->exists($this->invoice_bg_path)) {
                return Storage::disk('public')->path($this->invoice_bg_path);
            }
            $privatePath = storage_path('app/private/' . $this->invoice_bg_path);
            if (file_exists($privatePath)) {
                return $privatePath;
            }
            $publicPath = storage_path('app/public/' . $this->invoice_bg_path);
            if (file_exists($publicPath)) {
                return $publicPath;
            }
        }
        return null;
    }

    /**
     * Get absolute filesystem path to report background image (Private Storage - SEC-G3-REV-04).
     */
    public function getReportBgAbsolutePath(): ?string
    {
        if ($this->report_bg_path) {
            if (Storage::disk('private')->exists($this->report_bg_path)) {
                return Storage::disk('private')->path($this->report_bg_path);
            }
            if (Storage::disk('public')->exists($this->report_bg_path)) {
                return Storage::disk('public')->path($this->report_bg_path);
            }
            $privatePath = storage_path('app/private/' . $this->report_bg_path);
            if (file_exists($privatePath)) {
                return $privatePath;
            }
            $publicPath = storage_path('app/public/' . $this->report_bg_path);
            if (file_exists($publicPath)) {
                return $publicPath;
            }
        }
        return null;
    }

    /**
     * Get web URL for invoice background preview (SEC-G3-POST-02).
     */
    public function getInvoiceBgUrl(): ?string
    {
        return $this->invoice_bg_path ? route('settings.company.letterhead', ['type' => 'invoice']) : null;
    }

    /**
     * Get web URL for report background preview (SEC-G3-POST-02).
     */
    public function getReportBgUrl(): ?string
    {
        return $this->report_bg_path ? route('settings.company.letterhead', ['type' => 'report']) : null;
    }

    /**
     * The event map for the model.
     *
     * @var array<string, class-string>
     */
    protected $dispatchesEvents = [
        'created' => TeamCreated::class,
        'updated' => TeamUpdated::class,
        'deleted' => TeamDeleted::class,
    ];

    public function subscription()
    {
        return $this->hasOne(TenantSubscription::class);
    }

    public function subscriptionPayments()
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    /**
     * Get all of the team's users including assigned branch / warehouse.
     */
    public function users()
    {
        return $this->belongsToMany(User::class, Membership::class)
            ->withPivot(['role', 'warehouse_id'])
            ->withTimestamps()
            ->as('membership');
    }

    public function moduleOverrides(): HasMany
    {
        return $this->hasMany(TenantModuleOverride::class);
    }

    public function overrideModules(): BelongsToMany
    {
        return $this->belongsToMany(Module::class, 'tenant_module_overrides')
            ->withPivot(['is_enabled', 'source', 'reason', 'expires_at', 'assigned_by'])
            ->withTimestamps();
    }

    public function planModules(): HasManyThrough
    {
        return $this->hasManyThrough(
            PlanModule::class,
            TenantSubscription::class,
            'team_id',
            'plan_id',
            'id',
            'plan_id'
        );
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'personal_team' => 'boolean',
            'subscription_expires_at' => 'datetime',
        ];
    }
}
