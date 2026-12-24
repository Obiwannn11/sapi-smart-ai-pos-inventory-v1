<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Satu paket yang ditulis owner: harga untuk barang pemicu + barang pasangan
 * ([BL-103]).
 *
 * Jangan ditulis langsung lewat `create()`/`update()` di luar test: setiap
 * perubahan harus ikut masuk riwayat versi, dan itu dikerjakan BundleRuleWriter.
 */
class BundleRule extends Model
{
    use BelongsToTenant, HasFactory, SoftDeletes;

    /** Kolom yang disalin apa adanya ke tiap versi. */
    public const VERSIONED = [
        'tenant_id', 'trigger_variant_id', 'partner_variant_id', 'bundle_price', 'note',
        'starts_on', 'ends_on', 'is_active',
        'floor_at_approval', 'partner_price_at_approval', 'below_floor_approved_by', 'below_floor_approved_at',
    ];

    protected $fillable = self::VERSIONED;

    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * `date:Y-m-d`, bukan `date` — alasannya di DiscountRule::casts() ([BL-082]).
     */
    protected function casts(): array
    {
        return [
            'bundle_price' => 'decimal:2',
            'floor_at_approval' => 'decimal:2',
            'partner_price_at_approval' => 'decimal:2',
            'starts_on' => 'date:Y-m-d',
            'ends_on' => 'date:Y-m-d',
            'is_active' => 'boolean',
            'below_floor_approved_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<BundleRule>  $query
     * @return Builder<BundleRule>
     */
    public function scopeActiveOn(Builder $query, Carbon $date): Builder
    {
        return $query
            ->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $date->toDateString()))
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date->toDateString()));
    }

    /** Keadaan jadwalnya, dalam kata yang sama dengan DiscountRule::statusOn(). */
    public function statusOn(Carbon $date): string
    {
        $day = $date->toDateString();

        return match (true) {
            $this->trashed() => 'Sudah dihapus',
            ! $this->is_active => 'Dihentikan',
            $this->starts_on !== null && $this->starts_on->toDateString() > $day => 'Belum mulai',
            $this->ends_on !== null && $this->ends_on->toDateString() < $day => 'Sudah berakhir',
            default => 'Masih berlaku',
        };
    }

    // --- Relationships ---
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function triggerVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'trigger_variant_id');
    }

    public function partnerVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'partner_variant_id');
    }

    public function belowFloorApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'below_floor_approved_by');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(BundleRuleVersion::class);
    }

    public function currentVersion(): HasOne
    {
        return $this->hasOne(BundleRuleVersion::class)->ofMany(
            ['id' => 'max'],
            fn (Builder $query) => $query->whereNull('effective_until'),
        );
    }
}
