<?php

namespace App\Services\Bundle;

use App\Models\BundleRule;
use App\Models\BundleRuleVersion;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Models\TransactionItem;
use App\Services\DiscountService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Berapa harga barang pasangan di dalam sebuah paket ([BL-103]).
 *
 * Owner menulis harga PAKET; yang disimpan penjualan adalah potongan pada baris
 * pasangan. Terjemahannya hanya di sini, supaya formulir, strip, checkout, dan
 * sinkronisasi offline tidak punya empat jawaban.
 *
 * Paket boleh dijual di bawah batas untung, tapi hanya selama keadaannya masih
 * yang disetujui owner. Begitu lantainya naik melewati `floor_at_approval`, atau
 * harga pasangannya jatuh di bawah yang disetujui (harga katalog pemicunya
 * naik), izinnya tidak lagi mencakup keadaan itu: harganya dijepit ke lantai
 * hari ini sampai owner mengonfirmasi ulang.
 */
class BundleService
{
    public const REASON_EXPIRED = 'expired';

    /** Harga paket lebih kecil daripada harga pemicunya sendiri. */
    public const REASON_EXCEEDS_PARTNER = 'exceeds_partner';

    public const REASON_NO_SAVING = 'no_saving';

    /** Modal pasangannya belum diisi dan owner belum mengonfirmasinya. */
    public const REASON_UNKNOWN_COST = 'unknown_cost';

    /** Lantai hari ini sudah setinggi harga katalog — tidak ada sisa potongan. */
    public const REASON_FLOOR_ABSORBED = 'floor_absorbed';

    public function __construct(private readonly DiscountService $discounts) {}

    /**
     * Harga satuan barang pasangan menurut paket ini.
     *
     * `price` null berarti paketnya tidak memotong apa pun, dan `reason`
     * menyebutkan sebabnya. `needs_reconfirm` berarti izin owner tidak lagi
     * mencakup keadaan hari ini.
     *
     * @return array{price: ?float, written_price: float, discount: float, floor: ?float, reason: ?string, needs_reconfirm: bool}
     */
    public function evaluate(
        BundleRule|BundleRuleVersion $terms,
        ProductVariant $trigger,
        ProductVariant $partner,
        Tenant $tenant,
        ?Carbon $on = null,
    ): array {
        $catalog = (float) $partner->price;
        $written = $this->partnerPrice((float) $terms->bundle_price, (float) $trigger->price);
        $floor = $this->discounts->floorFor($partner, $tenant);

        $result = fn (?float $price, ?string $reason, bool $needsReconfirm = false): array => [
            'price' => $price,
            'written_price' => $written,
            'discount' => $price === null ? 0.0 : round($catalog - $price, 2),
            'floor' => $floor,
            'reason' => $reason,
            'needs_reconfirm' => $needsReconfirm,
        ];

        if (! $this->discounts->isDiscountable($partner, $on)) {
            return $result(null, self::REASON_EXPIRED);
        }

        if ($written < 0) {
            return $result(null, self::REASON_EXCEEDS_PARTNER);
        }

        if ($written >= $catalog) {
            return $result(null, self::REASON_NO_SAVING);
        }

        $approved = $terms->below_floor_approved_at !== null
            && $written >= (float) $terms->partner_price_at_approval;

        if ($floor === null) {
            return $approved
                ? $result($written, null)
                : $result(null, self::REASON_UNKNOWN_COST, needsReconfirm: true);
        }

        if ($written >= $floor) {
            return $result($written, null);
        }

        if ($approved && $terms->floor_at_approval !== null && $floor <= (float) $terms->floor_at_approval) {
            return $result($written, null);
        }

        return $floor < $catalog
            ? $result($floor, null, needsReconfirm: true)
            : $result(null, self::REASON_FLOOR_ABSORBED, needsReconfirm: true);
    }

    /**
     * Harga pasangan yang tersisa sesudah pemicunya dibayar penuh, dibulatkan
     * ke atas seperti diskon. Negatif = potongannya melebihi harga pasangannya.
     */
    public function partnerPrice(float $bundlePrice, float $triggerPrice): float
    {
        $rest = $bundlePrice - $triggerPrice;

        return $rest < 0 ? $rest : $this->discounts->roundUp($rest);
    }

