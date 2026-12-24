<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiMessage extends Model
{
    use BelongsToTenant, HasFactory;

    public const ROLE_USER = 'user';

    public const ROLE_ASSISTANT = 'assistant';

    protected $fillable = ['tenant_id', 'ai_conversation_id', 'role', 'body', 'error', 'model', 'tokens_used'];

    public function hasFailed(): bool
    {
        return $this->error !== null;
    }

    // --- Relationships ---
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(AiMessageAttachment::class);
    }

    public function proposals(): HasMany
    {
        return $this->hasMany(AiProposal::class);
    }
}
