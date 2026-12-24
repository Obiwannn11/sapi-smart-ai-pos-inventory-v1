<?php

namespace App\Services\Bundle;

use App\Models\BundleRuleVersion;
use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Models\TransactionItem;
use App\Services\DiscountService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Menilai potongan paket yang diklaim penjualan offline ([BL-103] P1–P6).
 *
 * Harganya tidak pernah diubah di sini: pelanggan sudah membayar dan struknya
 * sudah tercetak. Yang dihasilkan hanya jejak dari aturan milik SERVER, ditambah
 * alasan spesifik bila klaimnya tidak bisa dijelaskan paket yang berlaku pada
 * saat penjualannya terjadi.
 */
class OfflineBundleVerifier
{
    public const VERSION_UNKNOWN = 'bundle_version_unknown';

    public const VERSION_CHANGED = 'bundle_version_changed';

    public const MISSING_TRIGGER = 'bundle_missing_trigger';

    public const PRICE_MISMATCH = 'bundle_price_mismatch';

    public const FLOOR_CHANGED = 'bundle_floor_changed';

    public const OWN_DISCOUNT_LARGER = 'bundle_own_discount_larger';

    public function __construct(
        private readonly BundleService $bundles,
        private readonly DiscountService $discounts,
    ) {}

    /** Kalimat yang dibaca owner di halaman Tinjau Transaksi Offline. */
    public static function explain(string $code): string
    {
        return match ($code) {
            self::VERSION_UNKNOWN => 'memakai harga paket yang tidak dikenal. Periksa harga yang ditagih.',
            self::VERSION_CHANGED => 'paketnya sudah diubah, dihentikan, atau berakhir sebelum penjualan ini terjadi.',
            self::MISSING_TRIGGER => 'potongan paket tanpa barang pemicu yang cukup di transaksi ini.',
            self::PRICE_MISMATCH => 'harga yang ditagih tidak sama dengan harga paketnya.',
            self::FLOOR_CHANGED => 'batas untung naik sebelum perangkat tersambung, jadi paket ini terjual di bawahnya.',
            self::OWN_DISCOUNT_LARGER => 'diskon barangnya sendiri saat itu sama besar atau lebih besar daripada potongan paketnya.',
            default => 'perlu diperiksa.',
        };
    }

