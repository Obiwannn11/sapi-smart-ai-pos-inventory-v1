<?php

namespace Database\Factories;

use App\Models\AiConversation;
use App\Models\AiMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\AiMessage>
 */
class AiMessageFactory extends Factory
{
    protected $model = AiMessage::class;

    public function definition(): array
    {
        return [
            'ai_conversation_id' => AiConversation::factory(),
            'tenant_id' => fn (array $attributes) => AiConversation::withoutGlobalScopes()->find($attributes['ai_conversation_id'])->tenant_id,
            'role' => AiMessage::ROLE_USER,
            'body' => null,
        ];
    }

    public function assistant(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => AiMessage::ROLE_ASSISTANT,
            'body' => '{"proposals":[]}',
        ]);
    }
}
