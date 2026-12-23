<?php

use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\CafeStudyCaseSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoTransactionSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Satu transaksi penanda pada sebuah tanggal, semurah mungkin.
 *
 * Dipakai untuk "menempati" hari-hari yang seharusnya dilewati seeder, supaya
 * pengujian tidak perlu menunggu 90 hari penjualan sungguhan disemai hanya
 * untuk membuktikan bahwa hari yang sudah terisi memang tidak disentuh.
 */
function penandaTransaksi(Tenant $tenant, User $kasir, Carbon $day, string $status = 'completed'): void
{
    DB::table('transactions')->insert([
        'tenant_id' => $tenant->id,
        'user_id' => $kasir->id,
        'code' => 'PENANDA-'.$day->format('Ymd'),
        'status' => $status,
        'subtotal_amount' => 10000,
        'total_amount' => 10000,
        'change_amount' => 0,
        'source' => 'pos',
        'order_type' => 'dine_in',
        'created_at' => $day->copy()->setTime(9, 0),
        'updated_at' => $day->copy()->setTime(9, 0),
    ]);
}

function jumlahTransaksi(Tenant $tenant): int
{
    return DB::table('transactions')->where('tenant_id', $tenant->id)->count();
}

/**
 * Cacah transaksi pada satu tanggal penjualan.
 */
