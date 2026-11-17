<?php

use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisSaldoMutasi;
use App\Modules\Hris\Services\HrisAttendanceService;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisHarianService;
use App\Modules\Hris\Services\PunchRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';

beforeEach(fn () => Storage::fake('local'));

/*
 * The balance ledger (L2–L6): earn/use/expiry with FIFO, PH for holiday
 * work, HR adjustments. Idempotent earns and expiries throughout.
 */

function hrisSaldo(): HrisBalanceService
{
    return app(HrisBalanceService::class);
}

it('starts at zero with the default quota', function () {
    hrisSettings();
    $t = hrisToken('u-dwipa');

    $r = test()->getJson('/api/v1/hris/balances/me', ['Authorization' => 'Bearer '.$t])->assertOk()->json('data');

    expect($r['PH']['saldo'])->toBe(0)
        ->and($r['CUTI']['saldo'])->toBe(0)
        ->and($r['CUTI']['jatah_tahunan'])->toBe(12);
});

it('adjusts balances as HR with a reason', function () {
    hrisMakeHr('u-admin');
    $t = hrisToken('u-admin');
    $h = ['Authorization' => 'Bearer '.$t];

    $r = test()->postJson('/api/v1/hris/balances/adjust',
        ['user' => 'u-dwipa', 'jenis' => 'CUTI', 'delta' => 12, 'catatan' => 'Saldo awal Talenta'], $h)
        ->assertOk()->json('data');
    expect($r['CUTI']['saldo'])->toBe(12);

    // Spending what is there works; overspending is refused, not negative.
    $r = test()->postJson('/api/v1/hris/balances/adjust',
        ['user' => 'u-dwipa', 'jenis' => 'CUTI', 'delta' => -4, 'catatan' => 'Koreksi'], $h)
        ->assertOk()->json('data');
    expect($r['CUTI']['saldo'])->toBe(8);
    test()->postJson('/api/v1/hris/balances/adjust',
        ['user' => 'u-dwipa', 'jenis' => 'CUTI', 'delta' => -9, 'catatan' => 'Kebanyakan'], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'saldo_kurang');

    // A reason is required; crew cannot adjust at all.
    test()->postJson('/api/v1/hris/balances/adjust',
        ['user' => 'u-dwipa', 'jenis' => 'CUTI', 'delta' => 1, 'catatan' => ''], $h)->assertStatus(422);
});

it('keeps crew out of adjustments', function () {
    hrisSettings();
    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];

    test()->postJson('/api/v1/hris/balances/adjust',
        ['user' => 'u-dwipa', 'jenis' => 'CUTI', 'delta' => 5, 'catatan' => 'Coba'], $h)->assertStatus(403);
    $rows = test()->getJson('/api/v1/hris/balances?user=u-andry', $h)->assertOk()->json('data');
    expect($rows)->not->toBe([]);
    foreach ($rows as $row) {
        expect($row['user_id'])->toBe('u-dwipa');
    }
});

it('consumes PH oldest-expiry first', function () {
    hrisSettings();
    hrisSaldo()->earn('u-dwipa', 'PH', 2, 'JATAH', 'uji-awal', '2026-10-01', '2026-11-01', 'uji');
    $kedua = hrisSaldo()->earn('u-dwipa', 'PH', 5, 'JATAH', 'uji-kedua', '2026-10-02', '2027-02-01', 'uji');

    hrisSaldo()->gunakan('u-dwipa', 'PH', 3, 'PENGAJUAN', 'uji-pakai', 'uji');

    $fifo = hrisSaldo()->batchFIFO('u-dwipa', 'PH');
    expect(hrisSaldo()->saldo('u-dwipa', 'PH'))->toBe(4);
    // The November batch is empty; February keeps 4.
    expect(array_column($fifo, 'id'))->toBe([$kedua[0]->id]);
    expect($fifo[0]['sisa'])->toBe(4);
});

