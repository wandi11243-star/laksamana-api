<?php

use App\Modules\Hris\Models\HrisIzinJenis;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisRekapAbsensiService;
use App\Modules\Hris\Services\HrisRequestService;
use App\Modules\Jadwal\Services\JadwalService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/helpers.php';

/*
 * Issue #347: Aturan izin per jenis untuk Sakit & configurable izin kinds.
 * 1. batas_dibayar_hari across a month (incl. two requests).
 * 2. tanpa_kepala flow: skips Kepala Divisi, goes to HR; Kepala gets 403 on decision but can view.
 * 3. bukti_rahasia access matrix: HR and requester can view/download; others get 403 and masked lampiran.
 * 4. bukti_galeri exposed in izin-jenis endpoints.
 * 5. mundur_koreksi bound: past dates allowed up to koreksiMaksHari, blocked beyond or if false.
 * 6. Roster label: displays kind name (e.g. "Sakit") on approval; roster code remains IZIN.
 */

it('1. applies batas_dibayar_hari per month across two requests and freezes the limit', function () {
    Carbon::setTestNow('2026-11-02 10:00:00');
    try {
        app(HrisImporKaryawanService::class)->impor('test');
        $crew = hrisBarCrew();
        if ($crew === null) {
            test()->markTestSkipped('no bar crew in roster');
        }
        hrisMakeOwner('u-admin');
        hrisClearMonth($crew, '2026-11');

        // Plant working shifts from Nov 02 to Nov 06
        foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'] as $t) {
            hrisPlantShift($crew, $t, 'PAGI', '08:00', '17:00');
        }

        // Configure kind with batas_dibayar_hari = 3 and mundur_koreksi = true
        $jenis = HrisIzinJenis::query()->create([
            'nama' => 'Sakit Berbatas',
            'dibayar' => true,
            'batas_dibayar_hari' => 3,
            'tanpa_kepala' => true,
            'mundur_koreksi' => true,
            'wajib_bukti' => false,
            'aktif' => true,
            'urutan' => 1,
        ]);

        $reqSvc = app(HrisRequestService::class);

        // Request 1: Nov 02 to Nov 03 (2 days)
        $r1 = $reqSvc->create(hrisMe($crew), [
            'jenis' => 'IZIN',
            'izin_jenis_id' => (string) $jenis->id,
            'dari' => '2026-11-02',
            'sampai' => '2026-11-03',
            'alasan' => 'Sakit episode 1',
        ]);
        $reqSvc->decide(hrisMe('u-admin'), $r1->fresh(), HrisPengajuan::DISETUJUI, 'Acc 1');

        // Request 2: Nov 04 to Nov 05 (2 days)
        $r2 = $reqSvc->create(hrisMe($crew), [
            'jenis' => 'IZIN',
            'izin_jenis_id' => (string) $jenis->id,
            'dari' => '2026-11-04',
            'sampai' => '2026-11-05',
            'alasan' => 'Sakit episode 2',
        ]);
        $reqSvc->decide(hrisMe('u-admin'), $r2->fresh(), HrisPengajuan::DISETUJUI, 'Acc 2');

        // Both requests have frozen izin_batas_dibayar_hari
        expect($r1->fresh()->izin_batas_dibayar_hari)->toBe(3)
            ->and($r1->fresh()->izin_dibayar)->toBeTrue()
            ->and($r2->fresh()->izin_batas_dibayar_hari)->toBe(3)
            ->and($r2->fresh()->izin_dibayar)->toBeTrue();

        // Now change the master kind to 1 day; frozen requests must remain unaffected
        $jenis->update(['batas_dibayar_hari' => 1]);

        // Recap calculation
        $rekap = app(HrisRekapAbsensiService::class)->ringkasanGaji('2026-11');
        $barisKru = $rekap[$crew] ?? null;
        expect($barisKru)->not->toBeNull();
        // 3 days paid, 1 day unpaid, 0 alfa
        expect($barisKru['izin_dibayar'])->toBe(3)
            ->and($barisKru['izin_tak_dibayar'])->toBe(1)
            ->and($barisKru['alpa_hari'])->toBe(0);

        // Also check detail per-day recap
        $lengkap = app(HrisRekapAbsensiService::class)->rekap('2026-11');
        $kruRow = collect($lengkap['baris'])->firstWhere('user_id', $crew);
        expect($kruRow['total']['izin_dibayar'])->toBe(3)
            ->and($kruRow['total']['izin_tak_dibayar'])->toBe(1);

        // And check per-day paid flags via ringkasanGajiLengkap
        [$ringkas, $harian] = app(HrisRekapAbsensiService::class)->ringkasanGajiLengkap('2026-11');
        expect($harian[$crew]['izin_dibayar']['2026-11-02'])->toBeTrue()
            ->and($harian[$crew]['izin_dibayar']['2026-11-03'])->toBeTrue()
            ->and($harian[$crew]['izin_dibayar']['2026-11-04'])->toBeTrue()
            ->and($harian[$crew]['izin_dibayar']['2026-11-05'])->toBeFalse();
    } finally {
        Carbon::setTestNow();
    }
});

