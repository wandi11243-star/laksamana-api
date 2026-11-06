<?php

use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisPayrollRunService;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use App\Modules\Jadwal\Services\JadwalService;
use Illuminate\Support\Carbon;
use Tests\Support\SkenarioSiklusGaji as Skenario;

require_once __DIR__.'/helpers.php';

/*
 * One full payroll month over fake employees, against figures worked by hand:
 * attendance recap, draft, approval, lock, slips, bank file, leave ledger.
 */

function siklusSiap(): array
{
    Carbon::setTestNow(Skenario::SEKARANG);
    ['hr' => $hr, 'finance' => $finance, 'orang' => $orang] = Skenario::pasang();

    return ['orang' => $orang, 'hr' => $hr, 'finance' => $finance,
        'h' => ['Authorization' => 'Bearer '.loginAs(officeUser($hr))]];
}

function siklusUrl(string $akhir = ''): string
{
    return '/api/v1/hris/payroll/run/'.Skenario::BULAN.$akhir;
}

function siklusBaris(array $run, string $uid): array
{
    return collect($run['baris'])->firstWhere('user_id', $uid) ?? throw new RuntimeException("no line for {$uid}");
}

it('one month matches the hand-worked figures, through lock, slip, bank and ledger', function () {
    ['orang' => $orang, 'hr' => $hr, 'finance' => $finance, 'h' => $h] = siklusSiap();

    $this->postJson(siklusUrl('/susun'), ['baris' => Skenario::barisHr($orang)], $h)->assertOk();
    $baca = $this->getJson(siklusUrl(), $h)->assertOk()->json('data');
    expect($baca['prasyarat'])->toBe([])->and($baca['draf_berubah'])->toBeFalse()
        ->and($baca['peringatan']['tanpa_struktur'])->toBe([]);

    // Add Eka's leave payout the way the screen does, from the server's suggestion.
    $eka = collect($baca['keluar_bulan_ini'])->firstWhere('user_id', $orang['Eka Uji']);
    expect($eka)->toMatchArray(['sisa_cuti' => 3, 'upah_harian' => 100000, 'usulan_kompensasi' => 300000, 'tanggal_keluar' => '2026-10-15']);
    $this->postJson(siklusUrl('/susun'), ['baris' => [...Skenario::barisHr($orang), ['user_id' => $orang['Eka Uji'],
        'tambahan' => [['nama' => 'Kompensasi sisa cuti (3 hari)', 'nominal' => 300000, 'kompensasi_cuti_hari' => 3]]]]], $h)->assertOk();

    $run = $this->getJson(siklusUrl(), $h)->assertOk()->json('data');
    expect($run['jumlah_baris'])->toBe(7);
    foreach (Skenario::HARAPAN as $nama => $harapan) {
        expect(siklusBaris($run, $orang[$nama]))->toMatchArray($harapan + [
            'pph_ter' => 0, 'tunjangan_pajak' => 0, 'bpjs_karyawan' => ['kesehatan' => 0, 'jht' => 0, 'jp' => 0, 'total' => 0],
        ]);
    }
    $total = array_sum(array_column(Skenario::HARAPAN, 'thp'));
    expect($run['total_thp'])->toBe($total);

    hrisSetujuFinance(Skenario::BULAN, $finance);
    $this->postJson(siklusUrl('/kunci'), [], $h)->assertOk()->assertJsonPath('data.status', 'TERKUNCI');

    // The frozen month reads the same, and payroll closed the attendance month.
    $beku = $this->getJson(siklusUrl(), $h)->assertOk()->json('data');
    expect($beku['status'])->toBe('TERKUNCI')->and($beku['total_thp'])->toBe($total);
    foreach (Skenario::HARAPAN as $nama => $harapan) {
        expect(siklusBaris($beku, $orang[$nama]))->toMatchArray($harapan);
    }

    $bank = $this->get(siklusUrl('/bank'), $h)->assertOk()->getContent();
    $baris = array_values(array_filter(explode("\n", $bank)));
    expect($baris)->toHaveCount(8);
    $thpBank = array_map(fn (string $b) => (int) substr($b, (int) strrpos($b, ',') + 1), array_slice($baris, 1));
    expect(array_sum($thpBank))->toBe($total);

    expect(app(HrisBalanceService::class)->saldo($orang['Eka Uji'], 'CUTI'))->toBe(0);

    $slip = app(HrisPayrollRunService::class)->slipBeku(Skenario::BULAN, $orang['Fani Uji']);
    expect($slip['tambahan'][0]['nama'])->toBe('Bonus event')->and($slip['potongan_lain'][0]['nama'])->toBe('Ganti seragam');

    $laporan = $this->getJson('/api/v1/hris/payroll/laporan?bulan='.Skenario::BULAN, $h)->assertOk()->json('data');
    expect($laporan['total'])->toBe($total)->and($laporan['jumlah_orang'])->toBe(7);

    // History stays: changes after the lock move nothing, and a late raise is refused.
    $this->postJson(siklusUrl('/susun'), [], $h)->assertStatus(409);
    $this->postJson("/api/v1/hris/payroll/struktur/{$orang['Andi Uji']}/perubahan",
        ['berlaku_bulan' => Skenario::BULAN, 'pokok' => 9000000], $h)->assertStatus(409);
    app(HrisPayrollStrukturService::class)->simpanStruktur($orang['Andi Uji'], ['pokok' => 9000000], 'test');
    expect(siklusBaris($this->getJson(siklusUrl(), $h)->json('data'), $orang['Andi Uji'])['thp'])->toBe(3945000);
});

