<?php

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKaryawanRiwayat;
use App\Modules\Hris\Models\HrisKontrak;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisKaryawanService;
use App\Modules\Hris\Services\HrisKontrakService;
use App\Modules\Hris\Services\HrisMasterBawaan;
use App\Modules\Hris\Services\HrisPerhatianService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';

/*
 * F13: employee contracts. Rules (sync to hris_karyawan, no backfill, the
 * profil entry, PKWT 5-year flags, keluar/batalKeluar, files and the crew
 * self-service) plus every HR perhatian item. One HTTP identity per test;
 * other actors go through the services.
 */

beforeEach(fn () => Storage::fake('local'));

/** A bare Karyawan record (no import: the test owns every row of hris_karyawan). */
function kontrakKaryawan(string $uid = 'u-yuzaalfarel', array $over = []): HrisKaryawan
{
    return HrisKaryawan::query()->updateOrCreate(['user_id' => $uid], $over);
}

/** Put the Karyawan in the bar Divisi, headed by u-arif, so a Kepala can see them. */
function kontrakDiBar(string $uid): void
{
    app(HrisMasterBawaan::class)->pastikan();
    HrisKaryawan::query()->where('user_id', $uid)->update(['divisi_id' => HrisDivisi::query()->where('kode', 'bar')->value('id')]);
}

function kontrakHr(): array
{
    hrisMakeHr('u-admin');

    return ['Authorization' => 'Bearer '.hrisToken('u-admin')];
}

/** Today +/- days, as Y-m-d (WIB, same clock as the service). */
function kontrakTgl(int $hari = 0): string
{
    return CarbonImmutable::parse(hrisToday())->addDays($hari)->format('Y-m-d');
}

function kontrakBuat(string $uid, string $jenis, string $mulai, ?string $akhir, array $over = []): array
{
    return app(HrisKontrakService::class)
        ->buat($uid, ['jenis' => $jenis, 'mulai' => $mulai, 'akhir' => $akhir] + $over, null, 'Tester');
}

function kontrakPdf(string $nama = 'kontrak.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($nama, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
}

function kontrakJpg(string $nama = 'scan.jpg'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($nama, "\xFF\xD8\xFF\xE0test-jpeg\xFF\xD9");
}

function kontrakUrl(string $uid = 'u-yuzaalfarel'): string
{
    return "/api/v1/hris/kelola/karyawan/{$uid}/kontrak";
}

// ------------------------------------------------------------ create & rules

it('creates a contract, syncs the Karyawan columns and writes riwayat', function () {
    kontrakKaryawan();
    $h = kontrakHr();

    $d = test()->postJson(kontrakUrl(), ['jenis' => 'PKWT', 'mulai' => kontrakTgl(-10), 'akhir' => kontrakTgl(80),
        'catatan' => 'Catatan HR'], $h)->assertCreated()->json('data');

    expect($d['sumber'])->toBe('kontrak')->and($d['jenis'])->toBe('PKWT')->and($d['status'])->toBe('AKTIF')
        ->and($d['sisa_hari'])->toBe(80)->and($d['catatan'])->toBe('Catatan HR')->and($d['berkas'])->toBeNull();
    $k = HrisKaryawan::query()->where('user_id', 'u-yuzaalfarel')->first();
    expect($k->status_kerja)->toBe('KONTRAK')->and($k->akhir_kontrak->format('Y-m-d'))->toBe(kontrakTgl(80));
    expect(HrisKaryawanRiwayat::query()->where('karyawan_id', $k->id)
        ->where('kolom', 'status_kerja')->count())->toBe(1);
    expect(HrisAudit::query()->where('aksi', 'kontrak_dibuat')->where('ref_id', $d['id'])->exists())->toBeTrue();
});

it('syncs each jenis into status_kerja and the right end date', function () {
    kontrakKaryawan('u-yuzaalfarel', ['akhir_percobaan' => '2026-01-15']);

    kontrakBuat('u-yuzaalfarel', 'PROBATION', kontrakTgl(-60), kontrakTgl(-31));
    $k = fn () => HrisKaryawan::query()->where('user_id', 'u-yuzaalfarel')->first();
    expect($k()->status_kerja)->toBe('PROBATION')->and($k()->akhir_percobaan->format('Y-m-d'))->toBe(kontrakTgl(-31));

    kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-30), kontrakTgl(100));
    // akhir_percobaan is left alone once the current contract is not PROBATION.
    expect($k()->status_kerja)->toBe('KONTRAK')->and($k()->akhir_kontrak->format('Y-m-d'))->toBe(kontrakTgl(100))
        ->and($k()->akhir_percobaan->format('Y-m-d'))->toBe(kontrakTgl(-31));

    kontrakBuat('u-yuzaalfarel', 'PKWTT', kontrakTgl(101), null);
    // Still PKWT: the PKWTT row starts in the future.
    expect($k()->status_kerja)->toBe('KONTRAK');

    app(HrisKontrakService::class)->sinkronHarian(kontrakTgl(101), 'test');
    expect($k()->status_kerja)->toBe('TETAP')->and($k()->akhir_kontrak)->toBeNull();
});

it('syncs MAGANG with its end date', function () {
    kontrakKaryawan();
    kontrakBuat('u-yuzaalfarel', 'MAGANG', kontrakTgl(-5), kontrakTgl(60));
    $k = HrisKaryawan::query()->where('user_id', 'u-yuzaalfarel')->first();

    expect($k->status_kerja)->toBe('MAGANG')->and($k->akhir_kontrak->format('Y-m-d'))->toBe(kontrakTgl(60));
});

