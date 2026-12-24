<?php

namespace App\Services\Bundle;

use App\Models\BundleRule;
use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DiscountService;
use Illuminate\Support\Facades\DB;

/**
 * Satu-satunya jalan menulis paket ([BL-103] P1).
 *
 * Harga paket tidak pernah diedit tanpa jejak: tiap perubahan menutup versi lama
 * dan membuka versi baru, supaya penjualan offline kemarin masih bisa dinilai
 * terhadap paket yang berlaku kemarin.
 */
class BundleRuleWriter
{
    public function __construct(
        private readonly BundleService $bundles,
        private readonly DiscountService $discounts,
    ) {}

    /**
     * @param  array<string, mixed>  $data  isi formulir yang sudah divalidasi
     */
    public function save(BundleRule $rule, array $data, User $owner): BundleRule
    {
        return DB::transaction(function () use ($rule, $data, $owner) {
            $rule->fill($data);
            $rule->tenant_id = $owner->tenant_id;
            $this->approve($rule, $owner);
            $rule->save();
            $this->recordVersion($rule, $owner);

            return $rule;
        });
    }

    public function toggle(BundleRule $rule, User $owner): BundleRule
    {
        return DB::transaction(function () use ($rule, $owner) {
            $rule->update(['is_active' => ! $rule->is_active]);
            $this->recordVersion($rule, $owner);

            return $rule;
        });
    }

    /** Owner menyetujui harga yang sama terhadap batas untung HARI INI. */
    public function reconfirm(BundleRule $rule, User $owner): BundleRule
    {
        return DB::transaction(function () use ($rule, $owner) {
            $this->approve($rule, $owner);
            $rule->save();
            $this->recordVersion($rule, $owner);

            return $rule;
        });
    }

    public function delete(BundleRule $rule): void
    {
        DB::transaction(function () use ($rule) {
            $rule->versions()->whereNull('effective_until')->update(['effective_until' => now()]);
            $rule->delete();
        });
    }

    /**
     * Bekukan keadaan yang sedang disetujui: lantainya, harga pasangannya, dan
     * — bila harganya memang di bawah lantai atau modalnya tidak diketahui —
     * siapa yang menyetujuinya.
     */
    private function approve(BundleRule $rule, User $owner): void
    {
        $partner = ProductVariant::findOrFail($rule->partner_variant_id);
        $trigger = ProductVariant::findOrFail($rule->trigger_variant_id);

        $floor = $this->discounts->floorFor($partner, $owner->tenant ?? Tenant::findOrFail($owner->tenant_id));
        $price = $this->bundles->partnerPrice((float) $rule->bundle_price, (float) $trigger->price);
        $needsApproval = $floor === null || $price < $floor;

        $rule->fill([
            'floor_at_approval' => $floor,
            'partner_price_at_approval' => max(0, $price),
            'below_floor_approved_by' => $needsApproval ? $owner->id : null,
            'below_floor_approved_at' => $needsApproval ? now() : null,
        ]);
    }

    private function recordVersion(BundleRule $rule, User $owner): void
    {
        $now = now();

        $rule->versions()->whereNull('effective_until')->update(['effective_until' => $now]);

        $rule->versions()->create([
            ...$rule->only(BundleRule::VERSIONED),
            'saved_by' => $owner->id,
            'effective_from' => $now,
        ]);

        $rule->unsetRelation('currentVersion');
    }
}
