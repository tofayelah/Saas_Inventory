<?php

namespace App\Models;

use App\Contracts\TenantAware;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinancialIdempotencyKey extends Model implements TenantAware
{
    use BelongsToTenant;

    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'team_id',
        'actor_id',
        'operation_type',
        'idempotency_key',
        'request_hash',
        'status',
        'response_status',
        'response_type',
        'response_payload',
        'reference_type',
        'reference_id',
        'journal_entry_id',
        'error_message',
        'locked_until',
        'completed_at',
    ];

    protected $casts = [
        'response_status' => 'integer',
        'response_payload' => 'array',
        'reference_id' => 'integer',
        'journal_entry_id' => 'integer',
        'locked_until' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