it('validates dates, jenis and PKWTT without an end date', function () {
    kontrakKaryawan();
    $h = kontrakHr();
    $post = fn (array $b) => test()->postJson(kontrakUrl(), $b, $h);

    $post(['jenis' => 'PKWTT', 'mulai' => kontrakTgl(0), 'akhir' => kontrakTgl(30)])->assertStatus(422)
        ->assertJsonPath('error.message', 'Kontrak tetap (PKWTT) tidak punya tanggal akhir.');
    $post(['jenis' => 'PKWT', 'mulai' => kontrakTgl(0)])->assertStatus(422)
        ->assertJsonPath('error.message', 'Tanggal akhir wajib diisi (YYYY-MM-DD) untuk jenis ini.');
    $post(['jenis' => 'PKWT', 'mulai' => kontrakTgl(10), 'akhir' => kontrakTgl(5)])->assertStatus(422)
        ->assertJsonPath('error.message', 'Tanggal akhir tidak boleh sebelum tanggal mulai.');
    $post(['jenis' => 'PKWT', 'mulai' => 'besok', 'akhir' => kontrakTgl(5)])->assertStatus(422);
    $post(['jenis' => 'TETAP', 'mulai' => kontrakTgl(0), 'akhir' => null])->assertStatus(422)
        ->assertJsonPath('error.message', 'Jenis harus PROBATION, PKWT, PKWTT atau MAGANG.');
    $post(['jenis' => 'PKWTT', 'mulai' => kontrakTgl(0)])->assertCreated()->assertJsonPath('data.akhir', null);
});

it('refuses overlapping contracts but allows touching ones and re-using a cancelled period', function () {
    kontrakKaryawan();
    $h = kontrakHr();
    $a = kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-20), kontrakTgl(10));

    test()->postJson(kontrakUrl(), ['jenis' => 'PKWT', 'mulai' => kontrakTgl(10), 'akhir' => kontrakTgl(40)], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'kontrak_tumpang_tindih');
    test()->postJson(kontrakUrl(), ['jenis' => 'PKWT', 'mulai' => kontrakTgl(-30), 'akhir' => kontrakTgl(-20)], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'kontrak_tumpang_tindih');
    // An open-ended contract overlaps anything after it.
    kontrakBuat('u-yuzaalfarel', 'PKWTT', kontrakTgl(11), null);
    expect(fn () => kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(500), kontrakTgl(530)))->toThrow(HrisError::class);

    // Cancelled rows do not count.
    app(HrisKontrakService::class)->batal($a['id'], 'Salah input', 'Tester');
    expect(kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-20), kontrakTgl(10))['jenis'])->toBe('PKWT');
});

it('settles the previous contract automatically when a later one starts', function () {
    kontrakKaryawan();
    $a = kontrakBuat('u-yuzaalfarel', 'PROBATION', kontrakTgl(-60), kontrakTgl(-31));
    $b = kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-30), kontrakTgl(60));
    $c = kontrakBuat('u-yuzaalfarel', 'PKWTT', kontrakTgl(61), null);

    $a = HrisKontrak::query()->find($a['id']);
    $b = HrisKontrak::query()->find($b['id']);
    expect($a->keputusan)->toBe('DIPERPANJANG')->and($a->diputus_oleh)->toBe('Tester')->and($a->diputus_at)->not->toBeNull()
        ->and($b->keputusan)->toBe('DIANGKAT');
    expect(HrisKontrak::query()->find($c['id'])->keputusan)->toBeNull();
});

it('does not overwrite a decision that already exists', function () {
    kontrakKaryawan();
    $a = kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-60), kontrakTgl(-31));
    HrisKontrak::query()->find($a['id'])->update(['keputusan' => 'DIAKHIRI']);
    kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-30), kontrakTgl(60));

    expect(HrisKontrak::query()->find($a['id'])->keputusan)->toBe('DIAKHIRI');
});

it('updates dates and notes, replaces the file, and re-syncs', function () {
    kontrakKaryawan();
    $h = kontrakHr();
    $row = test()->post(kontrakUrl(), ['jenis' => 'PKWT', 'mulai' => kontrakTgl(-10), 'akhir' => kontrakTgl(80), 'berkas' => kontrakPdf()], $h)
        ->assertCreated()->json('data');
    $lama = HrisKontrak::query()->find($row['id'])->berkas_path;
    Storage::disk('local')->assertExists('hris-kontrak/'.$lama);

    // PATCH with a file is multipart: PHP only parses uploads on POST, so it travels as POST + _method.
    $d = test()->post("/api/v1/hris/kelola/kontrak/{$row['id']}", ['_method' => 'PATCH', 'akhir' => kontrakTgl(120),
        'catatan' => 'Diperbarui', 'berkas' => kontrakJpg()], $h)->assertOk()->json('data');

    expect($d['akhir'])->toBe(kontrakTgl(120))->and($d['catatan'])->toBe('Diperbarui')
        ->and($d['berkas']['mime'])->toBe('image/jpeg')->and($d['berkas']['nama'])->toBe('scan.jpg');
    Storage::disk('local')->assertMissing('hris-kontrak/'.$lama);
    expect(HrisKaryawan::query()->where('user_id', 'u-yuzaalfarel')->first()->akhir_kontrak->format('Y-m-d'))->toBe(kontrakTgl(120));

    test()->patchJson("/api/v1/hris/kelola/kontrak/{$row['id']}", ['akhir' => null], $h)->assertStatus(422);
    test()->patchJson("/api/v1/hris/kelola/kontrak/{$row['id']}", ['akhir' => kontrakTgl(-20)], $h)->assertStatus(422);
});

