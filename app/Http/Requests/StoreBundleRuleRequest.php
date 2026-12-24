<?php

namespace App\Http\Requests;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Bundle\BundleService;
use App\Services\DiscountService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Paket yang ditulis owner ([BL-103]). Dipakai untuk tambah DAN sunting, dengan
 * alasan yang sama seperti StoreDiscountRuleRequest.
 */
class StoreBundleRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Auth::check();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $tenantId = Auth::user()?->tenant_id;

        // Kepemilikan varian lewat produknya: ProductVariant tidak memakai
        // BelongsToTenant, jadi tidak ada scope global yang menolong.
        $ownVariant = Rule::exists('product_variants', 'id')->where(
            fn ($query) => $query
                ->whereNull('deleted_at')
                ->whereIn('product_id', Product::where('tenant_id', $tenantId)->select('id'))
        );

        return [
            'trigger_variant_id' => ['required', 'integer', $ownVariant],
            'partner_variant_id' => ['required', 'integer', 'different:trigger_variant_id', $ownVariant],
            'bundle_price' => ['required', 'numeric', 'min:1', 'max:99999999'],
            'note' => ['required', 'string', 'max:120'],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'is_active' => ['nullable', 'boolean'],
            'confirm_below_floor' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->checkPrice($validator);
        });
    }

    /**
     * Harga paket menurunkan harga barang PASANGANNYA, jadi di situlah ketiga
     * batasnya diperiksa: tidak boleh negatif, harus menghemat, dan di bawah
     * batas untung hanya dengan persetujuan yang disadari.
     */
    private function checkPrice(Validator $validator): void
    {
        $trigger = ProductVariant::findOrFail($this->input('trigger_variant_id'));
        $partner = ProductVariant::findOrFail($this->input('partner_variant_id'));
        $catalog = (float) $partner->price;
        $price = app(BundleService::class)->partnerPrice((float) $this->input('bundle_price'), (float) $trigger->price);

        if ($price < 0) {
            $validator->errors()->add('bundle_price', sprintf(
                'Potongannya melebihi harga barang pasangan. Harga paket paling rendah %s.',
                $this->rupiah((float) $trigger->price),
            ));

            return;
        }

        if ($price >= $catalog) {
            $validator->errors()->add('bundle_price', sprintf(
                'Paket ini tidak menghemat apa pun. Kedua barang dibeli terpisah seharga %s, dan harga dibulatkan ke atas per Rp 500.',
                $this->rupiah((float) $trigger->price + $catalog),
            ));

            return;
        }

        $floor = app(DiscountService::class)->floorFor($partner, Auth::user()->tenant);

        if (($floor !== null && $price >= $floor) || $this->boolean('confirm_below_floor')) {
            return;
        }

        $validator->errors()->add('confirm_below_floor', $floor === null
            ? 'Modal barang pasangan belum diisi, jadi untung ruginya tidak bisa dihitung. Centang untuk tetap menyimpan.'
            : sprintf(
                'Barang pasangan terjual %s, di bawah batas untung %s (selisih %s). Centang untuk menyetujuinya.',
                $this->rupiah($price),
                $this->rupiah($floor),
                $this->rupiah($floor - $price),
            ));
    }

    private function rupiah(float $value): string
    {
        return 'Rp '.number_format($value, 0, ',', '.');
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'trigger_variant_id.required' => 'Pilih barang pemicunya.',
            'partner_variant_id.required' => 'Pilih barang pasangannya.',
            'partner_variant_id.different' => 'Barang pasangan harus berbeda dari barang pemicu.',
            'bundle_price.required' => 'Isi harga paketnya.',
            'note.required' => 'Tulis catatan paketnya. Catatan ini ikut tersimpan pada tiap penjualan.',
            'ends_on.after_or_equal' => 'Tanggal berakhir tidak boleh sebelum tanggal mulai.',
        ];
    }
}
