<?php

namespace Database\Factories;

use App\Models\AiMessage;
use App\Models\AiMessageAttachment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\AiMessageAttachment>
 */
class AiMessageAttachmentFactory extends Factory
{
    protected $model = AiMessageAttachment::class;

    public function definition(): array
    {
        return [
            'ai_message_id' => AiMessage::factory(),
            'tenant_id' => fn (array $attributes) => AiMessage::withoutGlobalScopes()->find($attributes['ai_message_id'])->tenant_id,
            'path' => 'ai-attachments/1/'.fake()->uuid().'.webp',
            'mime_type' => 'image/webp',
        ];
    }
}