it('cancels softly, re-syncs from the next contract and makes the row read-only', function () {
    kontrakKaryawan();
    $a = kontrakBuat('u-yuzaalfarel', 'PROBATION', kontrakTgl(-60), kontrakTgl(-31));
    $b = kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-30), kontrakTgl(60));
    $h = kontrakHr();
    $k = fn () => HrisKaryawan::query()->where('user_id', 'u-yuzaalfarel')->first();
    expect($k()->status_kerja)->toBe('KONTRAK');

    test()->postJson("/api/v1/hris/kelola/kontrak/{$b['id']}/batal", [], $h)->assertStatus(422);
    $d = test()->postJson("/api/v1/hris/kelola/kontrak/{$b['id']}/batal", ['alasan' => 'Salah input'], $h)
        ->assertOk()->json('data');

    expect($d['status'])->toBe('DIBATALKAN')->and($d['alasan_batal'])->toBe('Salah input')->and($d['dibatalkan_oleh'])->not->toBeNull();
    // Falls back to the probation row, whose automatic decision is withdrawn too.
    expect($k()->status_kerja)->toBe('PROBATION')->and($k()->akhir_percobaan->format('Y-m-d'))->toBe(kontrakTgl(-31));
    expect(HrisKontrak::query()->find($a['id'])->keputusan)->toBeNull();
    expect(HrisKontrak::query()->find($b['id']))->not->toBeNull();

    test()->patchJson("/api/v1/hris/kelola/kontrak/{$b['id']}", ['catatan' => 'x'], $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'kontrak_dibatalkan');
    test()->postJson("/api/v1/hris/kelola/kontrak/{$b['id']}/batal", ['alasan' => 'lagi'], $h)->assertStatus(409);
});

// ------------------------------------------------------------------ reading

it('lists newest first with status, sisa_hari and meta for HR', function () {
    kontrakKaryawan();
    kontrakDiBar('u-yuzaalfarel');
    kontrakBuat('u-yuzaalfarel', 'PROBATION', kontrakTgl(-90), kontrakTgl(-61), ['catatan' => 'rahasia']);
    $b = kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-60), kontrakTgl(10));
    kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(11), kontrakTgl(100));
    $x = kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(200), kontrakTgl(210));
    app(HrisKontrakService::class)->batal($x['id'], 'Batal', 'Tester');

    $res = test()->getJson(kontrakUrl(), kontrakHr())->assertOk();
    $rows = collect($res->json('data'));
    expect($rows->pluck('status')->all())->toBe(['DIBATALKAN', 'AKAN_DATANG', 'AKTIF', 'SELESAI'])
        ->and($res->json('meta.aktif_id'))->toBe($b['id']);
    expect($rows->firstWhere('status', 'AKTIF')['sisa_hari'])->toBe(10);
});

it('shows HR the cancelled rows and the full shape', function () {
    kontrakKaryawan();
    $a = kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-60), kontrakTgl(10), ['catatan' => 'rahasia']);
    app(HrisKontrakService::class)->batal($a['id'], 'Batal', 'Tester');

    $rows = test()->getJson(kontrakUrl(), kontrakHr())->assertOk()->json('data');

    // Cancelling the only row leaves its synced columns behind, so the profil entry shows first.
    $batal = collect($rows)->firstWhere('sumber', 'kontrak');
    expect($rows)->toHaveCount(2)->and($rows[0]['sumber'])->toBe('profil')
        ->and($batal['status'])->toBe('DIBATALKAN')->and($batal['catatan'])->toBe('rahasia')->and($batal['dibuat_oleh'])->toBe('Tester');
});

it('keeps crew and strangers out of the kelola kontrak endpoints', function () {
    kontrakKaryawan();
    kontrakKaryawan('u-adit');
    kontrakDiBar('u-yuzaalfarel');
    $row = kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-10), kontrakTgl(80));

    $h = ['Authorization' => 'Bearer '.hrisToken('u-arif')]; // Kepala of bar: contracts are HR only
    test()->getJson(kontrakUrl('u-yuzaalfarel'), $h)->assertStatus(403);
    test()->getJson(kontrakUrl('u-adit'), $h)->assertStatus(403);
    test()->get("/api/v1/hris/kelola/kontrak/{$row['id']}/berkas", $h)->assertStatus(403);
    test()->postJson(kontrakUrl(), ['jenis' => 'PKWTT', 'mulai' => kontrakTgl(100)], $h)->assertStatus(403);
    test()->patchJson("/api/v1/hris/kelola/kontrak/{$row['id']}", ['catatan' => 'x'], $h)->assertStatus(403);
    test()->postJson("/api/v1/hris/kelola/kontrak/{$row['id']}/batal", ['alasan' => 'x'], $h)->assertStatus(403);
});

it('shows crew nothing in kelola', function () {
    kontrakKaryawan();
    $h = ['Authorization' => 'Bearer '.hrisToken('u-yuzaalfarel')];

    test()->getJson(kontrakUrl(), $h)->assertStatus(403);
});

it('answers 404 for a missing Karyawan', function () {
    test()->getJson(kontrakUrl('u-tidak-ada'), kontrakHr())->assertStatus(404);
});

// ------------------------------------------------------- profil (no backfill)

it('synthesizes one read-only entry from the profile columns without writing rows', function () {
    kontrakKaryawan('u-yuzaalfarel', ['status_kerja' => 'KONTRAK', 'tanggal_gabung' => '2026-01-05', 'akhir_kontrak' => kontrakTgl(20)]);

    $res = test()->getJson(kontrakUrl(), kontrakHr())->assertOk();
    $e = $res->json('data.0');

    expect($res->json('data'))->toHaveCount(1)
        ->and($e)->toMatchArray(['id' => null, 'sumber' => 'profil', 'jenis' => 'PKWT', 'mulai' => '2026-01-05',
            'akhir' => kontrakTgl(20), 'sisa_hari' => 20, 'status' => 'AKTIF', 'berkas' => null])
        ->and(HrisKontrak::query()->count())->toBe(0);
    expect($res->json('meta.aktif_id'))->toBeNull();
});