it('2. skips Kepala Divisi when tanpa_kepala is true, and Kepala Divisi gets 403 on decision', function () {
    app(HrisImporKaryawanService::class)->impor('test');
    $crew = hrisBarCrew();
    if ($crew === null) {
        test()->markTestSkipped('no bar crew in roster');
    }
    hrisSettings();
    hrisMakeOwner('u-admin');
    $jenisId = hrisIzinJenisId('Sakit'); // seeded with tanpa_kepala = true

    // File request via service on behalf of crew member in bar division
    $req = app(HrisRequestService::class)->create(hrisMe($crew), [
        'jenis' => 'IZIN',
        'izin_jenis_id' => $jenisId,
        'dari' => '2026-11-20',
        'alasan' => 'Demam flu',
        'lampiran' => hrisFoto(),
        'lampiran_nama' => 'surat.jpg',
    ]);

    expect($req->status)->toBe(HrisPengajuan::MENUNGGU);

    // Kepala Divisi (u-arif heads bar) accesses via HTTP
    $hKepala = ['Authorization' => 'Bearer '.hrisToken('u-arif')];

    // Kepala Divisi can see the request in their request list
    $list = test()->getJson('/api/v1/hris/requests', $hKepala)->assertOk()->json('data');
    $found = collect($list)->firstWhere('id', $req->id);
    expect($found)->not->toBeNull()
        ->and($found['status'])->toBe(HrisPengajuan::MENUNGGU)
        ->and($found['tgl_mulai'])->toBe('2026-11-20');

    // Kepala Divisi attempts to decide -> 403 with clear message
    test()->postJson("/api/v1/hris/requests/{$req->id}/decision", [
        'status' => HrisPengajuan::DISETUJUI,
        'nota' => 'Saya setujui',
    ], $hKepala)->assertStatus(403)->assertJsonPath('error.message', 'Tahap ini menunggu keputusan HRD.');

    // HR can decide and approve directly
    $approved = app(HrisRequestService::class)->decide(hrisMe('u-admin'), $req->fresh(), HrisPengajuan::DISETUJUI, 'Acc HR');
    expect($approved->status)->toBe(HrisPengajuan::DISETUJUI)
        ->and($approved->hrd_oleh)->not->toBeEmpty();
});

it('3a. allows requester to view and download bukti_rahasia', function () {
    hrisSettings();
    $jenisId = hrisIzinJenisId('Sakit'); // seeded with bukti_rahasia = true

    $hRequester = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];
    $r = test()->postJson('/api/v1/hris/requests', [
        'jenis' => 'IZIN',
        'izin_jenis_id' => $jenisId,
        'dari' => '2026-11-20',
        'alasan' => 'Sakit pribadi',
        'lampiran' => hrisFoto(),
        'lampiran_nama' => 'surat_dokter.jpg',
    ], $hRequester)->assertCreated()->json('data');

    $id = $r['id'];

    // Requester: sees attachment details and can download
    $selfDetail = test()->getJson("/api/v1/hris/requests/{$id}", $hRequester)->assertOk()->json('data');
    expect($selfDetail['ada_lampiran'])->toBeTrue()
        ->and($selfDetail['lampiran_nama'])->toBe('surat_dokter.jpg')
        ->and($selfDetail['lampiran_url'])->toContain("/api/v1/hris/requests/{$id}/lampiran");

    test()->getJson("/api/v1/hris/requests/{$id}/lampiran", $hRequester)->assertOk();
});