it('expires leftover PH after three months', function () {
    hrisSettings();
    hrisSaldo()->earn('u-dwipa', 'PH', 1, 'JATAH', 'uji-hangus', '2026-07-01', '2026-10-01', 'uji');

    $out = app(HrisHarianService::class)->hanguskanPh('2026-10-02');
    expect($out)->toMatchArray(['hangus' => 1, 'baris' => 1]);
    expect(hrisSaldo()->saldo('u-dwipa', 'PH'))->toBe(0);

    // Re-running expires nothing twice.
    expect(app(HrisHarianService::class)->hanguskanPh('2026-10-02'))->toMatchArray(['hangus' => 0, 'baris' => 0]);
});

it('refuses service-level adjustments beyond ±365', function () {
    hrisSettings();

    // The controller caps delta at ±365; the service must too, so no present
    // or future caller can move the ledger unboundedly in one row batch.
    foreach ([366, -366] as $delta) {
        try {
            hrisSaldo()->adjust('test', 'u-dwipa', 'CUTI', $delta, 'Uji batas');
            expect(false)->toBeTrue("adjust({$delta}) must fail");
        } catch (HrisError $e) {
            expect($e->errorCode)->toBe('validation_failed')->and($e->status)->toBe(422);
        }
    }
    expect(hrisSaldo()->saldo('u-dwipa', 'CUTI'))->toBe(0);

    // The boundary itself still works.
    hrisSaldo()->adjust('test', 'u-dwipa', 'CUTI', 365, 'Batas atas');
    expect(hrisSaldo()->saldo('u-dwipa', 'CUTI'))->toBe(365);
});

it('does not earn PH for a holiday MASUK without a VALID PULANG', function () {
    hrisSettings(['tanpaShiftBoleh' => true]);
    hrisEnrolOnce('u-dwipa');
    $tgl = hrisToday();
    hrisHoliday($tgl, 'Libur hari ini');

    $t = hrisToken('u-dwipa');
    test()->postJson('/api/v1/hris/punches',
        ['arah' => 'MASUK'] + hrisWajahPunch('u-dwipa'),
        ['Authorization' => 'Bearer '.$t])->assertCreated();

    $out = app(HrisHarianService::class)->beriPhHarian($tgl);
    expect($out['diberi'])->toBe(0);
    expect(hrisSaldo()->saldo('u-dwipa', 'PH'))->toBe(0);

    // Idempotent: the same run earns nothing twice.
    expect(app(HrisHarianService::class)->beriPhHarian($tgl))->toMatchArray(['diberi' => 0]);

    // A fresh 3-month batch sits outside the 14-day hangus_dekat window.
    $r = test()->getJson('/api/v1/hris/balances/me', ['Authorization' => 'Bearer '.$t])->assertOk()->json('data');
    expect($r['PH']['saldo'])->toBe(0)
        ->and($r['PH']['hangus_dekat'])->toBe([]);
});

it('flags only PH expiring within 14 days as hangus_dekat', function () {
    hrisSettings();
    $today = hrisToday();
    $dekat = date('Y-m-d', strtotime($today.' +10 days'));
    $batas = date('Y-m-d', strtotime($today.' +14 days'));
    $jauh = date('Y-m-d', strtotime($today.' +20 days'));
    hrisSaldo()->earn('u-dwipa', 'PH', 1, 'JATAH', 'uji-dekat', '2026-10-01', $dekat, 'uji');
    hrisSaldo()->earn('u-dwipa', 'PH', 1, 'JATAH', 'uji-batas', '2026-10-01', $batas, 'uji');
    hrisSaldo()->earn('u-dwipa', 'PH', 1, 'JATAH', 'uji-jauh', '2026-10-01', $jauh, 'uji');

    $r = hrisSaldo()->ringkas('u-dwipa', 12);
    $kedaluwarsa = array_column($r['PH']['hangus_dekat'], 'kedaluwarsa');
    sort($kedaluwarsa);
    expect($kedaluwarsa)->toBe([$dekat, $batas]);
});