it('a raise leaves the month before it alone', function () {
    ['orang' => $orang] = siklusSiap();
    $svc = app(HrisPayrollStrukturService::class);

    expect($svc->strukturUntukBulan($orang['Fani Uji'], '2026-09')['pokok'])->toBe(2700000)
        ->and($svc->strukturUntukBulan($orang['Fani Uji'], '2026-10')['pokok'])->toBe(3240000);
});

it('a stale draft blocks the lock until it is drafted again', function () {
    ['orang' => $orang, 'finance' => $finance, 'h' => $h] = siklusSiap();
    $this->postJson(siklusUrl('/susun'), ['baris' => Skenario::barisHr($orang)], $h)->assertOk();
    hrisSetujuFinance(Skenario::BULAN, $finance);

    app(HrisPayrollStrukturService::class)->simpanStruktur($orang['Andi Uji'], ['pokok' => 2800000], 'test');

    expect($this->getJson(siklusUrl(), $h)->json('data.draf_berubah'))->toBeTrue();
    $this->postJson(siklusUrl('/kunci'), [], $h)->assertStatus(422)->assertJsonPath('error.code', 'sidik_berubah');
});

it('the lock refuses a leave payout the balance no longer covers', function () {
    ['orang' => $orang, 'finance' => $finance, 'h' => $h] = siklusSiap();
    $this->postJson(siklusUrl('/susun'), ['baris' => [['user_id' => $orang['Eka Uji'],
        'tambahan' => [['nama' => 'Kompensasi', 'nominal' => 300000, 'kompensasi_cuti_hari' => 3]]]]], $h)->assertOk();
    hrisSetujuFinance(Skenario::BULAN, $finance);
    app(HrisBalanceService::class)->adjust('test', $orang['Eka Uji'], 'CUTI', -2, 'Terpakai');

    $this->postJson(siklusUrl('/kunci'), [], $h)->assertStatus(422)->assertJsonPath('error.code', 'saldo_kurang');
    expect($this->getJson(siklusUrl(), $h)->json('data.status'))->not->toBe('TERKUNCI');
});

// Probes of the pay rules around unusual months.

it('leave running across a day off does not lengthen the month', function () {
    ['orang' => $orang, 'h' => $h] = siklusSiap();
    $uid = $orang['Cici Uji'];
    // Saturday to Monday around Sunday the 18th, which is off.
    app(JadwalService::class)->saveCells([['u' => $uid, 'd' => '2026-10-18', 't' => 'OFF', 'm' => '', 's' => '', 'libur' => 1]], [], 'test',
        ['id' => 'u-admin', 'name' => 'Admin', 'adminModules' => ['*']]);
    HrisKetukan::query()->where('user_id', $uid)->whereIn('tanggal_kerja', ['2026-10-17', '2026-10-19'])->delete();
    Skenario::pengajuan($uid, 'CUTI', '2026-10-17', '2026-10-19');

    $b = siklusBaris($this->getJson(siklusUrl(), $h)->json('data'), $uid);
    expect($b['rincian_hadir']['cuti'])->toBe(4)->and($b['hari_kerja'])->toEqual(27);
});

it('leaving one day before month end pays nearly the full month', function () {
    ['orang' => $orang, 'h' => $h] = siklusSiap();
    $uid = $orang['Andi Uji'];
    // A 22-day roster: Andi works Monday to Friday only.
    foreach (Skenario::hariKerjaBulan() as $d) {
        if (Carbon::parse($d)->isSaturday()) {
            HrisKetukan::query()->where('user_id', $uid)->where('tanggal_kerja', $d)->delete();
            app(JadwalService::class)->saveCells([['u' => $uid, 'd' => $d, 't' => 'OFF', 'm' => '', 's' => '', 'libur' => 1]], [], 'test',
                ['id' => 'u-admin', 'name' => 'Admin', 'adminModules' => ['*']]);
        }
    }
    $penuh = siklusBaris($this->getJson(siklusUrl(), $h)->json('data'), $uid);
    expect($penuh['pokok'])->toBe(2700000);

    HrisKaryawan::query()->where('user_id', $uid)->update(['tanggal_keluar' => '2026-10-30', 'alasan_keluar' => 'RESIGN']);
    $keluar = siklusBaris($this->getJson(siklusUrl(), $h)->json('data'), $uid);

    // 2,700,000 × 30/31: the person's own 22-day pattern, stretched to October.
    expect($keluar['pokok'])->toBe(2612903);
});

it('finance reads the settings behind the draft but cannot change them', function () {
    Carbon::setTestNow(Skenario::SEKARANG);
    ['finance' => $finance] = Skenario::pasang();
    $h = ['Authorization' => 'Bearer '.loginAs(officeUser($finance))];

    $this->getJson('/api/v1/hris/payroll/pengaturan', $h)->assertOk()->assertJsonPath('data.hariKerjaSebulan', 26);
    $this->putJson('/api/v1/hris/payroll/pengaturan', ['tarifLemburJam' => 1], $h)->assertStatus(403);
});