it('maps the profile status to a jenis and omits the entry when status_kerja is empty', function () {
    foreach (['PROBATION' => ['PROBATION', 'akhir_percobaan'], 'TETAP' => ['PKWTT', null], 'MAGANG' => ['MAGANG', 'akhir_kontrak']] as $status => [$jenis, $kol]) {
        kontrakKaryawan('u-yuzaalfarel', array_merge(['status_kerja' => $status, 'akhir_percobaan' => null, 'akhir_kontrak' => null],
            $kol ? [$kol => kontrakTgl(9)] : []));
        $e = app(HrisKontrakService::class)->riwayat('u-yuzaalfarel', true)['data'][0];
        expect($e['jenis'])->toBe($jenis)->and($e['akhir'])->toBe($kol ? kontrakTgl(9) : null);
    }
    kontrakKaryawan('u-yuzaalfarel', ['status_kerja' => null]);
    expect(app(HrisKontrakService::class)->riwayat('u-yuzaalfarel', true)['data'])->toBe([]);
});

it('stops synthesizing once a stored row exists', function () {
    kontrakKaryawan('u-yuzaalfarel', ['status_kerja' => 'TETAP']);
    kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-5), kontrakTgl(50));

    $rows = test()->getJson(kontrakUrl(), kontrakHr())->assertOk()->json('data');

    expect($rows)->toHaveCount(1)->and($rows[0]['sumber'])->toBe('kontrak');
});

// --------------------------------------------------------- kontrak_dikelola

it('refuses to change status and contract dates on PATCH karyawan once contracts exist', function () {
    kontrakKaryawan('u-yuzaalfarel', ['status_kerja' => 'TETAP']);
    kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-5), kontrakTgl(50));
    $h = kontrakHr();
    $url = '/api/v1/hris/kelola/karyawan/u-yuzaalfarel';

    foreach ([['status_kerja' => 'TETAP'], ['akhir_kontrak' => kontrakTgl(99)], ['akhir_percobaan' => kontrakTgl(9)]] as $body) {
        test()->patchJson($url, $body, $h)->assertStatus(422)->assertJsonPath('error.code', 'kontrak_dikelola')
            ->assertJsonPath('error.message', 'Status kerja dan tanggal kontrak diubah lewat tab Kontrak.');
    }
});

it('lets unchanged values pass on PATCH karyawan and still edits other fields', function () {
    kontrakKaryawan('u-yuzaalfarel', ['status_kerja' => 'TETAP']);
    kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-5), kontrakTgl(50));
    $h = kontrakHr();

    // The web form resends the whole record.
    $d = test()->patchJson('/api/v1/hris/kelola/karyawan/u-yuzaalfarel', [
        'status_kerja' => 'KONTRAK', 'akhir_kontrak' => kontrakTgl(50), 'akhir_percobaan' => null, 'alamat' => 'Jl. Baru 1',
    ], $h)->assertOk()->json('data');

    expect($d['alamat'])->toBe('Jl. Baru 1')->and($d['status_kerja'])->toBe('KONTRAK');
});

it('still accepts status changes for an employee without contract rows or with only cancelled ones', function () {
    kontrakKaryawan('u-yuzaalfarel', ['status_kerja' => 'PROBATION']);
    $h = kontrakHr();
    $url = '/api/v1/hris/kelola/karyawan/u-yuzaalfarel';

    test()->patchJson($url, ['status_kerja' => 'TETAP'], $h)->assertOk();
    $a = kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-5), kontrakTgl(50));
    app(HrisKontrakService::class)->batal($a['id'], 'Salah', 'Tester');
    // Hmm: the cancel left the columns as the contract wrote them; with no live row HR may edit again.
    test()->patchJson($url, ['status_kerja' => 'MAGANG'], $h)->assertOk()->assertJsonPath('data.status_kerja', 'MAGANG');
});

it('lets the Talenta importer leave an employee with contracts untouched', function () {
    kontrakKaryawan('u-yuzaalfarel', ['status_kerja' => 'TETAP']);
    kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-5), kontrakTgl(50));
    $sebelum = HrisKaryawan::query()->where('user_id', 'u-yuzaalfarel')->first()->only(['status_kerja', 'akhir_kontrak', 'akhir_percobaan', 'version']);

    app(HrisImporKaryawanService::class)->impor('test');

    expect(HrisKaryawan::query()->where('user_id', 'u-yuzaalfarel')->first()->only(['status_kerja', 'akhir_kontrak', 'akhir_percobaan', 'version']))
        ->toEqual($sebelum);
});

// ------------------------------------------------------------- PKWT 5 years

it('totals PKWT days over non-cancelled PKWT rows and raises the flags', function () {
    kontrakKaryawan();
    $svc = app(HrisKontrakService::class);
    kontrakBuat('u-yuzaalfarel', 'PROBATION', '2018-12-01', '2018-12-31'); // not PKWT
    kontrakBuat('u-yuzaalfarel', 'PKWT', '2019-01-01', '2019-12-31'); // 365
    expect($svc->totalPkwt('u-yuzaalfarel'))->toBe(['pkwt_total_hari' => 365, 'pkwt_mendekati_batas' => false, 'pkwt_lewat_batas' => false]);

    kontrakBuat('u-yuzaalfarel', 'PKWT', '2020-01-01', '2022-05-30'); // 881 days
    kontrakBuat('u-yuzaalfarel', 'PKWT', '2022-06-01', '2023-12-15'); // 563 days -> 1809
    $t = $svc->totalPkwt('u-yuzaalfarel');
    expect($t['pkwt_total_hari'])->toBe(1809)->and($t['pkwt_mendekati_batas'])->toBeTrue()->and($t['pkwt_lewat_batas'])->toBeFalse();

    $x = kontrakBuat('u-yuzaalfarel', 'PKWT', '2023-12-16', '2023-12-31'); // 16 -> 1825 exactly: not over
    expect($svc->totalPkwt('u-yuzaalfarel')['pkwt_lewat_batas'])->toBeFalse();
    kontrakBuat('u-yuzaalfarel', 'PKWT', '2024-01-01', '2024-01-01'); // +1 -> 1826
    expect($svc->totalPkwt('u-yuzaalfarel'))->toMatchArray(['pkwt_total_hari' => 1826, 'pkwt_lewat_batas' => true]);

    $svc->batal($x['id'], 'Salah', 'Tester');
    expect($svc->totalPkwt('u-yuzaalfarel'))->toMatchArray(['pkwt_total_hari' => 1810, 'pkwt_lewat_batas' => false]);
});

