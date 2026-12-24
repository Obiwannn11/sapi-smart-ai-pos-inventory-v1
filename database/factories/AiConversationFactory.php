<?php

namespace Database\Factories;

use App\Models\AiConversation;
use App\Models\Tenant;
use App\Services\Ai\Proposals\RestockProposal;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\AiConversation>
 */
class AiConversationFactory extends Factory
{
    protected $model = AiConversation::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'user_id' => null,
            'purpose' => RestockProposal::KEY,
        ];
    }
}
