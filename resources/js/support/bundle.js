/**
 * Paket bundling di layar kasir ([BL-103]).
 *
 * `allocateBundles()` mencerminkan `App\Services\Bundle\BundleAllocator` dan
 * HARUS tetap menjawab hal yang sama: layar ini yang mengutip, server yang
 * menagih — dan saat perangkat offline, layar inilah yang sudah menerima
 * uangnya. `BundleAllocatorTest` menjalankan skenario yang sama di keduanya.
 */

/**
 * @param {Array<{variant_id: number, qty: number, own_price: number|null}>} lines
 *   `own_price` null berarti baris itu tidak boleh dipotong paket (harga
 *   khusus), tapi tetap boleh memicu
 * @param {Array<{rule_id: number, trigger_variant_id: number, partner_variant_id: number, price: number}>} offers
 * @returns {Array<Array<{qty: number, offer: object|null, trigger_line: number|null}>>}
 *   pecahan tiap baris, dalam urutan `lines`
 */
export function allocateBundles(lines, offers) {
    const free = lines.map((line) => line.qty);
    const taken = lines.map(() => new Map());

    for (const offer of rankOffers(lines, offers)) {
        lines.forEach((line, partner) => {
            if (
                line.variant_id !== offer.partner_variant_id
                || line.own_price === null
                || line.own_price <= offer.price
            ) {
                return;
            }

            lines.forEach((candidate, trigger) => {
                if (candidate.variant_id !== offer.trigger_variant_id) return;

                const pairs = Math.min(free[partner], free[trigger]);

                if (pairs < 1) return;

                free[partner] -= pairs;
                free[trigger] -= pairs;

                if (!taken[partner].has(offer.rule_id)) {
                    taken[partner].set(offer.rule_id, { qty: 0, offer, trigger_line: trigger });
                }

                taken[partner].get(offer.rule_id).qty += pairs;
            });
        });
    }

    return lines.map((line, index) => {
        const pieces = [...taken[index].values()];
        const rest = line.qty - pieces.reduce((sum, piece) => sum + piece.qty, 0);

        return rest > 0 ? [...pieces, { qty: rest, offer: null, trigger_line: null }] : pieces;
    });
}

/** Paket yang benar-benar menghemat di keranjang ini, terbesar lebih dulu. */
function rankOffers(lines, offers) {
    const ownPrices = new Map();

    for (const line of lines) {
        if (line.own_price !== null && !ownPrices.has(line.variant_id)) {
            ownPrices.set(line.variant_id, line.own_price);
        }
    }

    const saving = (offer) => (ownPrices.get(offer.partner_variant_id) ?? 0) - offer.price;

    return offers
        .filter((offer) => saving(offer) > 0)
        .sort((a, b) => saving(b) - saving(a) || a.rule_id - b.rule_id);
}

/** Baris keranjang POS dalam bentuk yang dibaca alokator. */
export function toAllocatorLines(cart) {
    return cart.map((line) => ({
        variant_id: line.variant_id,
        qty: line.qty,
        own_price: line.override_unit_price ? null : Number(line.unit_price),
    }));
}

/** Potongan paket pada satu baris, dari pecahannya. */
export function bundleSaving(line, pieces) {
    return (pieces ?? []).reduce(
        (sum, piece) => (piece.offer ? sum + (Number(line.unit_price) - piece.offer.price) * piece.qty : sum),
        0,
    );
}

/**
 * Berapa unit sebuah varian yang belum ikut paket mana pun, sebagai pemicu
 * maupun pasangan.
 */
export function freeUnits(cart, allocation, variantId) {
    let free = 0;

    cart.forEach((line, index) => {
        if (line.variant_id === variantId) free += line.qty;

        for (const piece of allocation[index] ?? []) {
            if (!piece.offer) continue;
            if (line.variant_id === variantId) free -= piece.qty;
            if (piece.offer.trigger_variant_id === variantId) free -= piece.qty;
        }
    });

    return free;
}

/**
 * Yang perlu dibaca kasir di tiap baris: paket mana yang dipakai, kenapa sisanya
 * harga normal, dan kapan stok pasangannya yang membatasi.
 *
 * Tanpa kalimat ini, satu Teh Manis yang murah di sebelah dua yang normal
 * terbaca sebagai kesalahan sistem.
 *
 * @param {object} options
 * @param {(variantId: number) => number} options.getVariantStock
 * @param {boolean} options.stockIsEstimate stok berasal dari snapshot offline
 * @returns {Array<Array<{tone: 'applied'|'info'|'warning', text: string}>>}
 */