it('flags the near-limit boundary at 5*365-90 days and exposes it in the list meta', function () {
    kontrakKaryawan();
    kontrakBuat('u-yuzaalfarel', 'PKWT', '2020-01-01', '2024-12-31'); // 1827 days
    $res = test()->getJson(kontrakUrl(), kontrakHr())->assertOk();
    expect($res->json('meta.pkwt_total_hari'))->toBe(1827)->and($res->json('meta.pkwt_lewat_batas'))->toBeTrue();

    HrisKontrak::query()->delete();
    kontrakBuat('u-yuzaalfarel', 'PKWT', '2020-01-01', '2024-09-30'); // 1735 days exactly: near, not over
    $res = test()->getJson(kontrakUrl(), kontrakHr())->assertOk();
    expect($res->json('meta.pkwt_total_hari'))->toBe(1735)->and($res->json('meta.pkwt_mendekati_batas'))->toBeTrue()
        ->and($res->json('meta.pkwt_lewat_batas'))->toBeFalse();

    HrisKontrak::query()->delete();
    kontrakBuat('u-yuzaalfarel', 'PKWT', '2020-01-01', '2024-09-29'); // 1734
    expect(test()->getJson(kontrakUrl(), kontrakHr())->json('meta.pkwt_mendekati_batas'))->toBeFalse();
});

// -------------------------------------------------------------- keluar flow

it('marks the current contract DIAKHIRI on keluar KONTRAK_HABIS and clears it on batalKeluar', function () {
    kontrakKaryawan();
    $row = kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-30), kontrakTgl(60));
    $svc = app(HrisKaryawanService::class);

    $svc->keluar('u-yuzaalfarel', ['tanggal' => '2099-01-31', 'alasan' => 'KONTRAK_HABIS'], 'Tester');
    $r = HrisKontrak::query()->find($row['id']);
    expect($r->keputusan)->toBe('DIAKHIRI')->and($r->diputus_oleh)->toBe('Tester')->and($r->diputus_at)->not->toBeNull();

    $svc->batalKeluar('u-yuzaalfarel', 'Tester');
    $r = HrisKontrak::query()->find($row['id']);
    expect($r->keputusan)->toBeNull()->and($r->diputus_at)->toBeNull();
});

it('leaves contracts alone for other exit reasons and keeps an earlier decision', function () {
    kontrakKaryawan();
    $row = kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-30), kontrakTgl(60));
    $svc = app(HrisKaryawanService::class);

    $svc->keluar('u-yuzaalfarel', ['tanggal' => '2099-01-31', 'alasan' => 'RESIGN'], 'Tester');
    expect(HrisKontrak::query()->find($row['id'])->keputusan)->toBeNull();
    $svc->batalKeluar('u-yuzaalfarel', 'Tester');

    HrisKontrak::query()->find($row['id'])->update(['keputusan' => 'DIPERPANJANG']);
    $svc->keluar('u-yuzaalfarel', ['tanggal' => '2099-01-31', 'alasan' => 'KONTRAK_HABIS'], 'Tester');
    expect(HrisKontrak::query()->find($row['id'])->keputusan)->toBe('DIPERPANJANG');
    expect((int) app(AccountRepository::class)->userById('u-yuzaalfarel')['active'])->toBe(1);
});

// ---------------------------------------------------------------- files

it('rejects a wrong type, an oversize file and a non-file berkas', function () {
    kontrakKaryawan();
    $h = kontrakHr();
    $post = fn (array $extra) => test()->post(kontrakUrl(), ['jenis' => 'PKWT', 'mulai' => kontrakTgl(0), 'akhir' => kontrakTgl(30)] + $extra, $h);

    // Content is sniffed: a .pdf name over text bytes is refused.
    $post(['berkas' => UploadedFile::fake()->createWithContent('palsu.pdf', 'hanya teks biasa')])
        ->assertStatus(422)->assertJsonPath('error.code', 'berkas_tipe_salah')
        ->assertJsonPath('error.message', 'Berkas harus PDF, JPG atau PNG.');
    $post(['berkas' => UploadedFile::fake()->create('besar.pdf', 10241, 'application/pdf')])
        ->assertStatus(422)->assertJsonPath('error.code', 'berkas_terlalu_besar');
    $post(['berkas' => 'bukan file'])->assertStatus(422)->assertJsonPath('error.code', 'berkas_tidak_valid');
    expect(Storage::disk('local')->allFiles('hris-kontrak'))->toBe([])->and(HrisKontrak::query()->count())->toBe(0);

    $post(['berkas' => kontrakPdf()])->assertCreated();
    expect(Storage::disk('local')->allFiles('hris-kontrak'))->toHaveCount(1);
});

it('serves the file to HR with a protected download and 404s without one', function () {
    kontrakKaryawan();
    $h = kontrakHr();
    $id = test()->post(kontrakUrl(), ['jenis' => 'PKWT', 'mulai' => kontrakTgl(0), 'akhir' => kontrakTgl(30), 'berkas' => kontrakPdf('sk.pdf')], $h)
        ->assertCreated()->json('data.id');

    $res = test()->get("/api/v1/hris/kelola/kontrak/{$id}/berkas", $h)->assertOk();
    expect($res->headers->get('content-type'))->toContain('application/pdf')
        ->and($res->headers->get('cache-control'))->toContain('no-store')
        ->and($res->headers->get('x-content-type-options'))->toBe('nosniff');
    expect(HrisAudit::query()->where('aksi', 'kontrak_berkas_dibuka')->count())->toBe(1);

    $tanpa = kontrakBuat('u-yuzaalfarel', 'PKWTT', kontrakTgl(31), null);
    test()->getJson("/api/v1/hris/kelola/kontrak/{$tanpa['id']}/berkas", $h)->assertStatus(404);
});

