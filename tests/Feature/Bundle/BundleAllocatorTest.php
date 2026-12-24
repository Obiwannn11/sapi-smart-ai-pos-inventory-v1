<?php

use App\Services\Bundle\BundleAllocator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Jalankan potongan skrip terhadap `resources/js/support/bundle.js` sungguhan.
 * Di dalamnya tersedia `bundle` (modulnya) dan `input`.
 */
function runBundleScript(string $body, mixed $input = null): mixed
{
    try {
        $hasNode = Process::run(['node', '--version'])->successful();
    } catch (Throwable) {
        $hasNode = false;
    }

    if (! $hasNode) {
        test()->markTestSkipped('node tidak tersedia, kode paket di layar kasir tidak bisa dijalankan.');
    }

    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bundle-'.Str::random(8);
    File::ensureDirectoryExists($dir);
    File::copy(resource_path('js/support/bundle.js'), $dir.DIRECTORY_SEPARATOR.'bundle.mjs');
    File::put($dir.DIRECTORY_SEPARATOR.'run.mjs', <<<'JS'
        import { readFileSync } from 'node:fs';
        import * as bundle from './bundle.mjs';

        const input = JSON.parse(readFileSync(0, 'utf8'));

        JS.$body);

    try {
        $result = Process::input(json_encode($input))->run(['node', $dir.DIRECTORY_SEPARATOR.'run.mjs']);
    } finally {
        File::deleteDirectory($dir);
    }

    expect($result->successful())->toBeTrue($result->errorOutput());

    return json_decode($result->output(), true);
}

/**
 * Pemasangan paket ([BL-103]). Layar kasir mengutip lewat
 * `resources/js/support/bundle.js`, server menagih lewat `BundleAllocator`;
 * tiap skenario dijalankan di keduanya dan jawabannya harus sama.
 *
 * @param  list<array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}>  $scenarios
 * @return list<list<list<array{0: int, 1: ?int, 2: ?int}>>> per skenario, per baris: [qty, rule_id, baris pemicu]
 */
function allocateOnBothSides(array $scenarios): array
{
    $brief = fn (array $lines) => array_map(fn (array $pieces) => array_map(
        fn (array $piece) => [$piece['qty'], $piece['offer']['rule_id'] ?? null, $piece['trigger_line']],
        $pieces,
    ), $lines);

    $php = array_map(fn (array $scenario) => $brief(app(BundleAllocator::class)->allocate(...$scenario)), $scenarios);

    $js = runBundleScript(<<<'JS'
        const answers = input.map(([lines, offers]) =>
            bundle.allocateBundles(lines, offers).map((pieces) =>
                pieces.map((piece) => [piece.qty, piece.offer?.rule_id ?? null, piece.trigger_line])));

        process.stdout.write(JSON.stringify(answers));
        JS, $scenarios);

    expect($js)->toBe($php, 'Layar kasir dan server memasangkan paket secara berbeda.');

    return $php;
}

/** @return array{variant_id: int, qty: int, own_price: ?int} */
function bundleLine(int $variantId, int $qty, ?int $ownPrice): array
{
    return ['variant_id' => $variantId, 'qty' => $qty, 'own_price' => $ownPrice];
}

/** @return array{rule_id: int, trigger_variant_id: int, partner_variant_id: int, price: int} */
function bundleOffer(int $ruleId, int $trigger, int $partner, int $price): array
{
    return ['rule_id' => $ruleId, 'trigger_variant_id' => $trigger, 'partner_variant_id' => $partner, 'price' => $price];
}

test('paket hanya memotong pasangan yang lengkap', function () {
    $offer = [bundleOffer(1, 10, 20, 5000)];

    expect(allocateOnBothSides([
        // Nasi x1 + Teh x3: satu Teh dipotong, dua harga normal.
        [[bundleLine(10, 1, 20000), bundleLine(20, 3, 8000)], $offer],
        // Pemicu boleh berada sesudah pasangannya.
        [[bundleLine(20, 1, 8000), bundleLine(10, 1, 20000)], $offer],
        // Tanpa pemicu tidak ada potongan.
        [[bundleLine(20, 2, 8000)], $offer],
        // Harga khusus tidak ditimpa paket, tapi barangnya tetap memicu.
        [[bundleLine(10, 1, null), bundleLine(20, 1, null), bundleLine(20, 1, 8000)], $offer],
        // Dua baris pemicu untuk satu baris pasangan tetap satu pecahan.
        [[bundleLine(10, 1, 20000), bundleLine(10, 1, 20000), bundleLine(20, 3, 8000)], $offer],
    ]))->toBe([
        [[[1, null, null]], [[1, 1, 0], [2, null, null]]],
        [[[1, 1, 1]], [[1, null, null]]],
        [[[2, null, null]]],
        [[[1, null, null]], [[1, null, null]], [[1, 1, 0]]],
        [[[1, null, null]], [[1, null, null]], [[2, 1, 0], [1, null, null]]],
    ]);
});