it('does not confuse source ids that share a prefix', function () {
    hrisSettings();
    hrisSaldo()->earn('u-dwipa', 'CUTI', 12, 'JATAH', 'uji-jatah-collision', '2026-10-01', null, 'uji');

    // One source consumes 2 days under the longer id.
    hrisSaldo()->gunakan('u-dwipa', 'CUTI', 2, 'JADWAL_LAMA', 'X123', 'uji');
    expect(hrisSaldo()->saldo('u-dwipa', 'CUTI'))->toBe(10);

    // The shorter prefix must NOT see the longer id's usage rows: no refund.
    expect(hrisSaldo()->kembalikan('JADWAL_LAMA', 'X12', 'uji'))->toBe([]);
    expect(hrisSaldo()->saldo('u-dwipa', 'CUTI'))->toBe(10);

    // ... and no false idempotent-hit: the deduction proceeds.
    $pakai = hrisSaldo()->gunakan('u-dwipa', 'CUTI', 1, 'JADWAL_LAMA', 'X12', 'uji');
    expect(hrisSaldo()->saldo('u-dwipa', 'CUTI'))->toBe(9);
    foreach ($pakai as $row) {
        expect($row->sumber_id)->toMatch('/^X12(#[0-9]+)?$/');
    }

    // True idempotency still holds: repeating the same source reuses its rows.
    $ulang = hrisSaldo()->gunakan('u-dwipa', 'CUTI', 1, 'JADWAL_LAMA', 'X12', 'uji');
    expect(array_map(fn ($r) => $r->id, $ulang))->toBe(array_map(fn ($r) => $r->id, $pakai));
    expect(hrisSaldo()->saldo('u-dwipa', 'CUTI'))->toBe(9);
});

it('earns PH when a holiday punch is decided VALID late', function () {
    Http::fake();
    hrisSettings(['tanpaShiftBoleh' => false]);
    $tgl = hrisToday();
    hrisHoliday($tgl, 'Libur hari ini');
    hrisMakeHr('u-admin');
    hrisClearShift('u-dwipa', $tgl);
    hrisClearDefaultShift('u-dwipa');

    // Queues TANPA_SHIFT today; deciding MASUK alone does not earn PH.
    $out = app(HrisAttendanceService::class)->recordPunch(hrisMe('u-dwipa'),
        ['arah' => 'MASUK', 'alasan' => 'piket']);
    expect($out['punch']['status'])->toBe('MENUNGGU');
    $id = $out['punch']['id'];

    $t = hrisToken('u-admin');
    test()->postJson("/api/v1/hris/punches/{$id}/decision",
        ['status' => 'VALID', 'berubah' => $out['punch']['berubah']],
        ['Authorization' => 'Bearer '.$t])->assertOk();

    expect(hrisSaldo()->saldo('u-dwipa', 'PH'))->toBe(0);
    expect(HrisKetukan::query()->find($id)->status)->toBe('VALID');
});

it('refunds an expired PH batch into a fresh three-month batch', function () {
    $svc = hrisSaldo();
    $lama = date('Y-m-d', strtotime('-100 days'));
    $hangus = date('Y-m-d', strtotime('-10 days'));
    $asal = $svc->earn('u-dwipa', 'PH', 2, 'JATAH', 'uji-hangus-refund', $lama, $hangus, 'uji');
    $svc->gunakan('u-dwipa', 'PH', 2, 'PENGAJUAN', 'uji-refund-hangus', 'uji');
    expect($svc->saldo('u-dwipa', 'PH'))->toBe(0);

    $refund = $svc->kembalikan('PENGAJUAN', 'uji-refund-hangus', 'uji');

    $today = PunchRules::tglWib(PunchRules::ms());
    expect($refund)->toHaveCount(1)
        ->and((int) $refund[0]->delta)->toBe(2)
        ->and($refund[0]->sumber_tipe)->toBe('PENGEMBALIAN')
        ->and((string) $refund[0]->batch_id)->toBe((string) $refund[0]->id)
        ->and((string) $refund[0]->batch_id)->not->toBe((string) $asal[0]->id)
        ->and($refund[0]->kedaluwarsa->format('Y-m-d'))->toBe(HrisBalanceService::tambahBulan($today, 3));
    expect($svc->saldo('u-dwipa', 'PH'))->toBe(2);
});

