<?php

use App\Modules\Hris\Models\HrisKlaim;
use App\Modules\Hris\Models\HrisPayrollPengaturan;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisKlaimService;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';

beforeEach(fn () => Storage::fake('local'));

/*
 * Reimbursement claims (Task 4): crew file with a mandatory receipt photo,
 * exact category, monthly plafon from
 * pengaturan counting pending rows, kepala decides first, HR settles.
 * The date's calendar month is its run month; a locked run blocks filing. One
 * Sanctum identity per test (the guard caches its user).
 */

function klaimSiap(array $atur = []): string
{
    app(HrisImporKaryawanService::class)->impor('test');
    $crew = hrisBarCrew();
    if ($crew === null) {
        test()->markTestSkipped('no bar crew in the restored roster');
    }
    app(HrisPayrollStrukturService::class)->simpanPengaturan([
        'plafonKlaim' => 3000000,
    ] + $atur, 'test');

    return $crew;
}

function klaimCrew(string $uid): array
{
    return ['Authorization' => 'Bearer '.hrisToken($uid)];
}

function klaimHead(): array
{
    return ['Authorization' => 'Bearer '.hrisToken('u-arif')];
}

function klaimHr(): array
{
    hrisMakeHr('u-admin');

    return ['Authorization' => 'Bearer '.hrisToken('u-admin')];
}

function klaimBadan(array $over = []): array
{
    return array_merge(['tanggal' => '2026-11-05', 'kategori' => 'BBM', 'nominal' => 250000,
        'struk' => hrisFoto(), 'struk_nama' => 'struk-bbm.jpg'], $over);
}

function klaimAjukan(string $uid, array $over = []): HrisKlaim
{
    return app(HrisKlaimService::class)->create(hrisMe($uid), klaimBadan($over));
}

