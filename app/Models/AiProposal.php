<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Satu perubahan yang diusulkan AI, menunggu atau sudah diputuskan manusia.
 *
 * Statusnya hanya berpindah lewat `App\Services\Ai\AiProposalService`.
 */
class AiProposal extends Model
{
    use BelongsToTenant, HasFactory;

    public const STATUS_PENDING = 'pending';

    /** Diterima persis seperti yang diusulkan. */
    public const STATUS_APPLIED = 'applied';

    /** Diterima sesudah manusia membetulkan isinya. */
    public const STATUS_EDITED = 'edited';

    public const STATUS_REJECTED = 'rejected';

    protected $attributes = ['status' => self::STATUS_PENDING];

    protected $fillable = [
        'tenant_id', 'ai_message_id', 'type', 'status', 'payload', 'applied_payload', 'note',
        'decided_by', 'decided_at', 'subject_type', 'subject_id',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'applied_payload' => 'array',
            'decided_at' => 'datetime',
        ];
    }

    // --- Relationships ---
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(AiMessage::class, 'ai_message_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * Baris yang tertulis saat usulan ini diterima.
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
