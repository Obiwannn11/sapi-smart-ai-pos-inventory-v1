<?php

namespace App\Services\Upsell;

use App\Models\Tenant;
use App\Models\UpsellEvent;
use App\Services\Upsell\Strategies\AttachModifierStrategy;
use App\Services\Upsell\Strategies\BundleStrategy;
use App\Services\Upsell\Strategies\ManualRuleStrategy;
use App\Services\Upsell\Strategies\PressedStockStrategy;
use App\Services\Upsell\Strategies\UpsizeVariantStrategy;

/**
 * Merakit indeks saran untuk satu tenant.
 *
 * Pembagian kerjanya disengaja: KANDIDAT dihitung di server (query ko-okurensi,
 * filter stok, filter kedaluwarsa — mahal dan butuh DB), sedangkan PENYARINGAN
 * terhadap isi keranjang dilakukan client (murah, dan berubah tiap klik).
 *
 * Konsekuensi terpentingnya: indeks ikut props POS, sehingga ikut ter-snapshot
 * `useCatalogCache` dan hidup saat perangkat offline tanpa kode tambahan. Sebuah
 * endpoint per-perubahan-keranjang akan mati justru di warung yang sinyalnya
 * paling buruk.
 */
class UpsellIndexBuilder
{
    public function __construct(
        private AttachModifierStrategy $attachModifier,
        private UpsizeVariantStrategy $upsizeVariant,
        private PressedStockStrategy $pressedStock,
        private ManualRuleStrategy $manualRule,
        private BundleStrategy $bundle,
    ) {}