    /**
     * @param  list<array<string, mixed>>  $items  baris payload, sudah terpecah per potongan
     * @return array<int, array{columns: array<string, mixed>, reasons: list<string>, trigger_line: ?int}> hanya baris yang mengklaim paket
     */
    public function verify(Tenant $tenant, array $items, Carbon $occurredAt): array
    {
        $claims = array_filter($items, fn (array $line) => ($line['bundle_rule_id'] ?? null) !== null
            && ($line['override_unit_price'] ?? null) === null);

        if ($claims === []) {
            return [];
        }

        $versions = BundleRuleVersion::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereIn('bundle_rule_id', array_column($claims, 'bundle_rule_id'))
            ->orderBy('id')
            ->get();

        $variants = ProductVariant::withTrashed()
            ->whereHas('product', fn ($query) => $query->withTrashed()->where('tenant_id', $tenant->id))
            ->findMany([
                ...array_column($items, 'variant_id'),
                ...$versions->pluck('trigger_variant_id'),
            ])
            ->keyBy('id');

        // Unit yang sudah dipotong paket tidak bisa sekaligus memicu paket lain.
        $free = array_map(fn (array $line) => (int) ($line['qty'] ?? 0), array_diff_key($items, $claims));
        $verified = [];

        foreach ($claims as $index => $line) {
            $verified[$index] = $this->verifyLine($tenant, $line, $items, $versions, $variants, $free, $occurredAt);
        }

        return $verified;
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  list<array<string, mixed>>  $items
     * @param  Collection<int, BundleRuleVersion>  $versions
     * @param  Collection<int, ProductVariant>  $variants
     * @param  array<int, int>  $free  unit pemicu yang belum terpakai, per indeks baris
     * @return array{columns: array<string, mixed>, reasons: list<string>, trigger_line: ?int}
     */
    private function verifyLine(
        Tenant $tenant,
        array $line,
        array $items,
        Collection $versions,
        Collection $variants,
        array &$free,
        Carbon $occurredAt,
    ): array {
        $columns = [
            'discount_rule_id' => null,
            'discount_source' => TransactionItem::DISCOUNT_SOURCE_BUNDLE,
            'discount_reason' => null,
        ];

        $candidates = $versions
            ->where('bundle_rule_id', (int) $line['bundle_rule_id'])
            ->where('partner_variant_id', (int) $line['variant_id']);

        $claimed = $candidates->firstWhere('id', (int) ($line['bundle_version_id'] ?? 0));
        $inForce = $candidates->last(fn (BundleRuleVersion $version) => $version->wasInForceAt($occurredAt));
        $version = $claimed ?? $inForce;

        if ($version === null || ! $variants->has($line['variant_id'])) {
            return ['columns' => $columns, 'reasons' => [self::VERSION_UNKNOWN], 'trigger_line' => null];
        }

        $reasons = [];

        if ($claimed === null) {
            $reasons[] = self::VERSION_UNKNOWN;
        } elseif ($inForce === null || ! $this->sameTerms($claimed, $inForce)) {
            $reasons[] = self::VERSION_CHANGED;
        }

        [$triggerLine, $covered] = $this->takeTrigger($version->trigger_variant_id, (int) $line['qty'], $items, $free);

        if (! $covered) {
            $reasons[] = self::MISSING_TRIGGER;
        }

        // Dihitung atas harga katalog yang DILIHAT perangkat, karena itulah yang
        // dipakainya menghitung. Perbedaannya dengan katalog server ditandai
        // tersendiri oleh `offlineDiscountTrail()`.
        $partner = $this->pricedAs($variants->get($line['variant_id']), $line['catalog_unit_price'] ?? null);
        $trigger = $variants->get($version->trigger_variant_id);
        $trigger = $trigger === null
            ? null
            : $this->pricedAs($trigger, $triggerLine === null ? null : ($items[$triggerLine]['catalog_unit_price'] ?? null));

        $paid = (float) $line['unit_price'];
        $floor = $this->discounts->floorFor($partner, $tenant);
        $approver = null;

        if ($trigger !== null) {
            $terms = $this->bundles->evaluate($version, $trigger, $partner, $tenant, $occurredAt);

            if ($this->same($paid, $terms['written_price'])) {
                $floorChanged = $terms['needs_reconfirm'] && $terms['floor'] !== null;
                $floor = $version->floor_at_approval !== null ? (float) $version->floor_at_approval : $floor;

                if ($floorChanged) {
                    $reasons[] = self::FLOOR_CHANGED;
                    $approver = $version->below_floor_approved_by ?? $version->saved_by;
                } elseif ($floor !== null && $paid < $floor) {
                    $approver = $version->below_floor_approved_by;
                }
            } elseif ($terms['price'] === null || ! $this->same($paid, $terms['price'])) {
                $reasons[] = self::PRICE_MISMATCH;
            }
        }

        if ($this->discounts->priceFor($partner, $tenant, on: $occurredAt)['price'] <= $paid) {
            $reasons[] = self::OWN_DISCOUNT_LARGER;
        }

        $names = $this->bundles->shortNames($variants->only([$version->trigger_variant_id, $partner->id]));

        return [
            'columns' => [
                ...$columns,
                'discount_reason' => $version->note,
                'bundle_rule_id' => $version->bundle_rule_id,
                'bundle_label' => $trigger === null
                    ? null
                    : $this->bundles->label($names[$trigger->id], $names[$partner->id]),
                'margin_floor_at_sale' => $floor,
                'below_floor_approved_by' => $approver,
            ],
            'reasons' => $reasons,
            'trigger_line' => $triggerLine,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<int, int>  $free
     * @return array{0: ?int, 1: bool} [baris pemicu pertama, seluruh unitnya berpasangan]
     */
    private function takeTrigger(int $triggerVariantId, int $qty, array $items, array &$free): array
    {
        $first = null;

        foreach ($free as $index => $available) {
            if ($qty < 1) {
                break;
            }

            if ($available < 1 || (int) $items[$index]['variant_id'] !== $triggerVariantId) {
                continue;
            }

            $used = min($available, $qty);
            $free[$index] -= $used;
            $qty -= $used;
            $first ??= $index;
        }

        return [$first, $qty < 1];
    }

    /** Dua versi yang menagih hal yang sama; konfirmasi ulang melahirkan versi baru tanpa mengubahnya. */
    private function sameTerms(BundleRuleVersion $a, BundleRuleVersion $b): bool
    {
        return $a->trigger_variant_id === $b->trigger_variant_id
            && $a->partner_variant_id === $b->partner_variant_id
            && $this->same((float) $a->bundle_price, (float) $b->bundle_price);
    }

    private function pricedAs(ProductVariant $variant, mixed $price): ProductVariant
    {
        if ($price === null) {
            return $variant;
        }

        $seen = clone $variant;
        $seen->price = (float) $price;

        return $seen;
    }

    private function same(float $a, float $b): bool
    {
        return abs($a - $b) < 0.01;
    }
}