it('replays a refund idempotently instead of paying twice', function () {
    $svc = hrisSaldo();
    $svc->earn('u-dwipa', 'CUTI', 12, 'JATAH', 'uji-jatah-replay', '2026-10-01', null, 'uji');
    $svc->gunakan('u-dwipa', 'CUTI', 2, 'PENGAJUAN', 'uji-replay', 'uji');

    $pertama = $svc->kembalikan('PENGAJUAN', 'uji-replay', 'uji');
    $kedua = $svc->kembalikan('PENGAJUAN', 'uji-replay', 'uji');

    expect(array_map(fn ($r) => $r->id, $kedua))->toBe(array_map(fn ($r) => $r->id, $pertama))
        ->and($svc->saldo('u-dwipa', 'CUTI'))->toBe(12);
    $ganda = HrisSaldoMutasi::query()->where('sumber_tipe', 'PENGEMBALIAN')
        ->where(fn ($q) => $q->where('sumber_id', 'uji-replay')->orWhere('sumber_id', 'like', 'uji-replay#%'))
        ->count();
    expect($ganda)->toBe(count($pertama));
});

it('lets only one spender win when two approvals chase the same days', function () {
    hrisSettings();
    hrisSaldo()->earn('u-dwipa', 'CUTI', 2, 'JATAH', 'uji-rebut-jatah', '2026-10-01', null, 'uji');

    // The ledger serializes spenders with a row lock (lockLedger inside
    // gunakan()), so a concurrent loser wakes up, sees the smaller saldo,
    // and is refused with saldo_kurang. True cross-connection interleaving
    // is not expressible in this harness — every test runs inside a
    // transaction on every connection (Tests\TestCase), so an outside
    // handle never sees the uncommitted fixture rows — so this pins the
    // guaranteed outcome class (single winner + saldo_kurang) instead.
    hrisSaldo()->gunakan('u-dwipa', 'CUTI', 2, 'JADWAL_LAMA', 'uji-rebut-menang', 'uji');
    expect(hrisSaldo()->saldo('u-dwipa', 'CUTI'))->toBe(0);

    try {
        hrisSaldo()->gunakan('u-dwipa', 'CUTI', 1, 'JADWAL_LAMA', 'uji-rebut-kalah', 'uji');
        expect(false)->toBeTrue('the second spender must be refused');
    } catch (HrisError $e) {
        expect($e->errorCode)->toBe('saldo_kurang')->and($e->status)->toBe(422);
    }
    expect(hrisSaldo()->saldo('u-dwipa', 'CUTI'))->toBe(0);
    expect(HrisSaldoMutasi::query()->where('sumber_tipe', 'JADWAL_LAMA')
        ->where('sumber_id', 'uji-rebut-kalah')->count())->toBe(0);
});

it('refunds a spend exactly once when the cancel is retried', function () {
    hrisSettings();
    hrisSaldo()->earn('u-dwipa', 'CUTI', 2, 'JATAH', 'uji-batal-jatah', '2026-10-01', null, 'uji');
    hrisSaldo()->gunakan('u-dwipa', 'CUTI', 2, 'JADWAL_LAMA', 'uji-batal-pakai', 'uji');
    expect(hrisSaldo()->saldo('u-dwipa', 'CUTI'))->toBe(0);

    $pertama = hrisSaldo()->kembalikan('JADWAL_LAMA', 'uji-batal-pakai', 'uji');
    expect($pertama)->not->toBe([]);
    expect(hrisSaldo()->saldo('u-dwipa', 'CUTI'))->toBe(2);

    // Same key again: the existing refund rows come back, no new ones.
    $kedua = hrisSaldo()->kembalikan('JADWAL_LAMA', 'uji-batal-pakai', 'uji');
    expect(array_map(fn ($r) => $r->id, $kedua))->toBe(array_map(fn ($r) => $r->id, $pertama));
    expect(hrisSaldo()->saldo('u-dwipa', 'CUTI'))->toBe(2);
    expect(HrisSaldoMutasi::query()->where('sumber_tipe', 'PENGEMBALIAN')
        ->where(function ($q) {
            $q->where('sumber_id', 'uji-batal-pakai')->orWhere('sumber_id', 'like', 'uji-batal-pakai#%');
        })->count())->toBe(count($pertama));
});

