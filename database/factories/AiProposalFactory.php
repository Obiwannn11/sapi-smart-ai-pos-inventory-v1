<?php

namespace Database\Factories;

use App\Models\AiMessage;
use App\Models\AiProposal;
use App\Services\Ai\Proposals\RestockProposal;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\AiProposal>
 */
class AiProposalFactory extends Factory
{
    protected $model = AiProposal::class;

    public function definition(): array
    {
        return [
            'ai_message_id' => AiMessage::factory()->assistant(),
            'tenant_id' => fn (array $attributes) => AiMessage::withoutGlobalScopes()->find($attributes['ai_message_id'])->tenant_id,
            'type' => RestockProposal::KEY,
            'payload' => [
                'item_name' => fake()->words(2, true),
                'qty' => fake()->numberBetween(1, 50),
                'unit_cost' => fake()->numberBetween(1, 50) * 1000,
                'expiry_date' => null,
            ],
            'note' => null,
        ];
    }
}