export function bundleNotes(cart, allocation, offers, { getVariantStock, stockIsEstimate = false }) {
    const qtyOf = (variantId) => cart.reduce(
        (sum, line) => (line.variant_id === variantId ? sum + line.qty : sum),
        0,
    );

    return cart.map((line, index) => {
        const notes = [];
        const pieces = allocation[index] ?? [];

        for (const piece of pieces) {
            if (!piece.offer) continue;

            const saving = (Number(line.unit_price) - piece.offer.price) * piece.qty;

            notes.push({
                tone: 'applied',
                text: `${piece.offer.label}${line.qty > piece.qty ? ` (${piece.qty} dari ${line.qty})` : ''}, hemat ${rupiah(saving)}`,
            });
        }

        const rest = pieces.find((piece) => !piece.offer)?.qty ?? 0;
        const related = offers.filter((offer) =>
            offer.partner_variant_id === line.variant_id && qtyOf(offer.trigger_variant_id) > 0
        );

        if (rest > 0 && related.length > 0 && !line.override_unit_price) {
            const ownWins = related.every((offer) => Number(line.unit_price) <= offer.price);

            notes.push({
                tone: 'info',
                text: ownWins
                    ? 'Paket tidak dipakai: harga barang ini sendiri sudah sama murah atau lebih murah.'
                    : `${rest} harga normal: satu ${related[0].trigger_name} hanya untuk satu paket.`,
            });
        }

        // Pada baris PEMICU: kasir yang menjual tiga nasi perlu tahu kenapa
        // hanya satu pasang yang bisa dipotong.
        const isFirstOfVariant = cart.findIndex((other) => other.variant_id === line.variant_id) === index;

        if (isFirstOfVariant) {
            for (const offer of offers) {
                if (offer.trigger_variant_id !== line.variant_id || qtyOf(offer.partner_variant_id) === 0) continue;

                const stock = getVariantStock(offer.partner_variant_id);

                if (stock > 0 && stock < qtyOf(line.variant_id)) {
                    notes.push({
                        tone: 'warning',
                        text: `Stok ${offer.partner_name} tinggal ${stock}, potongan paket hanya untuk ${stock} pasang`
                            + (stockIsEstimate ? ' (stok perkiraan).' : '.'),
                    });
                }
            }
        }

        return notes;
    });
}

/**
 * Snapshot offline yang hari usahanya sudah lewat ([BL-103] K3).
 *
 * Diskon dan paket boleh berakhir tiap malam, dan perangkat yang putus tidak
 * bisa tahu mana yang masih berlaku. Jadi sesudah batas itu harganya kembali ke
 * katalog. Snapshot lama tanpa `valid_until` dianggap sudah lewat: umurnya tidak
 * bisa dibuktikan.
 */
export function pricesExpired(validUntil, now = Date.now()) {
    const limit = Date.parse(validUntil ?? '');

    return Number.isNaN(limit) || now > limit;
}

/** Katalog yang sama tanpa satu pun potongan. */
export function withoutDiscounts(products) {
    return products.map((product) => ({
        ...product,
        variants: (product.variants ?? []).map((variant) => ({
            ...variant,
            effective_price: Number(variant.price),
            discount_amount: 0,
            discount_reason: null,
            discount_rule_id: null,
        })),
    }));
}

/**
 * Indeks saran tanpa paket dan tanpa harga berdiskon, supaya kartunya tidak
 * mengutip potongan yang tidak lagi ditagih.
 */
export function upsellWithoutDiscounts(index) {
    if (!index) return index;

    const clean = (suggestions) => (suggestions ?? [])
        .filter((suggestion) => suggestion.type !== 'bundle')
        // Angka kartu naik ukuran adalah selisih dua harga berdiskon, jadi tidak
        // bisa dipulihkan dari satu harga katalog.
        .filter((suggestion) => !(suggestion.type === 'upsize' && suggestion.discounted))
        .map((suggestion) => (suggestion.discounted
            ? {
                ...suggestion,
                discounted: false,
                suggested_variant_price: suggestion.suggested_variant_regular_price,
                extra_amount: suggestion.suggested_variant_regular_price,
            }
            : suggestion));

    return {
        ...index,
        cart_level: clean(index.cart_level),
        by_variant: Object.fromEntries(
            Object.entries(index.by_variant ?? {}).map(([variantId, list]) => [variantId, clean(list)]),
        ),
    };
}

const rupiah = (value) => 'Rp ' + Number(value).toLocaleString('id-ID');
