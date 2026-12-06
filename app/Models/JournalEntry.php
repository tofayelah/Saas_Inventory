<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JournalEntry extends Model implements \App\Contracts\TenantAware
{
    use HasFactory, BelongsToTenant;

    protected $fillable = [
        'team_id',
        'fiscal_year_id',
        'entry_number',
        'entry_date',
        'reference_type',
        'reference_id',
        'posting_event',
        'narration',
        'is_posted',
        'reversed_entry_id',
        'reversal_reason',
        'party_type',
        'party_id',
        'created_by',
    ];

    protected $casts = [
        'entry_date' => 'date:Y-m-d',
        'is_posted' => 'boolean',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reversedEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_entry_id');
    }

    public function reversalEntries(): HasMany
    {
        return $this->hasMany(self::class, 'reversed_entry_id');
    }

    public function getTotalDebitAttribute(): float
    {
        return (float) $this->lines()->sum('debit');
    }

    public function getTotalCreditAttribute(): float
    {
        return (float) $this->lines()->sum('credit');
    }
}