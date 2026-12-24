<?php

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Models\UpsellRule;
use App\Models\User;
use App\Services\Upsell\Suggestion;
use App\Services\Upsell\UpsellIndexBuilder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * Saran jual tidak boleh beranak-pinak, dan batasnya adalah batas TAWARAN.
 *
 * Ditemukan pemilik saat mencoba sebagai kasir: Espresso Single menawarkan
 * Croissant, Croissant yang diterima menawarkan Cookie, Cookie menawarkan Jus —
 * dan Double hasil naik ukuran menawarkan Triple. Dengan `max_per_transaction`
 * 3, satu pelanggan bisa menerima enam tawaran, karena batasnya hanya memotong
 * saran yang sedang MENUNGGU; yang sudah dijawab keluar dari daftar dan
 * slotnya langsung terisi lagi.
 *
 * Kasir memilih di `resources/js/composables/useUpsell.js`, self-order di
 * `UpsellIndexBuilder::pickForCart()` ([BL-114]). Tiap skenario dijalankan di
 * keduanya — composable-nya sungguhan lewat node — dan hasilnya harus sama,
 * supaya dua salinan aturan ini tidak menyimpang diam-diam.
 */
const SINGLE = 1;
const DOUBLE = 2;
const TRIPLE = 3;
const CROISSANT = 10;
const COOKIE = 11;
const BAGEL = 20;
const JUICE = 21;
const CAKE = 22;

/**
 * @return array<string, mixed>
 */
function chainSuggestion(string $type, int $trigger, int $target, int $score): array
{
    return [
        'key' => Suggestion::keyFor($type, $trigger, $target),
        'type' => $type,
        'score' => $score,
        'label' => "Varian {$target}",
        'trigger_variant_id' => $trigger,
        'suggested_variant_id' => $target,
        'suggested_modifier_id' => null,
        'extra_amount' => 0,
    ];
}

/**
 * Jalankan skenario yang sama di server, dari sudut klien self-order: tiap
 * langkah mengubah keranjang dan daftar jawaban, lalu saran diminta ulang.
 *
 * `accepted` sengaja tidak dibersihkan saat barangnya dihapus — klien yang lupa
 * melakukannya tetap harus mendapat hasil yang sama dengan kasir.
 *
 * @param  array<string, mixed>  $index
 * @param  list<int>  $cart
 * @param  list<array<string, string|int>>  $steps
 * @return list<list<string>>
 */
function runServerUpsellScenario(array $index, array $cart, array $steps): array
{
    $builder = (new ReflectionClass(UpsellIndexBuilder::class))->newInstanceWithoutConstructor();
    $byKey = collect($index['by_variant'])->flatten(1)->keyBy('key');
    $accepted = [];
    $rejected = [];

    $pending = function () use ($builder, $index, &$cart, &$accepted, &$rejected): array {
        return array_column(
            $builder->pickForCart($index, array_values($cart), array_values($accepted), $rejected),
            'key',
        );
    };

    $snapshots = [$pending()];

    foreach ($steps as $step) {
        $action = array_key_first($step);
        $suggestion = $byKey[$step[$action]] ?? null;

        if ($action === 'remove') {
            $cart = array_diff($cart, [$step[$action]]);
        } elseif ($action === 'reject') {
            $rejected[] = $suggestion;
        } elseif ($action === 'accept') {
            $accepted[$suggestion['key']] = $suggestion;
            $cart = $suggestion['type'] === 'upsize'
                ? array_map(fn (int $id) => $id === $suggestion['trigger_variant_id'] ? $suggestion['suggested_variant_id'] : $id, $cart)
                : [...$cart, $suggestion['suggested_variant_id']];
        } else {
            unset($accepted[$suggestion['key']]);
            $cart = $suggestion['type'] === 'upsize'
                ? array_map(fn (int $id) => $id === $suggestion['suggested_variant_id'] ? $suggestion['trigger_variant_id'] : $id, $cart)
                : array_diff($cart, [$suggestion['suggested_variant_id']]);
        }

        $snapshots[] = $pending();
    }

    return $snapshots;
}

/**
 * Jalankan satu skenario keranjang di composable kasir DAN di server, lalu
 * pastikan keduanya menawarkan hal yang sama di setiap langkah.
 *
 * @param  array<int, list<array<string, mixed>>>  $byVariant
 * @param  list<int>  $cart
 * @param  list<array{accept?: string, reject?: string, retract?: string, remove?: int}>  $steps
 * @return list<list<string>> kunci saran yang menunggu: sebelum langkah pertama, lalu sesudah tiap langkah
 */