it('3b. allows HR to view and download bukti_rahasia', function () {
    hrisSettings();
    hrisMakeOwner('u-admin');
    $jenisId = hrisIzinJenisId('Sakit'); // seeded with bukti_rahasia = true

    $req = app(HrisRequestService::class)->create(hrisMe('u-dwipa'), [
        'jenis' => 'IZIN',
        'izin_jenis_id' => $jenisId,
        'dari' => '2026-11-20',
        'alasan' => 'Sakit pribadi',
        'lampiran' => hrisFoto(),
        'lampiran_nama' => 'surat_dokter.jpg',
    ]);

    $id = $req->id;
    $hAdmin = ['Authorization' => 'Bearer '.hrisToken('u-admin')];

    $hrDetail = test()->getJson("/api/v1/hris/requests/{$id}", $hAdmin)->assertOk()->json('data');
    expect($hrDetail['ada_lampiran'])->toBeTrue()
        ->and($hrDetail['lampiran_nama'])->toBe('surat_dokter.jpg')
        ->and($hrDetail['lampiran_url'])->toContain("/api/v1/hris/requests/{$id}/lampiran");

    test()->getJson("/api/v1/hris/requests/{$id}/lampiran", $hAdmin)->assertOk();
});

it('3c. forbids Kepala Divisi from downloading bukti_rahasia and masks lampiran in list and detail', function () {
    app(HrisImporKaryawanService::class)->impor('test');
    $crew = hrisBarCrew();
    if ($crew === null) {
        test()->markTestSkipped('no bar crew in roster');
    }
    hrisSettings();
    $jenisId = hrisIzinJenisId('Sakit'); // seeded with bukti_rahasia = true

    $req = app(HrisRequestService::class)->create(hrisMe($crew), [
        'jenis' => 'IZIN',
        'izin_jenis_id' => $jenisId,
        'dari' => '2026-11-20',
        'alasan' => 'Sakit rahasia tim',
        'lampiran' => hrisFoto(),
        'lampiran_nama' => 'surat_dokter.jpg',
    ]);

    $id = $req->id;
    $hKepala = ['Authorization' => 'Bearer '.hrisToken('u-arif')];

    // Detail: lampiran fields are masked
    $kepalaDetail = test()->getJson("/api/v1/hris/requests/{$id}", $hKepala)->assertOk()->json('data');
    expect($kepalaDetail['ada_lampiran'])->toBeFalse()
        ->and($kepalaDetail['lampiran_nama'])->toBeNull()
        ->and($kepalaDetail['lampiran_url'])->toBeNull();

    // Download: 403 forbidden
    test()->getJson("/api/v1/hris/requests/{$id}/lampiran", $hKepala)
        ->assertStatus(403)
        ->assertJsonPath('error.message', 'Bukti pengajuan ini bersifat rahasia dan hanya dapat diakses oleh HR dan pemohon.');

    // List: lampiran fields are masked
    $kepalaList = test()->getJson('/api/v1/hris/requests', $hKepala)->assertOk()->json('data');
    $listItem = collect($kepalaList)->firstWhere('id', $id);
    expect($listItem['ada_lampiran'])->toBeFalse()
        ->and($listItem['lampiran_nama'])->toBeNull()
        ->and($listItem['lampiran_url'])->toBeNull();
});

it('4. exposes bukti_galeri on GET, POST, and PUT izin-jenis endpoints', function () {
    hrisSettings();
    hrisMakeHr('u-admin');
    $hAdmin = ['Authorization' => 'Bearer '.hrisToken('u-admin')];

    // POST: create with bukti_galeri = true
    $res = test()->postJson('/api/v1/hris/izin-jenis', [
        'nama' => 'Izin Periksa Medis',
        'dibayar' => true,
        'bukti_galeri' => true,
        'bukti_rahasia' => true,
        'tanpa_kepala' => true,
        'mundur_koreksi' => true,
        'wajib_bukti' => true,
    ], $hAdmin)->assertOk()->json('data');

    expect($res['bukti_galeri'])->toBeTrue()
        ->and($res['bukti_rahasia'])->toBeTrue()
        ->and($res['tanpa_kepala'])->toBeTrue()
        ->and($res['mundur_koreksi'])->toBeTrue();

    $id = $res['id'];

    // PUT: update bukti_galeri to false
    $updated = test()->putJson("/api/v1/hris/izin-jenis/{$id}", [
        'nama' => 'Izin Periksa Medis',
        'bukti_galeri' => false,
    ], $hAdmin)->assertOk()->json('data');

    expect($updated['bukti_galeri'])->toBeFalse();

    // GET: crew can read the flags
    $hCrew = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];
    $list = test()->getJson('/api/v1/hris/izin-jenis', $hCrew)->assertOk()->json('data');
    $found = collect($list)->firstWhere('id', $id);
    expect($found['bukti_galeri'])->toBeFalse();
});