it('never leaks the stored path or hash', function () {
    kontrakKaryawan();
    $d = test()->post(kontrakUrl(), ['jenis' => 'PKWT', 'mulai' => kontrakTgl(0), 'akhir' => kontrakTgl(30), 'berkas' => kontrakPdf()], kontrakHr())
        ->assertCreated()->json('data');

    expect($d['berkas'])->toHaveKeys(['nama', 'mime', 'ukuran', 'url'])->and($d)->not->toHaveKeys(['berkas_path', 'berkas_sha256']);
    expect(HrisKontrak::query()->first()->berkas_sha256)->toHaveLength(64);
});

// ---------------------------------------------------------------- me

it('gives crew their own non-cancelled contracts without HR fields', function () {
    kontrakKaryawan();
    kontrakKaryawan('u-adit');
    kontrakBuat('u-adit', 'PKWTT', kontrakTgl(-5), null);
    $a = kontrakBuat('u-yuzaalfarel', 'PROBATION', kontrakTgl(-60), kontrakTgl(-31), ['catatan' => 'rahasia HR']);
    $b = kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-30), kontrakTgl(60));
    $x = kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(100), kontrakTgl(130));
    app(HrisKontrakService::class)->batal($x['id'], 'Alasan internal', 'Tester');

    $res = test()->getJson('/api/v1/hris/me/kontrak', ['Authorization' => 'Bearer '.hrisToken('u-yuzaalfarel')])->assertOk();
    $rows = collect($res->json('data'));

    expect($rows->pluck('id')->all())->toBe([$b['id'], $a['id']])
        ->and($rows->first())->not->toHaveKeys(['catatan', 'dibuat_oleh', 'diputus_oleh', 'alasan_batal'])
        ->and($res->getContent())->not->toContain('rahasia HR')->not->toContain('Alasan internal');
});

it('shows crew the profil entry when they have no stored rows', function () {
    kontrakKaryawan('u-yuzaalfarel', ['status_kerja' => 'PROBATION', 'akhir_percobaan' => kontrakTgl(15)]);

    $e = test()->getJson('/api/v1/hris/me/kontrak', ['Authorization' => 'Bearer '.hrisToken('u-yuzaalfarel')])
        ->assertOk()->json('data.0');

    expect($e['sumber'])->toBe('profil')->and($e['jenis'])->toBe('PROBATION')->and($e['sisa_hari'])->toBe(15);
});

it('lets the owner download their file through me and 404s for everyone else', function () {
    kontrakKaryawan();
    kontrakKaryawan('u-adit');
    $row = app(HrisKontrakService::class)->buat('u-yuzaalfarel',
        ['jenis' => 'PKWT', 'mulai' => kontrakTgl(0), 'akhir' => kontrakTgl(30)], kontrakPdf(), 'Tester');

    test()->get("/api/v1/hris/me/kontrak/{$row['id']}/berkas", ['Authorization' => 'Bearer '.hrisToken('u-yuzaalfarel')])->assertOk();
    auth()->forgetGuards();
    test()->getJson("/api/v1/hris/me/kontrak/{$row['id']}/berkas", ['Authorization' => 'Bearer '.hrisToken('u-adit')])
        ->assertStatus(404);
});

it('404s on me berkas for a cancelled row', function () {
    kontrakKaryawan();
    $svc = app(HrisKontrakService::class);
    $row = $svc->buat('u-yuzaalfarel', ['jenis' => 'PKWT', 'mulai' => kontrakTgl(0), 'akhir' => kontrakTgl(30)], kontrakPdf(), 'Tester');
    $svc->batal($row['id'], 'Salah', 'Tester');

    test()->getJson("/api/v1/hris/me/kontrak/{$row['id']}/berkas", ['Authorization' => 'Bearer '.hrisToken('u-yuzaalfarel')])
        ->assertStatus(404);
});

it('keeps other crew out of the kelola download', function () {
    kontrakKaryawan();
    $row = app(HrisKontrakService::class)->buat('u-yuzaalfarel',
        ['jenis' => 'PKWT', 'mulai' => kontrakTgl(0), 'akhir' => kontrakTgl(30)], kontrakPdf(), 'Tester');

    test()->getJson("/api/v1/hris/kelola/kontrak/{$row['id']}/berkas", ['Authorization' => 'Bearer '.hrisToken('u-yuzaalfarel')])
        ->assertStatus(403);
});

// ------------------------------------------------------------ perhatian

/** Perhatian items of HR at a fixed instant (WIB noon on the given date). */
function kontrakPerhatian(string $tgl = '2026-11-16'): array
{
    hrisMakeHr('u-admin');
    [$y, $m, $d] = array_map('intval', explode('-', $tgl));

    return collect(app(HrisPerhatianService::class)->untuk(hrisMe('u-admin'), hrisMs($y, $m, $d, 12, 0)))->keyBy('kode')->all();
}

it('reports contracts ending within 30 days with a count and the nearest name', function () {
    kontrakKaryawan('u-yuzaalfarel', ['status_kerja' => 'PROBATION']);
    kontrakBuat('u-yuzaalfarel', 'PROBATION', '2026-09-01', '2026-12-16'); // exactly +30
    kontrakKaryawan('u-adit', ['status_kerja' => 'KONTRAK']);
    kontrakBuat('u-adit', 'PKWT', '2026-01-01', '2026-11-30'); // +14
    kontrakKaryawan('u-andry', ['status_kerja' => 'MAGANG']);
    kontrakBuat('u-andry', 'MAGANG', '2026-01-01', '2026-12-17'); // +31: outside

    $i = kontrakPerhatian()['kontrak_segera_habis'];

    expect($i['pesan'])->toStartWith('2 kontrak berakhir dalam 30 hari. Terdekat: ')
        ->and($i['pesan'])->toContain(officeUser('u-adit')['name'].', Sen, 30 Nov 2026 (kontrak).')
        ->and($i['tingkat'])->toBe('penting')->and($i['layar'])->toBe('/kelola/karyawan?saring=kontrak');
});