function runUpsellScenario(array $byVariant, array $cart, array $steps, int $max = 3): array
{
    try {
        $hasNode = Process::run(['node', '--version'])->successful();
    } catch (Throwable) {
        $hasNode = false;
    }

    if (! $hasNode) {
        test()->markTestSkipped('node tidak tersedia, composable kasir tidak bisa dijalankan.');
    }

    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'upsell-chain-'.Str::random(8);
    File::ensureDirectoryExists($dir);

    $script = $dir.DIRECTORY_SEPARATOR.'run.mjs';
    File::put($script, <<<'JS'
        import { readFileSync, writeFileSync } from 'node:fs';
        import { pathToFileURL } from 'node:url';

        const vueUrl = pathToFileURL(process.env.VUE_ENTRY).href;
        const copy = process.env.COMPOSABLE_COPY;
        writeFileSync(copy, readFileSync(process.env.COMPOSABLE, 'utf8').replace("from 'vue'", `from '${vueUrl}'`));

        const { ref, nextTick } = await import(vueUrl);
        const { useUpsell } = await import(pathToFileURL(copy).href);

        const scenario = JSON.parse(readFileSync(0, 'utf8'));
        const cart = ref(scenario.cart.map((variant_id) => ({ variant_id, qty: 1, modifiers: [] })));

        const upsell = useUpsell(ref(scenario.index), cart, {
            getVariantStock: () => 99,
            getCartQtyForVariant: (id) => cart.value
                .filter((line) => line.variant_id === id)
                .reduce((sum, line) => sum + line.qty, 0),
            isApplied: (entry) => cart.value.some((line) => line.variant_id === entry.suggested_variant_id),
        });

        const pending = () => upsell.suggestions.value.map((suggestion) => suggestion.key);
        const snapshots = [pending()];

        // Menyentuh keranjang seperti `applyUpsell`/`undoUpsell` di POS.vue.
        for (const step of scenario.steps) {
            const [action, key] = Object.entries(step)[0];

            if (action === 'remove') {
                cart.value.splice(cart.value.findIndex((line) => line.variant_id === key), 1);
                await nextTick();
                snapshots.push(pending());
                continue;
            }

            const source = action === 'retract' ? upsell.accepted.value : upsell.suggestions.value;
            const suggestion = source.find((item) => item.key === key);

            if (!suggestion) throw new Error(`${action} ${key}: saran itu tidak sedang tersedia`);

            if (action === 'accept') {
                if (suggestion.type === 'upsize') {
                    cart.value.find((line) => line.variant_id === suggestion.trigger_variant_id).variant_id = suggestion.suggested_variant_id;
                    upsell.accept(suggestion, 0, { variant_id: suggestion.trigger_variant_id });
                } else {
                    cart.value.push({ variant_id: suggestion.suggested_variant_id, qty: 1, modifiers: [] });
                    upsell.accept(suggestion, 0);
                }
            } else if (action === 'reject') {
                upsell.reject(suggestion);
            } else {
                const index = cart.value.findIndex((line) => line.variant_id === suggestion.suggested_variant_id);

                if (suggestion.type === 'upsize') {
                    cart.value[index].variant_id = suggestion.restore.variant_id;
                } else {
                    cart.value.splice(index, 1);
                }

                upsell.retract(suggestion);
            }

            await nextTick();
            snapshots.push(pending());
        }

        process.stdout.write(JSON.stringify(snapshots));
        JS);

    try {
        $result = Process::env([
            'VUE_ENTRY' => base_path('node_modules/vue/index.mjs'),
            'COMPOSABLE' => resource_path('js/composables/useUpsell.js'),
            'COMPOSABLE_COPY' => $dir.DIRECTORY_SEPARATOR.'useUpsell.mjs',
        ])->input(json_encode([
            'index' => [
                'max_per_transaction' => $max,
                'mandatory' => false,
                'cart_level' => [],
                'by_variant' => (object) $byVariant,
            ],
            'cart' => $cart,
            'steps' => $steps,
        ]))->run(['node', $script]);
    } finally {
        File::deleteDirectory($dir);
    }

    expect($result->successful())->toBeTrue($result->errorOutput());

    $snapshots = json_decode($result->output(), true);

    expect(runServerUpsellScenario([
        'max_per_transaction' => $max,
        'cart_level' => [],
        'by_variant' => $byVariant,
    ], $cart, $steps))->toBe($snapshots, 'Server dan composable kasir menawarkan hal yang berbeda.');

    return $snapshots;
}