it('tanpa struk ditolak 422; melebihi plafon ditolak', function () {
    $crew = klaimSiap();
    $h = klaimCrew($crew);

    test()->postJson('/api/v1/hris/klaim',
        ['tanggal' => '2026-11-05', 'kategori' => 'BBM', 'nominal' => 250000], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    test()->postJson('/api/v1/hris/klaim',
        klaimBadan(['nominal' => 3500000]), $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'plafon_terlampaui');
});

it('kru mengajukan lalu kepala meneruskan ke HR', function () {
    $crew = klaimSiap();
    // Filed through the service: this test's single HTTP identity is the head.
    $row = klaimAjukan($crew, ['idempotency_key' => 'klaim-1']);

    $k = klaimHead();
    $r = test()->postJson("/api/v1/hris/klaim/{$row->id}/kepala",
        ['status' => 'DISETUJUI', 'nota' => 'ok'], $k)->assertOk()->json('data');
    expect($r)->toMatchArray(['status' => 'MENUNGGU_HR', 'kategori' => 'BBM',
        'nominal' => 250000, 'struk_nama' => 'struk-bbm.jpg', 'bulan_run' => '2026-11']);
});

it('HR mengesahkan klaim menjadi DISETUJUI', function () {
    $crew = klaimSiap();
    $row = klaimAjukan($crew);
    app(HrisKlaimService::class)->putuskanKepala(hrisMe('u-arif'), $row, 'DISETUJUI', 'ok');

    $h = klaimHr();
    $r = test()->postJson("/api/v1/hris/klaim/{$row->id}/hr",
        ['status' => 'DISETUJUI', 'nota' => 'acc'], $h)->assertOk()->json('data');
    expect($r['status'])->toBe('DISETUJUI');

    // Settled rows leave the queue: deciding again is a 409.
    test()->postJson("/api/v1/hris/klaim/{$row->id}/hr",
        ['status' => 'DISETUJUI', 'nota' => 'acc'], $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'already_decided');
});

it('memutar idempotency key: tayang ulang 200, bentrok 409', function () {
    $crew = klaimSiap();
    $h = klaimCrew($crew);
    $badan = klaimBadan(['idempotency_key' => 'sama-1']);

    $satu = test()->postJson('/api/v1/hris/klaim', $badan, $h)->assertCreated()->json('data');
    $dua = test()->postJson('/api/v1/hris/klaim', $badan, $h)->assertOk()->json('data');
    expect($dua['id'])->toBe($satu['id']);

    test()->postJson('/api/v1/hris/klaim',
        array_merge($badan, ['nominal' => 300000]), $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_bentrok');

    // Settled rows never replay: the same key + same payload on a DISETUJUI
    // row is a clash (409 idempotency_bentrok), not a 200 replay — only
    // still-waiting rows replay.
    $settled = HrisKlaim::query()->findOrFail($satu['id']);
    app(HrisKlaimService::class)->putuskanKepala(hrisMe('u-arif'), $settled, 'DISETUJUI', 'ok');
    hrisMakeHr('u-admin');
    app(HrisKlaimService::class)->putuskanHr(hrisMe('u-admin'), $settled, 'DISETUJUI', 'acc');
    test()->postJson('/api/v1/hris/klaim', $badan, $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_bentrok');
});

it('kategori di luar daftar ditolak', function () {
    $crew = klaimSiap();
    $h = klaimCrew($crew);

    foreach (['kasbon', 'bonus', 'BBM-KANTOR'] as $kat) {
        test()->postJson('/api/v1/hris/klaim', klaimBadan(['kategori' => $kat]), $h)
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }

    test()->postJson('/api/v1/hris/klaim', klaimBadan(['kategori' => 'parkir']), $h)
        ->assertCreated()->assertJsonPath('data.status', 'MENUNGGU_KEPALA');
});

it('pending makan plafon', function () {
    $crew = klaimSiap();
    klaimAjukan($crew, ['nominal' => 2500000]);
    $h = klaimCrew($crew);

    test()->postJson('/api/v1/hris/klaim', klaimBadan(['nominal' => 1000000]), $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'plafon_terlampaui');

    test()->postJson('/api/v1/hris/klaim', klaimBadan(['nominal' => 500000]), $h)
        ->assertCreated();
});

it('bulan run mengikuti bulan kalender tanggalnya', function () {
    $crew = klaimSiap();
    $h = klaimCrew($crew);

    $r = test()->postJson('/api/v1/hris/klaim',
        klaimBadan(['tanggal' => '2026-11-30']), $h)->assertCreated()->json('data');
    expect($r['bulan_run'])->toBe('2026-11');
});

it('versi pengaturan lama dengan cutOffTanggal tidak lagi terbaca', function () {
    HrisPayrollPengaturan::query()->create(['versi' => 9000, 'isi' => ['cutOffTanggal' => 25, 'plafonKlaim' => 1]]);

    expect(app(HrisPayrollStrukturService::class)->pengaturan())->not->toHaveKey('cutOffTanggal');
});

it('run terkunci memblokir pengajuan baru', function () {
    $crew = klaimSiap();
    HrisPayrollRun::query()->create(['bulan' => '2026-11', 'status' => 'TERKUNCI']);
    $h = klaimCrew($crew);

    test()->postJson('/api/v1/hris/klaim', klaimBadan(), $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'run_terkunci');
});

it('galat DB saat cek run propagate, bukan lolos diam-diam', function () {
    klaimSiap();
    $cek = new ReflectionMethod(app(HrisKlaimService::class), 'pastikanRunTerbuka');
    $cek->setAccessible(true);

    $conn = (new HrisPayrollRun)->getConnectionName() ?? 'core';
    $asli = config("database.connections.{$conn}.database");
    config(["database.connections.{$conn}.database" => 'db_tidak_ada_uji_propagate']);
    DB::purge($conn);
    try {
        expect(fn () => $cek->invoke(app(HrisKlaimService::class), '2026-11-05', '2026-11'))
            ->toThrow(QueryException::class);
    } finally {
        config(["database.connections.{$conn}.database" => $asli]);
        DB::purge($conn);
    }
});

it('kasbon dan bonus belum ada: 404 SegeraHadir', function () {
    $crew = klaimSiap();
    $h = klaimCrew($crew);

    test()->postJson('/api/v1/hris/kasbon', klaimBadan(), $h)->assertNotFound();
    test()->postJson('/api/v1/hris/bonus', klaimBadan(), $h)->assertNotFound();
});

it('kepala dan HR tidak bisa memutus klaim sendiri 403', function () {
    klaimSiap();
    // The head files as crew would: deciding their own row at the head
    // step is forbidden even though they lead the division.
    $milikKepala = klaimAjukan('u-arif');
    test()->postJson("/api/v1/hris/klaim/{$milikKepala->id}/kepala",
        ['status' => 'DISETUJUI', 'nota' => 'ok'], klaimHead())
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');

    // Same at settlement: the filer, now HR, cannot sign their own payout.
    $crew = hrisBarCrew();
    $milikHr = klaimAjukan($crew);
    app(HrisKlaimService::class)->putuskanKepala(hrisMe('u-arif'), $milikHr, 'DISETUJUI', 'ok');
    hrisMakeHr($crew);
    test()->postJson("/api/v1/hris/klaim/{$milikHr->id}/hr",
        ['status' => 'DISETUJUI', 'nota' => 'acc'], klaimCrew($crew))
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
});

it('penolakan tanpa nota ditolak 422', function () {
    $crew = klaimSiap();
    $satu = klaimAjukan($crew);
    test()->postJson("/api/v1/hris/klaim/{$satu->id}/kepala",
        ['status' => 'DITOLAK'], klaimHead())
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    $dua = klaimAjukan($crew);
    app(HrisKlaimService::class)->putuskanKepala(hrisMe('u-arif'), $dua, 'DISETUJUI', 'ok');
    // Second half runs service-level: this test's single HTTP identity is
    // already the head (the guard caches its user per test).
    hrisMakeHr('u-admin');
    try {
        app(HrisKlaimService::class)->putuskanHr(hrisMe('u-admin'), $dua, 'DITOLAK', '');
        test()->fail('HR boleh menolak tanpa nota');
    } catch (HrisError $e) {
        expect($e->errorCode)->toBe('validation_failed');
        expect($e->status)->toBe(422);
    }
});

it('HR tidak bisa mendahului kepala 409', function () {
    $crew = klaimSiap();
    $row = klaimAjukan($crew);

    test()->postJson("/api/v1/hris/klaim/{$row->id}/hr",
        ['status' => 'DISETUJUI', 'nota' => 'acc'], klaimHr())
        ->assertStatus(409)->assertJsonPath('error.code', 'already_decided');
});

it('run terkunci memblokir keputusan kepala dan HR 409', function () {
    $crew = klaimSiap();
    $tungguKepala = klaimAjukan($crew);
    $tungguHr = klaimAjukan($crew, ['nominal' => 300000]);
    app(HrisKlaimService::class)->putuskanKepala(hrisMe('u-arif'), $tungguHr, 'DISETUJUI', 'ok');
    HrisPayrollRun::query()->create(['bulan' => '2026-11', 'status' => 'TERKUNCI']);

    test()->postJson("/api/v1/hris/klaim/{$tungguKepala->id}/kepala",
        ['status' => 'DISETUJUI', 'nota' => 'ok'], klaimHead())
        ->assertStatus(409)->assertJsonPath('error.code', 'run_terkunci');
    // HR half runs service-level: this test's single HTTP identity is
    // already the head (the guard caches its user per test).
    hrisMakeHr('u-admin');
    try {
        app(HrisKlaimService::class)->putuskanHr(hrisMe('u-admin'), $tungguHr, 'DISETUJUI', 'acc');
        test()->fail('HR boleh mengesahkan saat run terkunci');
    } catch (HrisError $e) {
        expect($e->errorCode)->toBe('run_terkunci');
        expect($e->status)->toBe(409);
    }
});

it('plafon turun ditolak saat settlement HR, tolak tetap bisa', function () {
    $crew = klaimSiap();
    $row = klaimAjukan($crew, ['nominal' => 2500000]);
    app(HrisKlaimService::class)->putuskanKepala(hrisMe('u-arif'), $row, 'DISETUJUI', 'ok');
    app(HrisPayrollStrukturService::class)->simpanPengaturan(['plafonKlaim' => 2000000], 'test');

    test()->postJson("/api/v1/hris/klaim/{$row->id}/hr",
        ['status' => 'DISETUJUI', 'nota' => 'acc'], klaimHr())
        ->assertStatus(422)->assertJsonPath('error.code', 'plafon_terlampaui');

    // Rejecting pays nothing, so the lowered plafon does not block it.
    test()->postJson("/api/v1/hris/klaim/{$row->id}/hr",
        ['status' => 'DITOLAK', 'nota' => 'hemat'], klaimHr())
        ->assertOk()->assertJsonPath('data.status', 'DITOLAK');
});

// ------------------------------------------------------------- list reads

it('lists own claims under saya and one run month for HR', function () {
    $crew = klaimSiap();
    klaimAjukan($crew, ['tanggal' => '2026-11-05']);
    klaimAjukan($crew, ['tanggal' => '2026-12-01', 'idempotency_key' => 'k-des']);

    expect(array_column($this->getJson('/api/v1/hris/klaim/saya', klaimCrew($crew))->assertOk()->json('data'), 'tanggal'))
        ->toBe(['2026-12-01', '2026-11-05']);
    $this->getJson('/api/v1/hris/klaim?bulan=2026-11', klaimCrew($crew))->assertStatus(403);
    $this->app['auth']->forgetGuards();

    expect(array_column($this->getJson('/api/v1/hris/klaim?bulan=2026-11', klaimHr())->assertOk()->json('data'), 'tanggal'))
        ->toBe(['2026-11-05']);
});

it('scopes the claim list to the divisions a Kepala Divisi heads', function () {
    $crew = klaimSiap();
    klaimAjukan($crew);

    $data = $this->getJson('/api/v1/hris/klaim?bulan=2026-11', klaimHead())->assertOk()->json('data');
    expect(array_column($data, 'user_id'))->toBe([$crew]);
});

// ------------------------------------------------------- per-kategori plafon

it('checks the plafon per kategori when settings hold a map', function () {
    $crew = klaimSiap();
    app(HrisPayrollStrukturService::class)->simpanPengaturan(['plafonKlaim' => ['BBM' => 300000, 'parkir' => 100000]], 'test');

    klaimAjukan($crew, ['nominal' => 250000]);
    // Parkir has its own budget: the BBM filing does not eat it.
    klaimAjukan($crew, ['kategori' => 'parkir', 'nominal' => 100000]);

    $this->postJson('/api/v1/hris/klaim', klaimBadan(['nominal' => 60000]), klaimCrew($crew))
        ->assertStatus(422)->assertJsonPath('error.code', 'plafon_terlampaui');
});

it('refuses a kategori without a plafon in the map and an unknown map key', function () {
    $crew = klaimSiap();
    app(HrisPayrollStrukturService::class)->simpanPengaturan(['plafonKlaim' => ['BBM' => 300000]], 'test');

    $this->postJson('/api/v1/hris/klaim', klaimBadan(['kategori' => 'medis', 'nominal' => 1000]), klaimCrew($crew))
        ->assertStatus(422)->assertJsonPath('error.code', 'plafon_terlampaui');

    expect(fn () => app(HrisPayrollStrukturService::class)->simpanPengaturan(['plafonKlaim' => ['bensin' => 1]], 'test'))
        ->toThrow(HrisError::class);
});

it('serves crew forms their settings subset without tax tables', function () {
    $crew = klaimSiap();
    app(HrisPayrollStrukturService::class)->simpanPengaturan(['plafonKlaim' => ['BBM' => 300000]], 'test');

    $d = $this->getJson('/api/v1/hris/payroll/pengaturan/kru', klaimCrew($crew))->assertOk()->json('data');

    expect($d['plafonKlaim'])->toBe(['BBM' => 300000]);
    expect($d)->toHaveKey('overtimeLeaveBerlakuBulan');
    expect($d)->not->toHaveKeys(['terPerTahun', 'bpjsPerTahun', 'dendaProbation']);
});

// ---------------------------------------------------------------- foto struk

it('menyimpan foto struk di disk privat tanpa membocorkan path-nya', function () {
    $crew = klaimSiap();

    $data = test()->postJson('/api/v1/hris/klaim', klaimBadan(), klaimCrew($crew))->assertCreated()->json('data');

    expect($data['ada_struk'])->toBeTrue()
        ->and($data['struk_url'])->toBe("/api/v1/hris/klaim/{$data['id']}/struk")
        ->and($data)->not->toHaveKeys(['struk_path', 'struk_sha256']);
    $row = HrisKlaim::query()->findOrFail($data['id']);
    expect($row->struk_mime)->toBe('image/jpeg');
    Storage::disk('local')->assertExists('hris-struk/'.$row->struk_path);
});

it('menolak nama berkas tanpa foto dan isi yang bukan JPG atau PNG', function () {
    $crew = klaimSiap();
    $h = klaimCrew($crew);

    test()->postJson('/api/v1/hris/klaim',
        ['tanggal' => '2026-11-05', 'kategori' => 'BBM', 'nominal' => 250000, 'struk_nama' => 'struk.jpg'], $h)
        ->assertStatus(422)->assertJsonPath('error.message', 'Foto struk wajib dilampirkan.');

    foreach ([
        'data:image/jpeg;base64,'.base64_encode('<html><script>alert(1)</script>'),
        base64_encode("%PDF-1.4\n%uji\n"),
    ] as $palsu) {
        test()->postJson('/api/v1/hris/klaim', klaimBadan(['struk' => $palsu]), $h)
            ->assertStatus(422)->assertJsonPath('error.message', 'Foto struk harus JPG atau PNG.');
    }
    test()->postJson('/api/v1/hris/klaim', klaimBadan(['struk' => 'bukan base64!!']), $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    expect(Storage::disk('local')->allFiles('hris-struk'))->toBe([]);
});

it('tayang ulang tidak menyimpan foto kedua, foto berbeda dengan kunci sama bentrok', function () {
    $crew = klaimSiap();
    $h = klaimCrew($crew);
    $badan = klaimBadan(['idempotency_key' => 'foto-1']);

    test()->postJson('/api/v1/hris/klaim', $badan, $h)->assertCreated();
    test()->postJson('/api/v1/hris/klaim', $badan, $h)->assertOk();
    expect(Storage::disk('local')->allFiles('hris-struk'))->toHaveCount(1);

    test()->postJson('/api/v1/hris/klaim',
        array_merge($badan, ['struk' => base64_encode("\xFF\xD8\xFF\xE0foto-lain\xFF\xD9")]), $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_bentrok');
    expect(Storage::disk('local')->allFiles('hris-struk'))->toHaveCount(1);
});

it('membatasi klaim menunggu yang berfoto per orang', function () {
    $crew = klaimSiap();
    foreach (range(1, HrisKlaimService::MAKS_STRUK_MENUNGGU) as $i) {
        HrisKlaim::query()->create(['user_id' => $crew, 'kategori' => 'BBM', 'nominal' => 1, 'struk_nama' => 's.jpg',
            'struk_path' => "lama-{$i}.jpg", 'tanggal' => '2026-11-05', 'status' => HrisKlaimService::MENUNGGU_KEPALA]);
    }

    test()->postJson('/api/v1/hris/klaim', klaimBadan(), klaimCrew($crew))
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    expect(Storage::disk('local')->allFiles('hris-struk'))->toBe([]);
});

it('pemilik membuka struknya sendiri tanpa jejak audit', function () {
    $crew = klaimSiap();
    $row = klaimAjukan($crew);

    $res = $this->get("/api/v1/hris/klaim/{$row->id}/struk", klaimCrew($crew))->assertOk();
    $res->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $res->headers->get('Cache-Control'))->toContain('no-store');
    expect(DB::connection('core')->table('hris_audit')->where('aksi', 'struk_klaim_dibuka')->count())->toBe(0);
});

it('kepala divisinya dan HR membuka struk, tercatat di audit', function () {
    $crew = klaimSiap();
    $row = klaimAjukan($crew);

    $this->get("/api/v1/hris/klaim/{$row->id}/struk", klaimHead())->assertOk();
    $this->app['auth']->forgetGuards();
    $this->get("/api/v1/hris/klaim/{$row->id}/struk", klaimHr())->assertOk();

    expect(DB::connection('core')->table('hris_audit')->where('aksi', 'struk_klaim_dibuka')->count())->toBe(2);
});

it('kru lain dan kepala divisi lain tidak bisa membuka struk', function () {
    $crew = klaimSiap();
    $milikKru = klaimAjukan($crew);
    $milikLain = klaimAjukan('u-dwipa');

    $this->get("/api/v1/hris/klaim/{$milikKru->id}/struk", klaimCrew('u-dwipa'))
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
    $this->app['auth']->forgetGuards();
    $this->get("/api/v1/hris/klaim/{$milikLain->id}/struk", klaimHead())
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
});

it('klaim lama tanpa foto menjawab ada_struk false dan 404', function () {
    $crew = klaimSiap();
    $lama = HrisKlaim::query()->create(['user_id' => $crew, 'kategori' => 'BBM', 'nominal' => 1000, 'struk_nama' => 'lama.jpg',
        'tanggal' => '2026-11-05', 'status' => HrisKlaimService::MENUNGGU_KEPALA]);

    $data = $this->getJson('/api/v1/hris/klaim/saya', klaimCrew($crew))->assertOk()->json('data.0');
    expect($data['ada_struk'])->toBeFalse()->and($data['struk_url'])->toBeNull();
    $this->get("/api/v1/hris/klaim/{$lama->id}/struk", klaimCrew($crew))
        ->assertNotFound()->assertJsonPath('error.code', 'not_found');
});
