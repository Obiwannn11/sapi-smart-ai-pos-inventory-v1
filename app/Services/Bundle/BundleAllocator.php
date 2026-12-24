<?php

namespace App\Services\Bundle;

/**
 * Siapa berpasangan dengan siapa di dalam satu keranjang ([BL-103]).
 *
 * Aturannya, seluruhnya keputusan pemilik:
 *
 *   1. Berpasangan 1:1, hanya pasangan yang lengkap. Nasi ×1 + Teh ×3 memotong
 *      satu Teh.
 *   2. Satu unit pemicu membuka SATU paket. Bila beberapa paket memperebutkannya,
 *      yang penghematannya terbesar bagi pelanggan menang.
 *   3. Tidak bertumpuk dengan diskon per barang: paket hanya dipakai bila lebih
 *      murah daripada harga barang itu sendiri. Sama besar = diskonnya menang.
 *
 * Satu unit tidak pernah ikut dua pasangan, sebagai pemicu maupun pasangan.
 * Tanpa itu, paket A→B dan B→A pada A×1 + B×1 akan memotong keduanya.
 *
 * `resources/js/support/bundle.js` menjalankan langkah yang sama di layar kasir,
 * dan HARUS tetap menjawab hal yang sama: yang satu mengutip, yang lain menagih.
 * `BundleAllocatorTest` menjalankan skenario yang sama di keduanya.
 */
class BundleAllocator
{
    /**
     * @param  list<array{variant_id: int, qty: int, own_price: ?float}>  $lines
     *                                                                            `own_price` harga satuan baris itu tanpa paket; null = baris ini
     *                                                                            tidak boleh dipotong paket (harga khusus), tapi tetap boleh memicu
     * @param  list<array{rule_id: int, trigger_variant_id: int, partner_variant_id: int, price: float}>  $offers
     * @return list<list<array{qty: int, offer: ?array<string, mixed>, trigger_line: ?int}>> pecahan tiap baris, dalam urutan `$lines`
     */
    public function allocate(array $lines, array $offers): array
    {
        $free = array_map(fn (array $line) => (int) $line['qty'], $lines);
        $taken = array_fill(0, count($lines), []);

        foreach ($this->rank($lines, $offers) as $offer) {
            foreach ($lines as $partner => $line) {
                if ($line['variant_id'] !== $offer['partner_variant_id']
                    || $line['own_price'] === null
                    || $line['own_price'] <= $offer['price']) {
                    continue;
                }

                foreach ($lines as $trigger => $candidate) {
                    if ($candidate['variant_id'] !== $offer['trigger_variant_id']) {
                        continue;
                    }

                    $pairs = min($free[$partner], $free[$trigger]);

                    if ($pairs < 1) {
                        continue;
                    }

                    $free[$partner] -= $pairs;
                    $free[$trigger] -= $pairs;

                    // Satu baris yang dipotong paket yang sama lewat dua baris
                    // pemicu tetap satu pecahan, menunjuk pemicu pertamanya.
                    $taken[$partner][$offer['rule_id']] ??= ['qty' => 0, 'offer' => $offer, 'trigger_line' => $trigger];
                    $taken[$partner][$offer['rule_id']]['qty'] += $pairs;
                }
            }
        }

        $pieces = [];

        foreach ($lines as $index => $line) {
            $pieces[$index] = array_values($taken[$index]);
            $rest = $line['qty'] - array_sum(array_column($pieces[$index], 'qty'));

            if ($rest > 0) {
                $pieces[$index][] = ['qty' => $rest, 'offer' => null, 'trigger_line' => null];
            }
        }

        return $pieces;
    }

    /**
     * Paket yang benar-benar menghemat di keranjang ini, terbesar lebih dulu.
     *
     * @param  list<array{variant_id: int, qty: int, own_price: ?float}>  $lines
     * @param  list<array<string, mixed>>  $offers
     * @return list<array<string, mixed>>
     */
    private function rank(array $lines, array $offers): array
    {
        $ownPrices = [];

        foreach ($lines as $line) {
            if ($line['own_price'] !== null) {
                $ownPrices[$line['variant_id']] ??= $line['own_price'];
            }
        }

        $saving = fn (array $offer): float => ($ownPrices[$offer['partner_variant_id']] ?? 0.0) - $offer['price'];

        $offers = array_values(array_filter($offers, fn (array $offer) => $saving($offer) > 0));

        usort($offers, fn (array $a, array $b) => [$saving($b), $a['rule_id']] <=> [$saving($a), $b['rule_id']]);

        return $offers;
    }
}