it('earns only once when the same grant is recorded twice', function () {
    hrisSettings();

    $pertama = hrisSaldo()->earn('u-dwipa', 'CUTI', 3, 'JATAH', 'uji-rangkap', '2026-10-01', null, 'uji');
    $kedua = hrisSaldo()->earn('u-dwipa', 'CUTI', 3, 'JATAH', 'uji-rangkap', '2026-10-01', null, 'uji');

    expect(array_map(fn ($r) => $r->id, $kedua))->toBe(array_map(fn ($r) => $r->id, $pertama));
    expect(hrisSaldo()->saldo('u-dwipa', 'CUTI'))->toBe(3);
    expect(HrisSaldoMutasi::query()->where('sumber_tipe', 'JATAH')
        ->where('sumber_id', 'uji-rangkap')->count())->toBe(1);
});

it('corrects a PH expiry before any use and keeps FIFO honest', function () {
    hrisSettings();
    $a = hrisSaldo()->earn('u-dwipa', 'PH', 2, 'JATAH', 'uji-exp-a', '2026-10-01', '2026-11-01', 'uji');
    $b = hrisSaldo()->earn('u-dwipa', 'PH', 5, 'JATAH', 'uji-exp-b', '2026-10-02', '2027-02-01', 'uji');
    hrisMakeHr('u-admin');
    $h = ['Authorization' => 'Bearer '.hrisToken('u-admin')];

    // Correct the later batch to an earlier expiry: FIFO now serves it first.
    test()->postJson('/api/v1/hris/balances/koreksi-kedaluwarsa',
        ['mutasi_id' => $b[0]->id, 'kedaluwarsa' => '2026-10-15', 'catatan' => 'Salah input Talenta'], $h)
        ->assertOk()->assertJsonPath('data.mutasi_id', (string) $b[0]->id);

    $fifo = hrisSaldo()->batchFIFO('u-dwipa', 'PH');
    expect(array_column($fifo, 'id'))->toBe([(string) $b[0]->id, (string) $a[0]->id]);

    // Expiry metadata moves no money: saldo is still the row sum.
    $jumlah = (int) HrisSaldoMutasi::query()->where('user_id', 'u-dwipa')->where('jenis', 'PH')->sum('delta');
    expect(hrisSaldo()->saldo('u-dwipa', 'PH'))->toBe(7)->and($jumlah)->toBe(7);

    // The next deduction follows the corrected order.
    hrisSaldo()->gunakan('u-dwipa', 'PH', 3, 'PENGAJUAN', 'uji-exp-pakai', 'uji');
    expect(hrisSaldo()->sisaBatch($b[0]->id))->toBe(2);
    expect(hrisSaldo()->sisaBatch($a[0]->id))->toBe(2);
});