it('uses info above 14 days and penting at exactly 14', function () {
    kontrakKaryawan('u-adit', ['status_kerja' => 'PROBATION']);
    kontrakBuat('u-adit', 'PROBATION', '2026-09-01', '2026-12-01'); // +15
    $i = kontrakPerhatian()['kontrak_segera_habis'];
    expect($i['tingkat'])->toBe('info')->and($i['pesan'])->toContain('(masa percobaan)')->and($i['pesan'])->toStartWith('1 kontrak');

    HrisKontrak::query()->update(['akhir' => '2026-11-30']); // +14
    expect(kontrakPerhatian()['kontrak_segera_habis']['tingkat'])->toBe('penting');

    HrisKontrak::query()->update(['akhir' => '2026-11-16']); // today still counts
    expect(kontrakPerhatian())->toHaveKey('kontrak_segera_habis');

    HrisKontrak::query()->update(['akhir' => '2026-11-15']); // yesterday: lewat, not segera
    $k = kontrakPerhatian();
    expect($k)->not->toHaveKey('kontrak_segera_habis')->and($k)->toHaveKey('kontrak_lewat');
});

it('reports contracts past their end that nobody decided, penting', function () {
    kontrakKaryawan('u-adit', ['status_kerja' => 'KONTRAK']);
    kontrakBuat('u-adit', 'PKWT', '2026-01-01', '2026-11-01');
    kontrakKaryawan('u-andry', ['status_kerja' => 'KONTRAK']);
    kontrakBuat('u-andry', 'PKWT', '2026-01-01', '2026-10-01');

    $i = kontrakPerhatian()['kontrak_lewat'];

    expect($i['pesan'])->toBe('2 kontrak sudah lewat tanggal akhir dan belum diputuskan: perpanjang, angkat tetap, atau akhiri.')
        ->and($i['tingkat'])->toBe('penting')->and($i['layar'])->toBe('/kelola/karyawan?saring=kontrak');
});

it('stays quiet about decided contracts, PKWTT, a renewal and leavers', function () {
    kontrakKaryawan('u-adit', ['status_kerja' => 'KONTRAK']);
    $a = kontrakBuat('u-adit', 'PKWT', '2026-01-01', '2026-11-20');
    HrisKontrak::query()->find($a['id'])->update(['keputusan' => 'DIAKHIRI']);
    kontrakKaryawan('u-andry', ['status_kerja' => 'TETAP']);
    kontrakBuat('u-andry', 'PKWTT', '2026-01-01', null);
    kontrakKaryawan('u-dwipa', ['status_kerja' => 'KONTRAK']);
    kontrakBuat('u-dwipa', 'PKWT', '2026-01-01', '2026-11-10'); // overdue...
    kontrakBuat('u-dwipa', 'PKWT', '2026-11-11', '2027-05-10'); // ...but renewed: the current one ends far out
    kontrakKaryawan('u-yuzaalfarel', ['status_kerja' => 'KONTRAK', 'tanggal_keluar' => '2026-11-01', 'alasan_keluar' => 'RESIGN']);
    kontrakBuat('u-yuzaalfarel', 'PKWT', '2026-01-01', '2026-11-20');

    $k = kontrakPerhatian();

    expect($k)->not->toHaveKeys(['kontrak_segera_habis', 'kontrak_lewat']);
});

it('does not count a future contract as current', function () {
    kontrakKaryawan('u-adit', ['status_kerja' => 'KONTRAK']);
    kontrakBuat('u-adit', 'PKWT', '2026-11-20', '2026-12-01'); // starts after today
    $k = kontrakPerhatian();
    expect($k)->not->toHaveKey('kontrak_segera_habis');
});

it('does not count a cancelled contract', function () {
    kontrakKaryawan('u-adit', ['status_kerja' => 'TETAP']);
    $a = kontrakBuat('u-adit', 'PKWT', '2026-10-01', '2026-11-20');
    app(HrisKontrakService::class)->batal($a['id'], 'Salah', 'Tester');
    // HR corrects the profile by hand (allowed: no live row is left), and the cancelled row stays silent.
    HrisKaryawan::query()->where('user_id', 'u-adit')->update(['status_kerja' => 'TETAP', 'akhir_kontrak' => null]);

    expect(kontrakPerhatian())->not->toHaveKey('kontrak_segera_habis');
});

it('uses the profile columns for an employee without stored rows', function () {
    kontrakKaryawan('u-adit', ['status_kerja' => 'KONTRAK', 'akhir_kontrak' => '2026-11-30']);
    kontrakKaryawan('u-andry', ['status_kerja' => 'PROBATION', 'akhir_percobaan' => '2026-11-01']);

    $k = kontrakPerhatian();

    expect($k['kontrak_segera_habis']['pesan'])->toStartWith('1 kontrak berakhir')->and($k['kontrak_lewat']['pesan'])->toStartWith('1 kontrak sudah lewat');
});

it('reports incomplete contract data as info, apart from the cuti item', function () {
    kontrakKaryawan('u-adit', ['status_kerja' => null]);
    kontrakKaryawan('u-andry', ['status_kerja' => 'PROBATION', 'akhir_percobaan' => null]);
    kontrakKaryawan('u-dwipa', ['status_kerja' => 'KONTRAK', 'akhir_kontrak' => null]);
    kontrakKaryawan('u-yuzaalfarel', ['status_kerja' => 'MAGANG', 'akhir_kontrak' => null]);
    kontrakKaryawan('u-aldialfayat', ['status_kerja' => 'TETAP']);
    kontrakKaryawan('u-aryaputras', ['status_kerja' => null, 'tanggal_keluar' => '2026-10-01', 'alasan_keluar' => 'RESIGN']);

    $i = kontrakPerhatian()['kontrak_data_kurang'];

    expect($i['pesan'])->toStartWith('4 karyawan belum punya status kerja')->and($i['tingkat'])->toBe('info')
        ->and($i['layar'])->toBe('/kelola/karyawan?saring=kontrak');
});