test('paket yang bersaing dimenangkan penghematan terbesar, dan diskon sendiri menang bila sama', function () {
    expect(allocateOnBothSides([
        // Satu nasi, dua paket: jus hemat 4.000 mengalahkan teh hemat 3.000.
        [
            [bundleLine(10, 1, 20000), bundleLine(20, 1, 8000), bundleLine(30, 1, 12000)],
            [bundleOffer(1, 10, 20, 5000), bundleOffer(2, 10, 30, 8000)],
        ],
        // Diskon barangnya sendiri sudah sama murah.
        [[bundleLine(10, 1, 20000), bundleLine(20, 1, 5000)], [bundleOffer(1, 10, 20, 5000)]],
        // Paket dua arah tidak memotong kedua barangnya sekaligus.
        [
            [bundleLine(10, 1, 20000), bundleLine(20, 1, 8000)],
            [bundleOffer(1, 10, 20, 5000), bundleOffer(2, 20, 10, 15000)],
        ],
    ]))->toBe([
        [[[1, null, null]], [[1, null, null]], [[1, 2, 0]]],
        [[[1, null, null]], [[1, null, null]]],
        [[[1, 2, 1]], [[1, null, null]]],
    ]);
});

test('keranjang acak dipasangkan sama persis di layar kasir dan server', function () {
    mt_srand(103);
    $scenarios = [];

    for ($i = 0; $i < 300; $i++) {
        $prices = [1 => 20000, 2 => 8000, 3 => 12000, 4 => 9000];
        $lines = [];
        $offers = [];

        for ($n = mt_rand(1, 6); $n > 0; $n--) {
            $variant = mt_rand(1, 4);
            $lines[] = bundleLine($variant, mt_rand(1, 4), mt_rand(0, 6) === 0 ? null : $prices[$variant]);
        }

        for ($n = mt_rand(0, 5); $n > 0; $n--) {
            $trigger = mt_rand(1, 4);
            $offers[] = bundleOffer(count($offers) + 1, $trigger, $trigger % 4 + 1, mt_rand(6, 40) * 500);
        }

        $scenarios[] = [$lines, $offers];
    }

    foreach (allocateOnBothSides($scenarios) as $i => $answer) {
        foreach ($answer as $line => $pieces) {
            expect(array_sum(array_column($pieces, 0)))->toBe($scenarios[$i][0][$line]['qty']);
        }
    }
});

test('snapshot offline yang hari usahanya lewat kembali ke harga katalog', function () {
    $answer = runBundleScript(<<<'JS'
        const now = Date.parse('2026-12-24T23:00:00+08:00');
        const products = [{ id: 1, variants: [{ id: 5, price: '8000.00', effective_price: 6000, discount_rule_id: 3 }] }];
        const index = {
            cart_level: [],
            by_variant: { 10: [
                { type: 'bundle', key: 'a' },
                { type: 'upsize', key: 'b', discounted: true },
                { type: 'attach', key: 'c', discounted: true, suggested_variant_price: 6000, suggested_variant_regular_price: 8000, extra_amount: 6000 },
                { type: 'attach', key: 'd', discounted: false, extra_amount: 4000 },
            ] },
        };

        process.stdout.write(JSON.stringify({
            sameDay: bundle.pricesExpired('2026-12-24T23:59:59+08:00', now),
            nextDay: bundle.pricesExpired('2026-12-23T23:59:59+08:00', now),
            unknown: bundle.pricesExpired(undefined, now),
            variant: bundle.withoutDiscounts(products)[0].variants[0],
            cards: bundle.upsellWithoutDiscounts(index).by_variant[10].map((card) => [card.key, card.extra_amount]),
        }));
        JS);

    expect($answer['sameDay'])->toBeFalse()
        ->and($answer['nextDay'])->toBeTrue()
        ->and($answer['unknown'])->toBeTrue()
        ->and($answer['variant'])->toMatchArray(['effective_price' => 8000, 'discount_amount' => 0, 'discount_rule_id' => null])
        ->and($answer['cards'])->toBe([['c', 8000], ['d', 4000]]);
});

test('kasir membaca kenapa sebagian unit tidak ikut paket', function () {
    $notes = runBundleScript(<<<'JS'
        const cart = [
            { variant_id: 10, qty: 3, unit_price: 20000 },
            { variant_id: 20, qty: 1, unit_price: 8000 },
        ];
        const offers = [{ rule_id: 1, trigger_variant_id: 10, partner_variant_id: 20, price: 5000, label: 'Paket Nasi + Teh', trigger_name: 'Nasi', partner_name: 'Teh' }];
        const read = (lines, stock) => bundle.bundleNotes(lines, bundle.allocateBundles(bundle.toAllocatorLines(lines), offers), offers, { getVariantStock: () => stock, stockIsEstimate: true })
            .map((notes) => notes.map((note) => note.text));

        process.stdout.write(JSON.stringify([
            read(cart, 1),
            read([{ ...cart[0], qty: 1 }, { ...cart[1], qty: 3 }], 50),
        ]));
        JS);

    expect($notes)->toBe([
        [['Stok Teh tinggal 1, potongan paket hanya untuk 1 pasang (stok perkiraan).'], ['Paket Nasi + Teh, hemat Rp 3.000']],
        [[], ['Paket Nasi + Teh (1 dari 3), hemat Rp 3.000', '2 harga normal: satu Nasi hanya untuk satu paket.']],
    ]);
});
