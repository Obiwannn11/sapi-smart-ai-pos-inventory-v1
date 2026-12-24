<?php

namespace App\Services\Upsell\Strategies;

use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Models\UpsellEvent;
use App\Services\Bundle\BundleService;
use App\Services\DiscountService;
use App\Services\Upsell\Suggestion;
use App\Services\Upsell\SuggestionStrategy;
use Illuminate\Database\Eloquent\Collection;

/**
 * Kartu paket di strip kasir ([BL-103]): SATU kartu per barang pemicu, berisi
 * daftar pilihan paketnya.
 *
 * Satu kartu, bukan satu per paket: pelanggan ditawari sekali ("mau sekalian
 * minum?"), dan tiga paket nasi goreng tidak boleh memakan seluruh jatah
 * tawaran transaksi itu.
 *
 * Kartu ini hanya MENAWARKAN. Harga paketnya berlaku karena isi keranjang, jadi
 * mematikan jenis saran ini tidak mematikan potongannya.
 */
class BundleStrategy implements SuggestionStrategy
{
    /** Di atas aturan owner yang sedang berdiskon (paling tinggi 2999). */
    private const SCORE = 3000.0;

    public function __construct(
        private readonly BundleService $bundles,
        private readonly DiscountService $discounts,
    ) {}

    /**
     * @param  Collection<int, ProductVariant>  $sellableVariants
     * @return array<int, list<Suggestion>>
     */
    public function suggestFor(Tenant $tenant, Collection $sellableVariants): array
    {
        $variants = $sellableVariants->keyBy('id');
        $offers = $this->bundles->offers($tenant, $variants);

        if ($offers === []) {
            return [];
        }

        $rules = $this->discounts->rulesFor($tenant, $variants->keys()->all());
        $options = [];

        foreach ($offers as $offer) {
            $partner = $variants->get($offer['partner_variant_id']);
            $ownPrice = $this->discounts->effectivePrice($partner, $tenant, $rules);

            // Diskonnya sendiri sudah sama murah atau lebih: yang akan tercatat
            // diskonnya, jadi menawarkan paketnya menjanjikan potongan kosong.
            if ($ownPrice <= $offer['price']) {
                continue;
            }

            $triggerPrice = $this->discounts->effectivePrice(
                $variants->get($offer['trigger_variant_id']),
                $tenant,
                $rules,
            );

            $options[$offer['trigger_variant_id']][] = [
                'rule_id' => $offer['rule_id'],
                'label' => $offer['label'],
                'note' => $offer['note'],
                'variant_id' => $partner->id,
                'name' => $offer['partner_name'],
                'variant_name' => $partner->product->name.' - '.$partner->name,
                'price' => $offer['price'],
                // Barangnya masuk keranjang pada harganya sendiri; alokatorlah
                // yang memotongnya, sama seperti bila kasir memilihnya manual.
                'own_price' => $ownPrice,
                'saving' => round($ownPrice - $offer['price'], 2),
                // Total yang benar-benar dibayar, termasuk bila pemicunya
                // sendiri sedang berdiskon.
                'total' => round($triggerPrice + $offer['price'], 2),
            ];
        }

        return array_map(function (array $choices) use ($offers): array {
            usort($choices, fn (array $a, array $b) => [$b['saving'], $a['rule_id']] <=> [$a['saving'], $b['rule_id']]);

            return [$this->toSuggestion($choices, $offers)];
        }, $options);
    }

    /**
     * @param  non-empty-list<array<string, mixed>>  $choices
     * @param  list<array<string, mixed>>  $offers
     */
    private function toSuggestion(array $choices, array $offers): Suggestion
    {
        $offer = array_column($offers, null, 'rule_id')[$choices[0]['rule_id']];

        return new Suggestion(
            type: UpsellEvent::TYPE_BUNDLE,
            reason: UpsellEvent::REASON_BUNDLE_RULE,
            label: count($choices) === 1 ? $choices[0]['label'] : "Paket {$offer['trigger_name']}",
            note: count($choices) === 1 ? $choices[0]['note'] : 'Pilih satu paket',
            extraAmount: $choices[0]['price'],
            score: self::SCORE,
            triggerVariantId: $offer['trigger_variant_id'],
            options: $choices,
        );
    }
}
