<?php

namespace App\Services\Reports;

use App\Models\BundleRule;
use App\Models\DiscountRule;
use App\Models\TransactionItem;
use App\Services\BusinessClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Potongan harga satu periode, dipecah menurut ASALNYA ([BL-116] butir 3).
 *
 * Lima jenis, dan jumlah kelimanya selalu sama dengan total potongan periode
 * itu — tidak ada rupiah yang hilang karena asalnya tidak dikenali:
 *
 *   `rule` — aturan yang masih ada, satu baris per aturan.
 *   `deleted_rule` — aturannya sudah dihapus. Namanya diambil dari alasan yang
 *     beku di baris penjualan, satu baris per alasan dan barang, karena tiap
 *     aturan menyasar satu barang.
 *   `bundle` — paket ([BL-103]), satu baris per paket. Paket yang dihapus
 *     tetap bisa dibaca karena barisnya hanya di-soft-delete.
 *   `owner_price` — harga khusus yang diketik owner. Satu kelompok, bukan satu
 *     per alasan: alasannya teks bebas dan nyaris tidak pernah sama dua kali.
 *   `unknown` — asalnya tidak pernah tercatat: penjualan sebelum kolom
 *     `discount_source` ada, atau potongan offline tanpa aturan yang cocok.
 */
class DiscountPerformance
{
    public const KIND_RULE = 'rule';

    public const KIND_DELETED_RULE = 'deleted_rule';

    public const KIND_BUNDLE = 'bundle';

    public const KIND_OWNER_PRICE = 'owner_price';

    public const KIND_UNKNOWN = 'unknown';

    /**
     * @param  Builder<TransactionItem>  $items  item transaksi yang sudah disaring ke periodenya
     * @return list<array{
     *     kind: string,
     *     label: string,
     *     variants: list<string>,
     *     status: string,
     *     items: int,
     *     qty: int,
     *     gross_sales: float,
     *     total_given: float,
     *     net_sales: float
     * }>
     */
    public function for(Builder $items): array
    {
        $rows = $items
            ->join('product_variants', 'product_variants.id', '=', 'transaction_items.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('transaction_items.discount_amount', '>', 0)
            ->select([
                'transaction_items.discount_rule_id',
                'transaction_items.discount_source',
                'transaction_items.discount_reason',
                'transaction_items.bundle_rule_id',
                'transaction_items.bundle_label',
                'transaction_items.product_variant_id',
                'products.name as product_name',
                'product_variants.name as catalog_variant_name',
            ])
            ->selectRaw('COUNT(*) as items')
            ->selectRaw('SUM(transaction_items.qty) as total_qty')
            ->selectRaw('SUM(transaction_items.discount_amount * transaction_items.qty) as total_given')
            ->selectRaw('SUM(transaction_items.subtotal) as net_sales')
            ->groupBy(
                'transaction_items.discount_rule_id',
                'transaction_items.discount_source',
                'transaction_items.discount_reason',
                'transaction_items.bundle_rule_id',
                'transaction_items.bundle_label',
                'transaction_items.product_variant_id',
                'products.name',
                'product_variants.name',
            )
            ->get();

        $rules = DiscountRule::query()
            ->whereKey($rows->pluck('discount_rule_id')->filter()->unique()->values())
            ->get()
            ->keyBy('id');

        $bundles = BundleRule::withTrashed()
            ->whereKey($rows->pluck('bundle_rule_id')->filter()->unique()->values())
            ->get()
            ->keyBy('id');

        return $rows
            ->groupBy(fn (TransactionItem $row) => $this->groupKey($row))
            ->map(fn (Collection $group) => $this->summarize($group, $rules, $bundles))
            ->sortByDesc('total_given')
            ->values()
            ->all();
    }

    private function kindOf(TransactionItem $row): string
    {
        return match (true) {
            $row->discount_source === TransactionItem::DISCOUNT_SOURCE_BUNDLE => self::KIND_BUNDLE,
            $row->discount_rule_id !== null => self::KIND_RULE,
            $row->discount_source === TransactionItem::DISCOUNT_SOURCE_RULE => self::KIND_DELETED_RULE,
            $row->discount_source === TransactionItem::DISCOUNT_SOURCE_OWNER_PRICE => self::KIND_OWNER_PRICE,
            default => self::KIND_UNKNOWN,
        };
    }

    private function groupKey(TransactionItem $row): string
    {
        $kind = $this->kindOf($row);

        return match ($kind) {
            self::KIND_RULE => "{$kind}:{$row->discount_rule_id}",
            self::KIND_BUNDLE => "{$kind}:{$row->bundle_rule_id}",
            self::KIND_DELETED_RULE => "{$kind}:{$row->product_variant_id}:{$row->discount_reason}",
            default => $kind,
        };
    }

    /**
     * @param  Collection<int, TransactionItem>  $group
     * @param  Collection<int, DiscountRule>  $rules
     * @param  Collection<int, BundleRule>  $bundles
     * @return array<string, mixed>
     */
    private function summarize(Collection $group, Collection $rules, Collection $bundles): array
    {
        $first = $group->first();
        $kind = $this->kindOf($first);
        $rule = $rules->get($first->discount_rule_id);

        $netSales = (float) $group->sum('net_sales');
        $totalGiven = (float) $group->sum('total_given');

        return [
            'kind' => $kind,
            'label' => match ($kind) {
                self::KIND_BUNDLE => $group->pluck('bundle_label')->filter()->last() ?? 'Paket yang tidak dikenali',
                self::KIND_OWNER_PRICE => 'Harga khusus dari pemilik',
                self::KIND_UNKNOWN => 'Asal potongan tidak tercatat',
                default => $rule?->reason ?? $first->discount_reason ?? 'Tanpa keterangan',
            },
            // Barang yang benar-benar TERJUAL, bukan sasaran aturannya hari
            // ini: aturan bisa disunting ke barang lain sesudah dipakai.
            'variants' => $group
                ->map(fn (TransactionItem $row) => "{$row->product_name} - {$row->catalog_variant_name}")
                ->unique()
                ->sort()
                ->values()
                ->all(),
            'status' => match ($kind) {
                self::KIND_RULE => $rule?->statusOn(BusinessClock::now()) ?? 'Sudah dihapus',
                self::KIND_DELETED_RULE => 'Sudah dihapus',
                self::KIND_BUNDLE => $bundles->get($first->bundle_rule_id)?->statusOn(BusinessClock::now()) ?? 'Tidak diketahui',
                self::KIND_OWNER_PRICE => 'Bukan aturan',
                default => 'Tidak diketahui',
            },
            'items' => (int) $group->sum('items'),
            'qty' => (int) $group->sum('total_qty'),
            // Diturunkan dari yang tertagih + potongannya, dengan alasan yang
            // sama seperti di ReportController::discountSummary().
            'gross_sales' => round($netSales + $totalGiven, 2),
            'total_given' => $totalGiven,
            'net_sales' => $netSales,
        ];
    }
}
