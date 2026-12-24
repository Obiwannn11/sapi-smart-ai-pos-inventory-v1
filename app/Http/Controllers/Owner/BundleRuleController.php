<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBundleRuleRequest;
use App\Models\BundleRule;
use App\Models\Product;
use App\Models\Tenant;
use App\Services\Bundle\BundleRuleWriter;
use App\Services\Bundle\BundleService;
use App\Services\DiscountService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Paket bundling berdiskon ([BL-103]).
 *
 * Owner-eksklusif, alasannya sama dengan DiscountRuleController: ini keputusan
 * harga. Semua penulisan lewat BundleRuleWriter supaya riwayat versinya utuh.
 */
class BundleRuleController extends Controller
{
    public function __construct(
        private readonly BundleService $bundles,
        private readonly BundleRuleWriter $writer,
        private readonly DiscountService $discounts,
    ) {}

    public function index(Request $request): Response
    {
        $tenant = $request->user()->tenant;

        return Inertia::render('Owner/BundleRules/Index', [
            'minMarginPercent' => (float) $tenant->min_margin_percent,

            // Ditunda ([BL-037]).
            'rules' => Inertia::defer(fn () => BundleRule::with([
                'triggerVariant.product:id,name,is_active',
                'partnerVariant.product:id,name,is_active',
                'belowFloorApprover:id,name',
            ])
                ->orderByDesc('id')
                ->get()
                ->map(fn (BundleRule $rule) => $this->present($rule, $tenant))),

            'variants' => Inertia::defer(fn () => Product::where('is_active', true)
                ->with('variants:id,product_id,name,price,cost_price,stock')
                ->orderBy('name')
                ->get()
                ->flatMap(fn (Product $product) => $product->variants->map(fn ($variant) => [
                    'id' => $variant->id,
                    'label' => $product->name.' - '.$variant->name,
                    'price' => (float) $variant->price,
                    'floor' => $this->discounts->floorFor($variant, $tenant),
                ]))
                ->values()),
        ]);
    }

    public function store(StoreBundleRuleRequest $request): RedirectResponse
    {
        $this->writer->save(new BundleRule, $request->safe()->except('confirm_below_floor'), $request->user());

        return back()->with('success', 'Paket ditambahkan.');
    }

    public function update(StoreBundleRuleRequest $request, BundleRule $bundleRule): RedirectResponse
    {
        $this->writer->save($bundleRule, $request->safe()->except('confirm_below_floor'), $request->user());

        return back()->with('success', 'Paket diperbarui.');
    }

    public function toggle(Request $request, BundleRule $bundleRule): RedirectResponse
    {
        $this->writer->toggle($bundleRule, $request->user());

        return back()->with('success', $bundleRule->is_active
            ? 'Paket dijalankan.'
            : 'Paket dihentikan. Kasir kembali memakai harga normal.');
    }

    /** Setujui ulang harga yang sama terhadap batas untung hari ini. */
    public function reconfirm(Request $request, BundleRule $bundleRule): RedirectResponse
    {
        if ($bundleRule->triggerVariant === null || $bundleRule->partnerVariant === null) {
            return back()->with('error', 'Salah satu barang paket ini sudah dihapus.');
        }

        $this->writer->reconfirm($bundleRule, $request->user());

        return back()->with('success', 'Harga paket disetujui. Kasir kembali memakai harga yang Anda tulis.');
    }

    public function destroy(BundleRule $bundleRule): RedirectResponse
    {
        $this->writer->delete($bundleRule);

        return back()->with('success', 'Paket dihapus.');
    }

    /**
     * Harga dan keadaannya dihitung di server, supaya daftar ini menjawab hal
     * yang sama dengan kasir.
     *
     * @return array<string, mixed>
     */
    private function present(BundleRule $rule, Tenant $tenant): array
    {
        $trigger = $rule->triggerVariant;
        $partner = $rule->partnerVariant;
        $missing = $trigger === null || $partner === null
            || ! $trigger->product?->is_active || ! $partner->product?->is_active;

        return [
            'id' => $rule->id,
            'trigger_variant_id' => $rule->trigger_variant_id,
            'partner_variant_id' => $rule->partner_variant_id,
            'trigger_label' => $trigger === null ? 'Barang dihapus' : "{$trigger->product?->name} - {$trigger->name}",
            'partner_label' => $partner === null ? 'Barang dihapus' : "{$partner->product?->name} - {$partner->name}",
            'bundle_price' => (float) $rule->bundle_price,
            'separate_price' => $missing ? null : (float) $trigger->price + (float) $partner->price,
            'partner_price' => $partner === null ? null : (float) $partner->price,
            'note' => $rule->note,
            'starts_on' => $rule->starts_on?->toDateString(),
            'ends_on' => $rule->ends_on?->toDateString(),
            'is_active' => $rule->is_active,
            'schedule' => $rule->statusOn(now()),
            'approved_by' => $rule->belowFloorApprover?->name,
            'approved_at' => $rule->below_floor_approved_at?->toIso8601String(),
            'missing' => $missing,
            'effective' => $missing ? null : $this->bundles->evaluate($rule, $trigger, $partner, $tenant),
            // Diskon barangnya sendiri menang bila sama besar atau lebih besar.
            'own_price' => $missing ? null : $this->discounts->priceFor($partner, $tenant)['price'],
            'out_of_stock' => ! $missing && ($trigger->stock < 1 || $partner->stock < 1),
        ];
    }
}