function transaksiPadaHari(Tenant $tenant, Carbon $day): int
{
    return DB::table('transactions')
        ->where('tenant_id', $tenant->id)
        ->whereBetween('created_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
        ->count();
}

/**
 * Memastikan uang tiap penjualan selesai utuh: komponennya berjumlah total,
 * dan subtotalnya sama dengan jumlah barisnya.
 *
 * Yang kedua bukan pengulangan: ringkasan laba membaca `subtotal_amount`
 * sedangkan laba per produk membaca `transaction_items.subtotal`, jadi
 * selisih keduanya tampil sebagai dua angka berbeda di satu layar.
 */
function pastikanUangTransaksiUtuh(Tenant $tenant): void
{
    $penjualan = DB::table('transactions')
        ->where('tenant_id', $tenant->id)
        ->where('status', 'completed')
        ->where('code', 'not like', 'PENANDA-%')
        ->get();

    expect($penjualan)->not->toBeEmpty();

    $jumlahBaris = DB::table('transaction_items')
        ->whereIn('transaction_id', $penjualan->pluck('id'))
        ->groupBy('transaction_id')
        ->selectRaw('transaction_id, SUM(subtotal) as jumlah')
        ->pluck('jumlah', 'transaction_id');

    $selisih = $penjualan->filter(fn ($trx) => (float) $trx->subtotal_amount
            + (float) $trx->tax_amount
            + (float) $trx->service_charge_amount !== (float) $trx->total_amount
        || (float) $trx->subtotal_amount !== (float) $jumlahBaris[$trx->id]);

    expect($selisih->pluck('code')->all())->toBe([]);
}

it('hanya menyemai hari yang belum punya transaksi', function () {
    $this->seed(DatabaseSeeder::class);

    $tenant = Tenant::where('slug', 'kopi-nusantara')->firstOrFail();
    $kasir = User::where('tenant_id', $tenant->id)->where('role', 'cashier')->firstOrFail();

    // Seluruh jendela 90 hari ditempati, kecuali tiga hari terakhir.
    for ($daysAgo = 89; $daysAgo >= 3; $daysAgo--) {
        penandaTransaksi($tenant, $kasir, Carbon::today()->subDays($daysAgo));
    }

    $sebelum = jumlahTransaksi($tenant);
    $this->seed(DemoTransactionSeeder::class);

    expect(jumlahTransaksi($tenant))->toBeGreaterThan($sebelum);

    foreach ([2, 1, 0] as $daysAgo) {
        expect(transaksiPadaHari($tenant, Carbon::today()->subDays($daysAgo)))->toBeGreaterThan(1);
    }

    // Hari yang sudah terisi tetap berisi persis satu penanda.
    expect(transaksiPadaHari($tenant, Carbon::today()->subDays(10)))->toBe(1);
});

it('tidak menggandakan omzet saat dijalankan dua kali', function () {
    $this->seed(DatabaseSeeder::class);

    $tenant = Tenant::where('slug', 'kopi-nusantara')->firstOrFail();
    $kasir = User::where('tenant_id', $tenant->id)->where('role', 'cashier')->firstOrFail();

    for ($daysAgo = 89; $daysAgo >= 1; $daysAgo--) {
        penandaTransaksi($tenant, $kasir, Carbon::today()->subDays($daysAgo));
    }

    $this->seed(DemoTransactionSeeder::class);
    $setelahSekali = jumlahTransaksi($tenant);
    $omzetSekali = DB::table('transactions')->where('tenant_id', $tenant->id)->sum('total_amount');

    $this->seed(DemoTransactionSeeder::class);

    expect(jumlahTransaksi($tenant))->toBe($setelahSekali);
    expect(DB::table('transactions')->where('tenant_id', $tenant->id)->sum('total_amount'))
        ->toEqual($omzetSekali);
});

it('menambal jarak sampai hari ini', function () {
    $this->seed(DatabaseSeeder::class);

    $tenant = Tenant::where('slug', 'kopi-nusantara')->firstOrFail();
    $kasir = User::where('tenant_id', $tenant->id)->where('role', 'cashier')->firstOrFail();

    for ($daysAgo = 89; $daysAgo >= 5; $daysAgo--) {
        penandaTransaksi($tenant, $kasir, Carbon::today()->subDays($daysAgo));
    }

    $this->seed(DemoTransactionSeeder::class);

    expect(transaksiPadaHari($tenant, Carbon::today()))->toBeGreaterThan(0);
});

it('tidak menumpuk restock bulanan Kopi Story tiap kali dijalankan', function () {
    $tenant = Tenant::factory()->create(['slug' => 'kopi-story', 'name' => 'Kopi Story']);
    $kasir = User::factory()->create([
        'tenant_id' => $tenant->id,
        'email' => 'kasir@kopistory.test',
        'role' => 'cashier',
    ]);

    // Seluruh kalender penjualannya ditempati, jadi yang diuji murni restoknya.
    for ($day = Carbon::parse('2026-01-01'); $day->lte(Carbon::today()); $day->addDay()) {
        penandaTransaksi($tenant, $kasir, $day->copy());
    }

    $this->seed(CafeStudyCaseSeeder::class);

    $restock = fn () => DB::table('stock_movements')
        ->where('tenant_id', $tenant->id)->where('type', 'restock')->count();

    $setelahSekali = $restock();
    $transaksiSekali = jumlahTransaksi($tenant);
    expect($setelahSekali)->toBeGreaterThan(0);

    $this->seed(CafeStudyCaseSeeder::class);

    expect($restock())->toBe($setelahSekali);
    expect(jumlahTransaksi($tenant))->toBe($transaksiSekali);
});

it('tetap menyemai hari yang hanya berisi tagihan terbuka', function () {
    // Satu tagihan terbuka yang ditinggalkan bukan penjualan: omzet hari itu
    // nol. Sebelum penyaring status ada, ia cukup untuk membuat seeder
    // melewati hari itu — dan seeder ini justru dijalankan pada hari demo,
    // sehingga dashboard "hari ini" memajang angka kosong.
    $this->seed(DatabaseSeeder::class);

    $tenant = Tenant::where('slug', 'kopi-nusantara')->firstOrFail();
    $kasir = User::where('tenant_id', $tenant->id)->where('role', 'cashier')->firstOrFail();

    for ($daysAgo = 89; $daysAgo >= 1; $daysAgo--) {
        penandaTransaksi($tenant, $kasir, Carbon::today()->subDays($daysAgo));
    }

    penandaTransaksi($tenant, $kasir, Carbon::today(), 'pending');

    $this->seed(DemoTransactionSeeder::class);

    expect(transaksiPadaHari($tenant, Carbon::today()))->toBeGreaterThan(1);

    $omzetHariIni = DB::table('transactions')
        ->where('tenant_id', $tenant->id)
        ->where('status', 'completed')
        ->whereBetween('created_at', [Carbon::today()->startOfDay(), Carbon::today()->endOfDay()])
        ->sum('total_amount');

    expect((float) $omzetHariIni)->toBeGreaterThan(0.0);
});

it('tidak menyemai ulang hari yang penjualannya sudah selesai', function () {
    // Sisi lain penyaring yang sama: yang dijaga trait ini sejak awal —
    // transaksi yang dibuat lewat UI menjelang demo — tetap tidak disentuh.
    $this->seed(DatabaseSeeder::class);

    $tenant = Tenant::where('slug', 'kopi-nusantara')->firstOrFail();
    $kasir = User::where('tenant_id', $tenant->id)->where('role', 'cashier')->firstOrFail();

    for ($daysAgo = 89; $daysAgo >= 0; $daysAgo--) {
        penandaTransaksi($tenant, $kasir, Carbon::today()->subDays($daysAgo));
    }

    $sebelum = jumlahTransaksi($tenant);
    $this->seed(DemoTransactionSeeder::class);

    expect(jumlahTransaksi($tenant))->toBe($sebelum);
});

it('menulis komponen uang yang berjumlah total di seeder Kopi Nusantara', function () {
    $this->seed(DatabaseSeeder::class);

    $tenant = Tenant::where('slug', 'kopi-nusantara')->firstOrFail();
    $kasir = User::where('tenant_id', $tenant->id)->where('role', 'cashier')->firstOrFail();

    for ($daysAgo = 89; $daysAgo >= 1; $daysAgo--) {
        penandaTransaksi($tenant, $kasir, Carbon::today()->subDays($daysAgo));
    }

    $this->seed(DemoTransactionSeeder::class);

    pastikanUangTransaksiUtuh($tenant);
});

it('menulis komponen uang yang berjumlah total di seeder Kopi Story', function () {
    $tenant = Tenant::factory()->create(['slug' => 'kopi-story', 'name' => 'Kopi Story']);
    $kasir = User::factory()->create([
        'tenant_id' => $tenant->id,
        'email' => 'kasir@kopistory.test',
        'role' => 'cashier',
    ]);

    for ($day = Carbon::parse('2026-01-01'); $day->lt(Carbon::today()); $day->addDay()) {
        penandaTransaksi($tenant, $kasir, $day->copy());
    }

    $this->seed(CafeStudyCaseSeeder::class);

    pastikanUangTransaksiUtuh($tenant);
});