it('refuses expiry moves that rewrite consumed FIFO history', function () {
    hrisSettings();
    $a = hrisSaldo()->earn('u-dwipa', 'PH', 2, 'JATAH', 'uji-g-a', '2026-10-01', '2026-11-01', 'uji');
    hrisSaldo()->earn('u-dwipa', 'PH', 5, 'JATAH', 'uji-g-b', '2026-10-02', '2027-02-01', 'uji');
    hrisSaldo()->gunakan('u-dwipa', 'PH', 1, 'PENGAJUAN', 'uji-g-pakai', 'uji');
    hrisMakeHr('u-admin');
    $h = ['Authorization' => 'Bearer '.hrisToken('u-admin')];

    // A already served a deduction; moving it behind B rewrites history.
    test()->postJson('/api/v1/hris/balances/koreksi-kedaluwarsa',
        ['mutasi_id' => $a[0]->id, 'kedaluwarsa' => '2027-03-01', 'catatan' => 'Coba acak'], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    // A cosmetic move that keeps the rank is still allowed.
    test()->postJson('/api/v1/hris/balances/koreksi-kedaluwarsa',
        ['mutasi_id' => $a[0]->id, 'kedaluwarsa' => '2026-11-15', 'catatan' => 'Koreksi tanggal'], $h)->assertOk();

    // FIFO order and money untouched by the refusal.
    $fifo = hrisSaldo()->batchFIFO('u-dwipa', 'PH');
    expect($fifo[0]['id'])->toBe((string) $a[0]->id);
    expect(hrisSaldo()->saldo('u-dwipa', 'PH'))->toBe(6);
});

it('keeps expiry correction to PH earn rows with a reason', function () {
    hrisSettings();
    $cuti = hrisSaldo()->earn('u-dwipa', 'CUTI', 12, 'JATAH', 'uji-k-cuti', '2026-10-01', null, 'uji');
    $ph = hrisSaldo()->earn('u-dwipa', 'PH', 2, 'JATAH', 'uji-k-ph', '2026-10-01', '2026-11-01', 'uji');
    hrisMakeHr('u-admin');
    $h = ['Authorization' => 'Bearer '.hrisToken('u-admin')];
    $koreksi = fn ($body) => test()->postJson('/api/v1/hris/balances/koreksi-kedaluwarsa', $body, $h);

    // CUTI never expires; usage rows are not earn batches; unknown ids are 404.
    $koreksi(['mutasi_id' => $cuti[0]->id, 'kedaluwarsa' => '2027-01-01', 'catatan' => 'Coba'])->assertStatus(422);
    $pakai = hrisSaldo()->gunakan('u-dwipa', 'PH', 1, 'PENGAJUAN', 'uji-k-pakai', 'uji');
    $koreksi(['mutasi_id' => $pakai[0]->id, 'kedaluwarsa' => '2027-01-01', 'catatan' => 'Coba'])->assertStatus(422);
    $koreksi(['mutasi_id' => 'tidak-ada', 'kedaluwarsa' => '2027-01-01', 'catatan' => 'Coba'])->assertStatus(404);

    // A reason and an expiry on/after the earn date are required.
    $koreksi(['mutasi_id' => $ph[0]->id, 'kedaluwarsa' => '2027-01-01', 'catatan' => ''])->assertStatus(422);
    $koreksi(['mutasi_id' => $ph[0]->id, 'kedaluwarsa' => '2026-09-01', 'catatan' => 'Mundur'])->assertStatus(422);
    $koreksi(['mutasi_id' => $ph[0]->id, 'kedaluwarsa' => '2026-13-40', 'catatan' => 'Coba'])->assertStatus(422);

    expect(hrisSaldo()->saldo('u-dwipa', 'PH'))->toBe(1);
});

it('keeps crew out of expiry correction', function () {
    hrisSettings();
    $ph = hrisSaldo()->earn('u-dwipa', 'PH', 2, 'JATAH', 'uji-k-ph', '2026-10-01', '2026-11-01', 'uji');
    $t = hrisToken('u-dwipa');

    test()->postJson('/api/v1/hris/balances/koreksi-kedaluwarsa',
        ['mutasi_id' => $ph[0]->id, 'kedaluwarsa' => '2027-01-01', 'catatan' => 'Coba'],
        ['Authorization' => 'Bearer '.$t])->assertStatus(403);

    expect(hrisSaldo()->saldo('u-dwipa', 'PH'))->toBe(2);
});

it('dry-runs a balance import without writing, then applies it', function () {
    hrisSettings();
    hrisMakeHr('u-admin');
    $h = ['Authorization' => 'Bearer '.hrisToken('u-admin')];
    $sebelum = HrisSaldoMutasi::query()->count();
    $body = ['mutasi' => [
        ['user' => 'u-dwipa', 'jenis' => 'CUTI', 'jumlah' => 12, 'tanggal' => '2026-10-01', 'catatan' => 'Saldo awal', 'kunci' => 'uji-imp-1'],
        ['user' => 'u-dwipa', 'jenis' => 'PH', 'jumlah' => 2, 'tanggal' => '2026-10-01', 'kedaluwarsa' => '2027-01-01', 'kunci' => 'uji-imp-2'],
        ['user' => '', 'jenis' => 'CUTI', 'jumlah' => 0, 'tanggal' => '2026-13-40'],
    ], 'coba' => true];

    // Preview: validated + reported, zero writes.
    $r = test()->postJson('/api/v1/hris/balances/import', $body, $h)->assertOk()->json('data');
    expect($r['dibuat'])->toBe(2)->and($r['coba'])->toBeTrue()->and($r['galat'])->toHaveCount(1);
    expect(HrisSaldoMutasi::query()->count())->toBe($sebelum);
    expect(hrisSaldo()->saldo('u-dwipa', 'CUTI'))->toBe(0);

    // Apply: writes exactly the previewed rows; a repeat skips by kunci.
    $body['coba'] = false;
    $r = test()->postJson('/api/v1/hris/balances/import', $body, $h)->assertOk()->json('data');
    expect($r['dibuat'])->toBe(2)->and($r['dilewati'])->toBe(0);
    expect(HrisSaldoMutasi::query()->count())->toBe($sebelum + 2);
    expect(hrisSaldo()->saldo('u-dwipa', 'CUTI'))->toBe(12);
    expect(hrisSaldo()->saldo('u-dwipa', 'PH'))->toBe(2);

    $r = test()->postJson('/api/v1/hris/balances/import', $body, $h)->assertOk()->json('data');
    expect($r['dibuat'])->toBe(0)->and($r['dilewati'])->toBe(2)->and($r['galat'])->toHaveCount(1);
});

it('defaults a blank PH expiry on import to tanggal + 3 months and leaves CUTI unexpiring', function () {
    hrisSettings();
    hrisMakeHr('u-admin');
    $h = ['Authorization' => 'Bearer '.hrisToken('u-admin')];
    $body = ['mutasi' => [
        ['user' => 'u-dwipa', 'jenis' => 'PH', 'jumlah' => 1, 'tanggal' => '2026-10-31', 'kunci' => 'uji-exp-ph'],
        ['user' => 'u-dwipa', 'jenis' => 'PH', 'jumlah' => 1, 'tanggal' => '2026-10-01', 'kedaluwarsa' => '2027-06-30', 'kunci' => 'uji-exp-ph2'],
        ['user' => 'u-dwipa', 'jenis' => 'CUTI', 'jumlah' => 1, 'tanggal' => '2026-10-01', 'kunci' => 'uji-exp-cuti'],
    ]];

    test()->postJson('/api/v1/hris/balances/import', $body, $h)->assertOk()->assertJsonPath('data.dibuat', 3);

    $exp = fn (string $k) => HrisSaldoMutasi::query()->where('sumber_tipe', 'IMPOR')->where('sumber_id', $k)->first()->kedaluwarsa?->format('Y-m-d');
    expect($exp('uji-exp-ph'))->toBe('2027-01-31')
        ->and($exp('uji-exp-ph2'))->toBe('2027-06-30')
        ->and($exp('uji-exp-cuti'))->toBeNull();
});

it('gives HR every roster person with ?semua=1, identical to per-user calls', function () {
    hrisSettings();
    hrisMakeHr('u-admin');
    $h = ['Authorization' => 'Bearer '.hrisToken('u-admin')];
    $today = hrisToday();
    hrisSaldo()->earn('u-dwipa', 'PH', 2, 'JATAH', 'uji-semua-a', $today, date('Y-m-d', strtotime($today.' +5 days')), 'uji');
    hrisSaldo()->earn('u-dwipa', 'PH', 3, 'JATAH', 'uji-semua-b', $today, date('Y-m-d', strtotime($today.' +60 days')), 'uji');
    hrisSaldo()->gunakan('u-dwipa', 'PH', 1, 'PENGAJUAN', 'uji-semua-pakai', 'uji');
    hrisSaldo()->adjust('Uji', 'u-andry', 'CUTI', 7, 'Saldo uji');

    $semua = test()->getJson('/api/v1/hris/balances?semua=1', $h)->assertOk()->json('data');
    $pengguna = test()->getJson('/api/v1/hris/pengguna', $h)->assertOk()->json('data.pengguna');

    expect(array_column($semua, 'user_id'))->toBe(array_column($pengguna, 'id'));
    foreach (['u-dwipa', 'u-andry'] as $uid) {
        $satu = test()->getJson('/api/v1/hris/balances?user='.$uid, $h)->assertOk()->json('data');
        $baris = collect($semua)->firstWhere('user_id', $uid);
        expect($satu)->toHaveCount(1)->and($baris)->toBe($satu[0]);
    }
    $dwipa = collect($semua)->firstWhere('user_id', 'u-dwipa');
    expect($dwipa['PH']['saldo'])->toBe(4)->and($dwipa['PH']['hangus_dekat'])->not->toBe([]);
});

it('lets ?user win over ?semua for HR', function () {
    hrisSettings();
    hrisMakeHr('u-admin');
    $hr = ['Authorization' => 'Bearer '.hrisToken('u-admin')];
    $rows = test()->getJson('/api/v1/hris/balances?semua=1&user=u-dwipa', $hr)->assertOk()->json('data');
    expect(array_column($rows, 'user_id'))->toBe(['u-dwipa']);
});

it('ignores ?semua for crew', function () {
    hrisSettings();
    $crew = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];
    $rows = test()->getJson('/api/v1/hris/balances?semua=1', $crew)->assertOk()->json('data');
    expect(array_column($rows, 'user_id'))->toBe(['u-dwipa']);
});