    /**
     * Indeks penuh untuk dikirim ke POS.
     *
     * `$withBundles` mati untuk self-order: paket belum berlaku di sana, dan
     * kartu yang menawarkannya akan menjanjikan harga yang tidak ditagih
     * ([BL-103]).
     *
     * @return array{by_variant: array<int, list<array<string, mixed>>>, cart_level: list<array<string, mixed>>, max_per_transaction: int, mandatory: bool, generated_at: string}
     */
    public function build(Tenant $tenant, bool $withBundles = true): array
    {
        $maxPerTransaction = (int) config('upsell.max_per_transaction', 2);

        // Ikut indeks, bukan prop tersendiri: dengan begitu saklarnya
        // ter-snapshot useCatalogCache bersama sarannya dan tetap berlaku saat
        // perangkat offline. Saran yang wajib diselesaikan online tapi bebas
        // dilewati offline adalah aturan yang tidak berarti apa-apa.
        $mandatory = (bool) $tenant->upsell_mandatory;

        if (! config('upsell.enabled', true)) {
            return $this->emptyIndex($maxPerTransaction);
        }

        $sellable = SellableVariantQuery::for($tenant)
            ->with('product:id,name')
            ->get();

        $byVariant = [];

        foreach ($this->triggeredSuggestions($tenant, $sellable, $withBundles) as $variantId => $suggestions) {
            usort($suggestions, fn (Suggestion $a, Suggestion $b) => $b->rankScore() <=> $a->rankScore());

            $byVariant[$variantId] = array_map(
                fn (Suggestion $suggestion) => $suggestion->toArray(),
                array_slice($suggestions, 0, $maxPerTransaction),
            );
        }

        return [
            'by_variant' => $byVariant,
            'cart_level' => array_map(
                fn (Suggestion $suggestion) => $suggestion->toArray(),
                $this->cartLevelSuggestions($tenant),
            ),
            'max_per_transaction' => $maxPerTransaction,
            'mandatory' => $mandatory,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Daftar saran datar untuk sebuah keranjang yang sudah diketahui isinya —
     * dipakai jalur self-order, di mana tidak ada snapshot katalog yang perlu
     * dihidupi dan keranjangnya dikirim langsung.
     *
     * `$accepted` dan `$rejected` adalah jawaban pelanggan atas saran sebelumnya
     * di keranjang yang sama. Server tidak bisa menebaknya: Croissant di
     * keranjang bisa datang dari saran, bisa juga dipilih pelanggan sendiri.
     *
     * @param  list<int>  $variantIds
     * @param  list<array{type: string, trigger_variant_id?: ?int, suggested_variant_id?: ?int, suggested_modifier_id?: ?int}>  $accepted
     * @param  list<array{type: string, trigger_variant_id?: ?int, suggested_variant_id?: ?int, suggested_modifier_id?: ?int}>  $rejected
     * @return list<array<string, mixed>>
     */
    public function forCart(Tenant $tenant, array $variantIds, array $accepted = [], array $rejected = []): array
    {
        return $this->pickForCart($this->build($tenant, withBundles: false), $variantIds, $accepted, $rejected);
    }

    /**
     * Perebutan slot untuk satu keranjang, di atas indeks yang SUDAH dirakit.
     *
     * Terpisah dari `forCart()` supaya pratinjau owner ([BL-092]) memakai kode
     * pemilihan yang sama persis dengan kasir, bukan tiruannya — pratinjau yang
     * menyimpang dari kenyataan lebih buruk daripada tidak ada pratinjau.
     *
     * Batasnya adalah batas TAWARAN: yang sudah diterima dan ditolak ikut
     * memakan jatah. Cerminan `remainingSlots` di `useUpsell.js`.
     *
     * @param  array{by_variant: array<int, list<array<string, mixed>>>, cart_level: list<array<string, mixed>>, max_per_transaction: int, mandatory: bool, generated_at: string}  $index
     * @param  list<int>  $variantIds
     * @param  list<array{type: string, trigger_variant_id?: ?int, suggested_variant_id?: ?int, suggested_modifier_id?: ?int}>  $accepted
     * @param  list<array{type: string, trigger_variant_id?: ?int, suggested_variant_id?: ?int, suggested_modifier_id?: ?int}>  $rejected
     * @return list<array<string, mixed>>
     */
    public function pickForCart(array $index, array $variantIds, array $accepted = [], array $rejected = []): array
    {
        $answered = $this->answeredKeys($this->stillInCart($accepted, $variantIds), $rejected);
        $remainingSlots = max(0, $index['max_per_transaction'] - count($answered));

        return array_slice($this->rankForCart($index, $variantIds, $accepted, $rejected), 0, $remainingSlots);
    }

    /**
     * Seluruh kandidat keranjang itu, terurut skor — TERMASUK yang kalah slot.
     *
     * Kasir tidak pernah melihat ekornya; pratinjau owner justru hidup dari
     * ekor itu, karena pertanyaannya persis "apa yang tidak muncul gara-gara
     * batas 3 ini?" ([BL-092]).
     *
     * @param  array{by_variant: array<int, list<array<string, mixed>>>, cart_level: list<array<string, mixed>>, max_per_transaction: int, mandatory: bool, generated_at: string}  $index
     * @param  list<int>  $variantIds
     * @param  list<array{type: string, trigger_variant_id?: ?int, suggested_variant_id?: ?int, suggested_modifier_id?: ?int}>  $accepted
     * @param  list<array{type: string, trigger_variant_id?: ?int, suggested_variant_id?: ?int, suggested_modifier_id?: ?int}>  $rejected
     * @return list<array<string, mixed>>
     */
    public function rankForCart(array $index, array $variantIds, array $accepted = [], array $rejected = []): array
    {
        $accepted = $this->stillInCart($accepted, $variantIds);
        $answered = $this->answeredKeys($accepted, $rejected);
        $picked = [];

        foreach ($this->triggerVariantIds($variantIds, $accepted) as $variantId) {
            foreach ($index['by_variant'][$variantId] ?? [] as $suggestion) {
                $picked[$suggestion['key']] = $suggestion;
            }
        }

        if ($variantIds !== []) {
            foreach ($index['cart_level'] as $suggestion) {
                $picked[$suggestion['key']] = $suggestion;
            }
        }

        // Menyarankan apa yang sudah ada di keranjang membuat saran terlihat
        // asal-asalan — dan pada naik ukuran, menyarankan varian yang justru
        // jadi pemicunya sendiri.
        $picked = array_filter(
            $picked,
            fn (array $suggestion) => ! in_array($suggestion['suggested_variant_id'], $variantIds, true)
                && ! isset($answered[$suggestion['key']])
                && $this->canTouchTriggerLine($suggestion, $variantIds),
        );

        $picked = array_values($picked);

        usort($picked, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return $this->onePerSuggestedVariant($picked);
    }

    /**
     * Varian yang boleh MEMICU saran: hanya yang dipilih pelanggan sendiri,
     * ditambah varian ASAL naik ukuran — barisnya tetap pesanan pelanggan.
     *
     * Cerminan `triggerVariantIds` di `useUpsell.js`, dan harus tetap jadi
     * cerminannya; `UpsellChainLimitTest` menjalankan skenario yang sama di
     * keduanya ([BL-114]).
     *
     * @param  list<int>  $variantIds
     * @param  list<array<string, mixed>>  $accepted
     * @return list<int>
     */
    private function triggerVariantIds(array $variantIds, array $accepted): array
    {
        $fromUpsell = array_filter(array_column($accepted, 'suggested_variant_id'));
        $upsizedFrom = array_filter(array_column(
            array_filter($accepted, fn (array $entry) => $entry['type'] === UpsellEvent::TYPE_UPSIZE),
            'trigger_variant_id',
        ));

        return array_values(array_unique([...$upsizedFrom, ...array_diff($variantIds, $fromUpsell)]));
    }

    /**
     * Penerimaan yang jejaknya sudah hilang dari keranjang dianggap tidak
     * pernah terjadi: jatahnya kembali dan ia tidak lagi menentukan pemicu.
     *
     * Kasir menariknya lewat `isApplied` ([BL-092]). Tanpa padanannya di sini,
     * Double yang sudah dihapus pelanggan tetap membuat Single memicu saran.
     * Add-on hanya diperiksa barisnya, karena request tidak memuat modifier.
     *
     * @param  list<array<string, mixed>>  $accepted
     * @param  list<int>  $variantIds
     * @return list<array<string, mixed>>
     */
    private function stillInCart(array $accepted, array $variantIds): array
    {
        return array_values(array_filter($accepted, fn (array $entry) => in_array(
            $entry[$entry['type'] === UpsellEvent::TYPE_ATTACH ? 'trigger_variant_id' : 'suggested_variant_id'] ?? null,
            $variantIds,
            true,
        )));
    }

    /**
     * Kunci saran yang sudah dijawab. Berupa himpunan, jadi jawaban yang
     * terkirim dua kali tetap memakan satu jatah.
     *
     * @param  list<array<string, mixed>>  $accepted
     * @param  list<array<string, mixed>>  $rejected
     * @return array<string, true>
     */
    private function answeredKeys(array $accepted, array $rejected): array
    {
        $keys = [];

        foreach ([...$accepted, ...$rejected] as $entry) {
            $keys[Suggestion::keyFor(
                $entry['type'],
                $entry['trigger_variant_id'] ?? null,
                $entry['suggested_variant_id'] ?? null,
                $entry['suggested_modifier_id'] ?? null,
            )] = true;
        }

        return $keys;
    }

    /**
     * Add-on dan naik ukuran menyentuh baris pemicunya, dan paket butuh barang
     * pemicunya ada di keranjang. Jadi pemicu warisan naik ukuran — yang
     * barisnya sudah tidak ada — tidak bisa menawarkannya.
     *
     * @param  array<string, mixed>  $suggestion
     * @param  list<int>  $variantIds
     */
    private function canTouchTriggerLine(array $suggestion, array $variantIds): bool
    {
        return ! in_array($suggestion['type'], [UpsellEvent::TYPE_ATTACH, UpsellEvent::TYPE_UPSIZE, UpsellEvent::TYPE_BUNDLE], true)
            || in_array($suggestion['trigger_variant_id'], $variantIds, true);
    }

    /**
     * Dedup KEDUA: satu varian hanya boleh diusulkan satu kali ([BL-101]).
     *
     * Dedup pertama memakai `Suggestion::key()`, dan kunci itu memuat JENIS
     * sarannya — jadi dua strategi yang kebetulan menunjuk varian yang sama
     * menghasilkan dua kunci berbeda dan lolos berdua. Owner yang menulis
     * aturan "dorong Espresso Double" melihatnya persis begitu: satu barang,
     * dua lencana, dua slot kasir terpakai dari tiga yang ada.
     *
     * `key()` sengaja TIDAK disentuh. Ia juga dipakai client untuk mengingat
     * saran mana yang sudah ditutup kasir, dan checkout untuk mencocokkan
     * event ke sarannya — menyamakan kunci dua saran berbeda akan membuat
     * laporan kehilangan kemampuan memisahkan `attach` dari `upsize`.
     *
     * Dijalankan SESUDAH pengurutan skor, jadi yang bertahan otomatis yang
     * paling mendesak; aturan manual menang karena lantai skornya sendiri.
     *
     * Saran ber-modifier (`attach`) dilewati, bukan digabung: `suggested_variant_id`-nya
     * null, dan menyaring null sebagai satu nilai akan membuang dua add-on
     * BERBEDA pada produk yang sama — dua tindakan yang sungguh berbeda.
     *
     * @param  list<array<string, mixed>>  $suggestions
     * @return list<array<string, mixed>>
     */
    private function onePerSuggestedVariant(array $suggestions): array
    {
        $seen = [];
        $kept = [];

        foreach ($suggestions as $suggestion) {
            $variantId = $suggestion['suggested_variant_id'] ?? null;

            if ($variantId === null) {
                // Kartu paket mewakili SEMUA barang di pilihannya ([BL-103]).
                foreach ($suggestion['options'] ?? [] as $option) {
                    $seen[$option['variant_id']] = true;
                }

                $kept[] = $suggestion;

                continue;
            }

            if (isset($seen[$variantId])) {
                continue;
            }

            $seen[$variantId] = true;
            $kept[] = $suggestion;
        }

        return $kept;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Collection<int, \App\Models\ProductVariant>  $sellable
     * @return array<int, list<Suggestion>>
     */
    private function triggeredSuggestions(Tenant $tenant, $sellable, bool $withBundles): array
    {
        $merged = [];

        $strategies = array_filter([
            'attach' => $this->attachModifier,
            'upsize' => $this->upsizeVariant,
            // Aturan manual masuk sebagai strategi keempat, bukan sebagai
            // cabang tersendiri di atas hasil mesin ([BL-074]). Yang membuatnya
            // menang bukan tempatnya di daftar ini, melainkan lantai skornya —
            // lihat ManualRuleStrategy.
            'manual' => $this->manualRule,
            'bundle' => $this->bundle,
        ], fn (string $type) => $this->enabled($tenant, $type)
            && ($withBundles || $type !== UpsellEvent::TYPE_BUNDLE), ARRAY_FILTER_USE_KEY);

        foreach ($strategies as $strategy) {
            foreach ($strategy->suggestFor($tenant, $sellable) as $variantId => $suggestions) {
                $merged[$variantId] = array_merge($merged[$variantId] ?? [], $suggestions);
            }
        }

        return $merged;
    }

    /**
     * Saran yang tidak butuh pemicu, dari kedua sumbernya.
     *
     * Urutannya di sini tidak menentukan apa pun — client menyortir ulang
     * berdasarkan skor, dan itulah tempat aturan manual memenangkan slotnya.
     *
     * @return list<Suggestion>
     */
    private function cartLevelSuggestions(Tenant $tenant): array
    {
        return array_merge(
            $this->enabled($tenant, 'pressed_stock') ? $this->pressedStock->suggest($tenant) : [],
            $this->enabled($tenant, 'manual') ? $this->manualRule->suggest($tenant) : [],
        );
    }

    /**
     * Apakah satu jenis saran masih boleh dihasilkan untuk tenant ini.
     *
     * Dua lapisan, dan urutannya menentukan artinya ([BL-099]):
     * `config/upsell.php` adalah saklar darurat GLOBAL milik pemilik SaaS,
     * dan ia menang. Saklar per-tenant hanya boleh mematikan yang masih hidup
     * secara global — tidak pernah sebaliknya. Kalau owner bisa menghidupkan
     * kembali jenis yang dimatikan pemilik SaaS, saklar daruratnya bukan
     * saklar darurat.
     */
    private function enabled(Tenant $tenant, string $type): bool
    {
        return (bool) config("upsell.types.{$type}", true)
            && $tenant->upsellTypeEnabled($type);
    }

    /**
     * @return array{by_variant: array<int, list<array<string, mixed>>>, cart_level: list<array<string, mixed>>, max_per_transaction: int, mandatory: bool, generated_at: string}
     */
    private function emptyIndex(int $maxPerTransaction): array
    {
        return [
            'by_variant' => [],
            'cart_level' => [],
            'max_per_transaction' => $maxPerTransaction,
            // Tanpa saran, tidak ada yang bisa ditahan.
            'mandatory' => false,
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