it('5. enforces mundur_koreksi bounds based on koreksiMaksHari setting', function () {
    hrisSettings(['koreksiMaksHari' => 5]);
    $hCrew = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];

    Carbon::setTestNow('2026-11-15 10:00:00');
    try {
        // Kind with mundur_koreksi = false
        $biasa = HrisIzinJenis::query()->create([
            'nama' => 'Izin Tidak Mundur',
            'dibayar' => true,
            'mundur_koreksi' => false,
            'wajib_bukti' => false,
            'aktif' => true,
        ]);

        // Kind with mundur_koreksi = true
        $sakit = HrisIzinJenis::query()->create([
            'nama' => 'Izin Boleh Mundur',
            'dibayar' => true,
            'mundur_koreksi' => true,
            'wajib_bukti' => false,
            'aktif' => true,
        ]);

        // 1. Kinds without mundur_koreksi keep the old rule: no back-dating limit
        test()->postJson('/api/v1/hris/requests', [
            'jenis' => 'IZIN',
            'izin_jenis_id' => (string) $biasa->id,
            'dari' => '2026-11-01',
            'alasan' => 'Kemarin ada urusan',
        ], $hCrew)->assertCreated();

        // 2. Filing for past date within 5 days (Nov 11: 4 days ago) with mundur_koreksi = true succeeds
        test()->postJson('/api/v1/hris/requests', [
            'jenis' => 'IZIN',
            'izin_jenis_id' => (string) $sakit->id,
            'dari' => '2026-11-11',
            'alasan' => 'Sakit 4 hari lalu',
        ], $hCrew)->assertCreated();

        // 3. Filing for past date beyond 5 days (Nov 09: 6 days ago) with mundur_koreksi = true is rejected
        test()->postJson('/api/v1/hris/requests', [
            'jenis' => 'IZIN',
            'izin_jenis_id' => (string) $sakit->id,
            'dari' => '2026-11-09',
            'alasan' => 'Sakit seminggu lalu',
        ], $hCrew)->assertStatus(422)
            ->assertJsonPath('error.code', 'terlalu_lama')
            ->assertJsonPath('error.message', 'Pengajuan izin maksimal 5 hari ke belakang. Hubungi HR untuk tanggal yang lebih lama.');
    } finally {
        Carbon::setTestNow();
    }
});

it('6. writes the izin kind name on the roster cell note on final approval and code stays IZIN', function () {
    Http::fake();
    app(HrisImporKaryawanService::class)->impor('test');
    $crew = hrisBarCrew();
    if ($crew === null) {
        test()->markTestSkipped('no bar crew in roster');
    }
    hrisSettings();
    hrisMakeOwner('u-admin');

    $date = '2026-11-25';
    hrisClearShift($crew, $date);
    hrisPlantShift($crew, $date, 'PAGI', '08:00', '17:00');

    $sakitId = hrisIzinJenisId('Sakit'); // seeded kind 'Sakit', tanpa_kepala = true
    $reqSvc = app(HrisRequestService::class);
    $jadwalSvc = app(JadwalService::class);

    // File request
    $r = $reqSvc->create(hrisMe($crew), [
        'jenis' => 'IZIN',
        'izin_jenis_id' => $sakitId,
        'dari' => $date,
        'sampai' => $date,
        'alasan' => 'Sakit tipes',
        'lampiran' => hrisFoto(),
        'lampiran_nama' => 'surat.jpg',
    ]);

    // While pending: roster is unchanged (cell still PAGI, not IZIN)
    $beforeCells = $jadwalSvc->readAll($date, $date)['sel'] ?? [];
    $crewCellBefore = collect($beforeCells)->firstWhere('u', $crew);
    expect($crewCellBefore['t'])->toBe('PAGI');

    // HR approves via HTTP
    $hAdmin = ['Authorization' => 'Bearer '.hrisToken('u-admin')];
    test()->postJson("/api/v1/hris/requests/{$r->id}/decision", [
        'status' => HrisPengajuan::DISETUJUI,
        'nota' => 'Acc sakit',
    ], $hAdmin)->assertOk();

    // Approved: roster code is IZIN, cell note is "Sakit"
    $afterCells = $jadwalSvc->readAll($date, $date)['sel'] ?? [];
    $crewCellAfter = collect($afterCells)->firstWhere('u', $crew);
    expect($crewCellAfter)->not->toBeNull()
        ->and($crewCellAfter['t'])->toBe('IZIN')
        ->and($crewCellAfter['n'])->toBe('Sakit');
});