test('barang yang masuk dari saran tidak memicu saran baru', function () {
    $snapshots = runUpsellScenario([
        SINGLE => [
            chainSuggestion('manual', SINGLE, CROISSANT, 60),
            chainSuggestion('upsize', SINGLE, DOUBLE, 40),
        ],
        CROISSANT => [chainSuggestion('manual', CROISSANT, COOKIE, 60)],
    ], [SINGLE], [
        ['accept' => Suggestion::keyFor('manual', SINGLE, CROISSANT)],
    ]);

    // Croissant diterima dari Espresso. Yang tersisa hanya tawaran lain untuk
    // Espresso itu sendiri — bukan Cookie "karena ada Croissant".
    expect($snapshots[1])->toBe([Suggestion::keyFor('upsize', SINGLE, DOUBLE)]);
});

test('naik ukuran tidak memicu naik ukuran lagi dan tidak memutus tawaran lain untuk barang yang sama', function () {
    $snapshots = runUpsellScenario([
        SINGLE => [
            chainSuggestion('manual', SINGLE, CROISSANT, 60),
            chainSuggestion('upsize', SINGLE, DOUBLE, 40),
        ],
        DOUBLE => [chainSuggestion('upsize', DOUBLE, TRIPLE, 40)],
    ], [SINGLE], [
        ['accept' => Suggestion::keyFor('upsize', SINGLE, DOUBLE)],
    ]);

    // Double bukan pilihan pelanggan, jadi tidak menawarkan Triple. Tapi baris
    // itu tetap kopi pesanan pelanggan, jadi Croissant-nya tetap ditawarkan.
    expect($snapshots[1])->toBe([Suggestion::keyFor('manual', SINGLE, CROISSANT)]);
});

test('batas per transaksi menghitung tawaran yang sudah dijawab, bukan hanya yang menunggu', function () {
    $snapshots = runUpsellScenario([
        SINGLE => [
            chainSuggestion('manual', SINGLE, CROISSANT, 60),
            chainSuggestion('upsize', SINGLE, DOUBLE, 40),
        ],
        BAGEL => [
            chainSuggestion('manual', BAGEL, JUICE, 50),
            chainSuggestion('manual', BAGEL, CAKE, 30),
        ],
    ], [SINGLE, BAGEL], [
        ['reject' => Suggestion::keyFor('manual', SINGLE, CROISSANT)],
        ['accept' => Suggestion::keyFor('manual', BAGEL, JUICE)],
        ['reject' => Suggestion::keyFor('upsize', SINGLE, DOUBLE)],
    ]);

    expect($snapshots)->toBe([
        [
            Suggestion::keyFor('manual', SINGLE, CROISSANT),
            Suggestion::keyFor('manual', BAGEL, JUICE),
            Suggestion::keyFor('upsize', SINGLE, DOUBLE),
        ],
        // Yang ditolak tetap memakan jatah: Cake, kandidat keempat, tidak naik
        // menggantikannya.
        [
            Suggestion::keyFor('manual', BAGEL, JUICE),
            Suggestion::keyFor('upsize', SINGLE, DOUBLE),
        ],
        [Suggestion::keyFor('upsize', SINGLE, DOUBLE)],
        [],
    ]);
});

test('saran yang ditarik kembali mengembalikan jatahnya', function () {
    $croissant = Suggestion::keyFor('manual', SINGLE, CROISSANT);

    $snapshots = runUpsellScenario([
        SINGLE => [
            chainSuggestion('manual', SINGLE, CROISSANT, 60),
            chainSuggestion('upsize', SINGLE, DOUBLE, 40),
        ],
    ], [SINGLE], [
        ['accept' => $croissant],
        ['retract' => $croissant],
    ], max: 1);

    // Salah pencet bukan tawaran yang terjadi ([BL-092]); jatahnya kembali,
    // dan saran yang sama menunggu keputusan lagi.
    expect($snapshots)->toBe([[$croissant], [], [$croissant]]);
});