it('reports the PKWT five-year limit, penting once exceeded', function () {
    kontrakKaryawan('u-adit', ['status_kerja' => 'KONTRAK']);
    kontrakBuat('u-adit', 'PKWT', '2020-01-01', '2024-09-30'); // 1735
    $i = kontrakPerhatian()['pkwt_batas'];
    expect($i['tingkat'])->toBe('info')->and($i['pesan'])->toContain('1 karyawan mendekati batas 5 tahun PKWT');

    kontrakKaryawan('u-andry', ['status_kerja' => 'KONTRAK']);
    kontrakBuat('u-andry', 'PKWT', '2020-01-01', '2024-12-31'); // 1827
    $i = kontrakPerhatian()['pkwt_batas'];
    expect($i['tingkat'])->toBe('penting')->and($i['pesan'])->toContain('1 karyawan sudah melewati')->and($i['pesan'])->toContain('1 karyawan mendekati');
});

it('shows contract items to HR only', function () {
    kontrakKaryawan('u-adit', ['status_kerja' => 'KONTRAK']);
    kontrakBuat('u-adit', 'PKWT', '2026-01-01', '2026-11-20');
    kontrakKaryawan('u-andry', ['status_kerja' => null]);
    hrisMakeHr('u-admin');

    $kode = fn (string $uid) => array_column(app(HrisPerhatianService::class)->untuk(hrisMe($uid), hrisMs(2026, 11, 16, 12, 0)), 'kode');

    expect($kode('u-admin'))->toContain('kontrak_segera_habis', 'kontrak_data_kurang');
    foreach (['u-arif', 'u-yuzaalfarel'] as $uid) {
        expect(array_intersect($kode($uid), ['kontrak_segera_habis', 'kontrak_lewat', 'kontrak_data_kurang', 'pkwt_batas', 'dokumen_segera_habis']))->toBe([]);
    }
});

// ------------------------------------------------------------ saring & list

it('filters the karyawan list with saring=kontrak and adds kontrak_sisa_hari', function () {
    kontrakKaryawan('u-adit', ['status_kerja' => 'KONTRAK']);
    kontrakBuat('u-adit', 'PKWT', kontrakTgl(-100), kontrakTgl(20));
    kontrakKaryawan('u-andry', ['status_kerja' => 'KONTRAK']);
    kontrakBuat('u-andry', 'PKWT', kontrakTgl(-100), kontrakTgl(-5)); // lewat
    kontrakKaryawan('u-dwipa', ['status_kerja' => 'TETAP']);
    kontrakKaryawan('u-aldialfayat', ['status_kerja' => 'PROBATION', 'akhir_percobaan' => kontrakTgl(200)]); // far out
    kontrakKaryawan('u-yuzaalfarel', ['status_kerja' => null]); // data kurang
    $h = kontrakHr();

    $rows = test()->getJson('/api/v1/hris/kelola/karyawan?saring=kontrak', $h)->assertOk()->json('data');
    $by = collect($rows)->keyBy('user_id');

    expect($by->keys()->sort()->values()->all())->toBe(['u-adit', 'u-andry', 'u-yuzaalfarel'])
        ->and($by['u-adit']['kontrak_sisa_hari'])->toBe(20)->and($by['u-andry']['kontrak_sisa_hari'])->toBe(-5)
        ->and($by['u-yuzaalfarel']['kontrak_sisa_hari'])->toBeNull();

    $all = collect(test()->getJson('/api/v1/hris/kelola/karyawan', $h)->json('data'))->keyBy('user_id');
    expect($all['u-aldialfayat']['kontrak_sisa_hari'])->toBe(200)->and($all['u-dwipa']['kontrak_sisa_hari'])->toBeNull();

    test()->getJson('/api/v1/hris/kelola/karyawan?saring=lain', $h)->assertStatus(422);
});

it('lets a Kepala use saring=kontrak inside their Divisi only and refuses saring=dokumen', function () {
    app(HrisImporKaryawanService::class)->impor('test');
    HrisKaryawan::query()->update(['status_kerja' => 'TETAP', 'akhir_kontrak' => null, 'akhir_percobaan' => null]);
    HrisKaryawan::query()->where('user_id', 'u-yuzaalfarel')->update(['status_kerja' => null]); // in bar
    $h = ['Authorization' => 'Bearer '.hrisToken('u-arif')];

    $rows = test()->getJson('/api/v1/hris/kelola/karyawan?saring=kontrak', $h)->assertOk()->json('data');
    expect(collect($rows)->pluck('user_id')->all())->toBe(['u-yuzaalfarel']);
    test()->getJson('/api/v1/hris/kelola/karyawan?saring=dokumen', $h)->assertStatus(403);
});

// ------------------------------------------------------------ daily sync

it('re-syncs a contract that has started since the last write on hris:harian', function () {
    kontrakKaryawan('u-yuzaalfarel', ['status_kerja' => 'KONTRAK']);
    $svc = app(HrisKontrakService::class);
    kontrakBuat('u-yuzaalfarel', 'PKWT', kontrakTgl(-100), kontrakTgl(-1));
    kontrakBuat('u-yuzaalfarel', 'PKWTT', kontrakTgl(5), null);
    expect(HrisKaryawan::query()->where('user_id', 'u-yuzaalfarel')->value('status_kerja'))->toBe('KONTRAK');

    expect($svc->sinkronHarian(kontrakTgl(4), 'test'))->toBe(0)->and($svc->sinkronHarian(kontrakTgl(5), 'test'))->toBe(1)
        ->and($svc->sinkronHarian(kontrakTgl(5), 'test'))->toBe(0);
    expect(HrisKaryawan::query()->where('user_id', 'u-yuzaalfarel')->value('status_kerja'))->toBe('TETAP');
});