    /**
     * Paket yang berlaku hari ini, siap dipakai BundleAllocator.
     *
     * @param  ?Collection<int, ProductVariant>  $variants  isi keranjang, dipetakan per id; null = seluruh katalog aktif
     * @return list<array<string, mixed>>
     */
    public function offers(Tenant $tenant, ?Collection $variants = null, ?Carbon $on = null): array
    {
        // Scope tenant EKSPLISIT, alasannya di DiscountService::rulesFor().
        $rules = BundleRule::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('tenant_id', $tenant->id)
            ->activeOn($on ?? now())
            ->when($variants !== null, fn ($query) => $query
                ->whereIn('trigger_variant_id', $variants->keys())
                ->whereIn('partner_variant_id', $variants->keys()))
            ->with('currentVersion')
            ->orderBy('id')
            ->get();

        if ($rules->isEmpty()) {
            return [];
        }

        $variants ??= ProductVariant::whereIn('id', [
            ...$rules->pluck('trigger_variant_id'),
            ...$rules->pluck('partner_variant_id'),
        ])
            ->whereHas('product', fn ($query) => $query->where('tenant_id', $tenant->id)->where('is_active', true))
            ->get()
            ->keyBy('id');

        $names = $this->shortNames($variants->only([
            ...$rules->pluck('trigger_variant_id'),
            ...$rules->pluck('partner_variant_id'),
        ]));

        $offers = [];

        foreach ($rules as $rule) {
            $trigger = $variants->get($rule->trigger_variant_id);
            $partner = $variants->get($rule->partner_variant_id);

            if ($trigger === null || $partner === null) {
                continue;
            }

            $terms = $this->evaluate($rule, $trigger, $partner, $tenant, $on);

            if ($terms['price'] === null) {
                continue;
            }

            $offers[] = [
                'rule_id' => $rule->id,
                'version_id' => $rule->currentVersion?->id,
                'trigger_variant_id' => $trigger->id,
                'partner_variant_id' => $partner->id,
                'trigger_name' => $names[$trigger->id],
                'partner_name' => $names[$partner->id],
                'label' => $this->label($names[$trigger->id], $names[$partner->id]),
                'note' => $rule->note,
                'price' => $terms['price'],
                'catalog_price' => (float) $partner->price,
                'floor' => $terms['floor'],
                'below_floor_approved_by' => $terms['floor'] !== null && $terms['price'] < $terms['floor']
                    ? $rule->below_floor_approved_by
                    : null,
            ];
        }

        return $offers;
    }

    /**
     * Jejak satu baris yang dipotong paket — dibekukan seperti jejak diskon.
     *
     * @param  array<string, mixed>  $offer
     * @return array<string, mixed>
     */
    public function trailColumns(array $offer, ProductVariant $partner): array
    {
        return [
            'original_unit_price' => $offer['catalog_price'],
            'discount_amount' => round($offer['catalog_price'] - $offer['price'], 2),
            'discount_rule_id' => null,
            'discount_source' => TransactionItem::DISCOUNT_SOURCE_BUNDLE,
            'discount_reason' => $offer['note'],
            'bundle_rule_id' => $offer['rule_id'],
            'bundle_label' => $offer['label'],
            'cost_price_at_sale' => $partner->cost_price,
            'margin_floor_at_sale' => $offer['floor'],
            'below_floor_approved_by' => $offer['below_floor_approved_by'],
        ];
    }

    /** Teks yang tercetak di struk: "Paket Nasi Goreng + Teh Manis". */
    public function label(string $triggerName, string $partnerName): string
    {
        return mb_substr("Paket {$triggerName} + {$partnerName}", 0, 255);
    }

    /**
     * Nama barang seperti yang disebut orang: nama produknya saja, dan variannya
     * baru ikut bila produk itu memang punya lebih dari satu.
     *
     * @param  Collection<int, ProductVariant>  $variants
     * @return array<int, string>
     */
    public function shortNames(Collection $variants): array
    {
        $products = Product::withoutGlobalScopes()
            ->withCount('variants')
            ->findMany($variants->pluck('product_id')->unique())
            ->keyBy('id');

        return $variants
            ->mapWithKeys(function (ProductVariant $variant) use ($products) {
                $product = $products->get($variant->product_id);

                return [$variant->id => match (true) {
                    $product === null => $variant->name,
                    $product->variants_count > 1 => "{$product->name} {$variant->name}",
                    default => $product->name,
                }];
            })
            ->all();
    }
}