test('saran diterima yang barangnya dihapus dari keranjang tidak lagi menentukan apa pun', function () {
    $croissant = Suggestion::keyFor('manual', SINGLE, CROISSANT);
    $upsize = Suggestion::keyFor('upsize', SINGLE, DOUBLE);
    $juice = Suggestion::keyFor('manual', BAGEL, JUICE);

    $snapshots = runUpsellScenario([
        SINGLE => [
            chainSuggestion('manual', SINGLE, CROISSANT, 60),
            chainSuggestion('upsize', SINGLE, DOUBLE, 40),
        ],
        BAGEL => [chainSuggestion('manual', BAGEL, JUICE, 50)],
    ], [SINGLE, BAGEL], [
        ['accept' => $upsize],
        ['remove' => DOUBLE],
    ]);

    // Kopinya sudah tidak dipesan, jadi Croissant "untuk Espresso" ikut hilang.
    expect($snapshots)->toBe([
        [$croissant, $juice, $upsize],
        [$croissant, $juice],
        [$juice],
    ]);
});

// ── Kontrak POST /api/v1/upsell/suggestions ─────────────────────────────────

/**
 * Espresso → Croissant → Cookie sebagai aturan owner, siap diminta lewat API.
 *
 * @return array{espresso: int, croissant: int, cookie: int}
 */
function seedChainForApi(int $maxPerTransaction = 3): array
{
    config([
        'upsell.max_per_transaction' => $maxPerTransaction,
        // Varian yang belum pernah terjual terbaca sebagai stok mati, dan
        // sarannya mengaburkan rantai yang diuji di sini.
        'upsell.types.pressed_stock' => false,
    ]);

    $tenant = Tenant::factory()->create(['self_order_enabled' => true]);
    $ids = [];

    foreach (['espresso', 'croissant', 'cookie'] as $name) {
        $ids[$name] = ProductVariant::factory()->create([
            'product_id' => Product::factory()->create(['tenant_id' => $tenant->id])->id,
            'stock' => 50,
            'expiry_date' => null,
        ])->id;
    }

    foreach ([['espresso', 'croissant'], ['croissant', 'cookie']] as [$trigger, $suggested]) {
        UpsellRule::factory()->create([
            'tenant_id' => $tenant->id,
            'trigger_variant_id' => $ids[$trigger],
            'suggested_variant_id' => $ids[$suggested],
        ]);
    }

    Sanctum::actingAs(
        User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'cashier']),
        ['self-order:use'],
    );

    return $ids;
}

test('endpoint tidak menawarkan saran dari barang yang diterima lewat saran', function () {
    $ids = seedChainForApi();
    $cart = [$ids['espresso'], $ids['croissant']];

    // Klien lama tidak mengirim jawaban apa pun dan tetap mendapat perilaku lama.
    $legacy = $this->postJson('/api/v1/upsell/suggestions', ['variant_ids' => $cart])->assertOk();
    expect(array_column($legacy->json('suggestions'), 'suggested_variant_id'))->toBe([$ids['cookie']]);

    // Id berupa string harus dikenali sama seperti angka.
    $this->postJson('/api/v1/upsell/suggestions', [
        'variant_ids' => $cart,
        'accepted' => [[
            'type' => 'manual',
            'trigger_variant_id' => (string) $ids['espresso'],
            'suggested_variant_id' => (string) $ids['croissant'],
        ]],
    ])->assertOk()->assertJsonPath('suggestions', []);
});

test('endpoint tidak menawarkan ulang saran yang ditolak dan menghitungnya ke dalam batas', function () {
    $ids = seedChainForApi(maxPerTransaction: 1);

    $offered = $this->postJson('/api/v1/upsell/suggestions', [
        'variant_ids' => [$ids['espresso']],
    ])->assertOk()->assertJsonCount(1, 'suggestions')->json('suggestions.0');

    // Objek saran dari respons bisa dikirim balik apa adanya.
    $this->postJson('/api/v1/upsell/suggestions', [
        'variant_ids' => [$ids['espresso']],
        'rejected' => [$offered],
    ])->assertOk()->assertJsonPath('suggestions', []);

    config(['upsell.max_per_transaction' => 3]);

    $this->postJson('/api/v1/upsell/suggestions', [
        'variant_ids' => [$ids['espresso']],
        'rejected' => [$offered],
    ])->assertOk()->assertJsonPath('suggestions', []);
});

test('endpoint menolak jawaban dengan jenis saran yang tidak dikenal', function () {
    $ids = seedChainForApi();

    $this->postJson('/api/v1/upsell/suggestions', [
        'variant_ids' => [$ids['espresso']],
        'accepted' => [['type' => 'ngarang']],
    ])->assertUnprocessable()->assertJsonValidationErrors('accepted.0.type');
});