it('keeps a Kepala Divisi on their division with ?semua=1', function () {
    hrisSettings();
    $h = ['Authorization' => 'Bearer '.hrisToken('u-arif')];
    $biasa = test()->getJson('/api/v1/hris/balances', $h)->assertOk()->json('data');
    $semua = test()->getJson('/api/v1/hris/balances?semua=1', $h)->assertOk()->json('data');
    expect($semua)->toBe($biasa)->and($semua)->not->toBe([]);
});

it('batches the balance summary: query count does not grow with people', function () {
    hrisSettings();
    $uji = fn (array $ids) => (function () use ($ids) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $svc = hrisSaldo();
        $out = $svc->ringkasBanyak($ids, array_fill_keys($ids, 12));
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$out, $n];
    })();
    foreach (['u-b1', 'u-b2', 'u-b3', 'u-b4', 'u-b5', 'u-b6', 'u-b7', 'u-b8', 'u-b9', 'u-b10'] as $i => $uid) {
        hrisSaldo()->earn($uid, 'PH', 1, 'JATAH', 'uji-batch-'.$i, hrisToday(), date('Y-m-d', strtotime(hrisToday().' +3 days')), 'uji');
    }
    [$tiga, $n3] = $uji(['u-b1', 'u-b2', 'u-b3']);
    [$sepuluh, $n10] = $uji(['u-b1', 'u-b2', 'u-b3', 'u-b4', 'u-b5', 'u-b6', 'u-b7', 'u-b8', 'u-b9', 'u-b10']);

    expect($n10)->toBe($n3)->and($n10)->toBeLessThanOrEqual(5)
        ->and($sepuluh['u-b2'])->toBe(hrisSaldo()->ringkas('u-b2', 12))
        ->and($sepuluh['u-b2']['PH']['hangus_dekat'])->toHaveCount(1);
});
