<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Isi sebuah paket selama satu rentang waktu ([BL-103] P1).
 *
 * Hanya bertambah. Satu-satunya kolom yang berubah sesudah barisnya lahir adalah
 * `effective_until`, saat versi berikutnya menggantikannya.
 */
class BundleRuleVersion extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [
        'bundle_rule_id', ...BundleRule::VERSIONED,
        'saved_by', 'effective_from', 'effective_until',
    ];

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
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
        ];
    }

    /** Apakah versi inilah yang berlaku pada saat tersebut? */
    public function wasInForceAt(Carbon $moment): bool
    {
        $day = $moment->toDateString();

        // `effective_from` berpresisi detik; penjualan pada detik yang sama
        // dengan penyimpanannya tidak boleh terbaca mendahuluinya.
        return $this->is_active
            && $this->effective_from->startOfSecond()->lte($moment)
            && ($this->effective_until === null || $this->effective_until->gt($moment))
            && ($this->starts_on === null || $this->starts_on->toDateString() <= $day)
            && ($this->ends_on === null || $this->ends_on->toDateString() >= $day);
    }

    // --- Relationships ---
    public function rule(): BelongsTo
    {
        return $this->belongsTo(BundleRule::class, 'bundle_rule_id')->withTrashed();
    }
}
