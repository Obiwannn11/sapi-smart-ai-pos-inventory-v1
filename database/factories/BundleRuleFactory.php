<?php

namespace Database\Factories;

use App\Models\BundleRule;
use App\Models\BundleRuleVersion;
use App\Models\ProductVariant;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\BundleRule>
 */
class BundleRuleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'trigger_variant_id' => ProductVariant::factory(),
            'partner_variant_id' => ProductVariant::factory(),
            'bundle_price' => 25000,
            'note' => 'Paket makan siang',
            'starts_on' => null,
            'ends_on' => null,
            'is_active' => true,
            'floor_at_approval' => null,
            'partner_price_at_approval' => 0,
        ];
    }

    /** Aturan tanpa versi tidak pernah ada di luar test, jadi di sini pun tidak. */
    public function configure(): static
    {
        return $this->afterCreating(fn (BundleRule $rule) => BundleRuleVersion::create([
            ...$rule->only(BundleRule::VERSIONED),
            'bundle_rule_id' => $rule->id,
            'effective_from' => $rule->created_at,
        ]));
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
