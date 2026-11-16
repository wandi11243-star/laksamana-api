<?php

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisDokumen;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Services\HrisDokumenService;
use App\Modules\Hris\Services\HrisPerhatianService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';

/*
 * F13: the personal document archive. HR only, reads included; soft delete;
 * the dokumen_segera_habis perhatian item and the saring=dokumen filter.
 */

beforeEach(fn () => Storage::fake('local'));

function dokKaryawan(string $uid = 'u-yuzaalfarel', array $over = []): HrisKaryawan
{
    return HrisKaryawan::query()->updateOrCreate(['user_id' => $uid], ['status_kerja' => 'TETAP'] + $over);
}

function dokHr(): array
{
    hrisMakeHr('u-admin');

    return ['Authorization' => 'Bearer '.hrisToken('u-admin')];
}

function dokTgl(int $hari = 0): string
{
    return CarbonImmutable::parse(hrisToday())->addDays($hari)->format('Y-m-d');
}

function dokFile(string $nama = 'ktp.jpg'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($nama, "\xFF\xD8\xFF\xE0test-jpeg\xFF\xD9");
}

/** A document straight through the service (no HTTP identity used). */
function dokBuat(string $uid, string $kategori = 'KTP', ?string $sampai = null, string $judul = 'KTP asli'): array
{
    return app(HrisDokumenService::class)->unggah($uid,
        ['kategori' => $kategori, 'judul' => $judul, 'berlaku_sampai' => $sampai], dokFile(), 'Tester');
}

function dokUrl(string $uid = 'u-yuzaalfarel'): string
{
    return "/api/v1/hris/kelola/karyawan/{$uid}/dokumen";
}

it('uploads a document with its metadata and lists it with sisa_hari', function () {
    dokKaryawan();
    $h = dokHr();

    $d = test()->post(dokUrl(), ['kategori' => 'ktp', 'judul' => 'KTP asli', 'berlaku_sampai' => dokTgl(40),
        'catatan' => 'Scan 2026', 'berkas' => dokFile()], $h)->assertCreated()->json('data');

    expect($d)->toMatchArray(['kategori' => 'KTP', 'judul' => 'KTP asli', 'sisa_hari' => 40, 'catatan' => 'Scan 2026'])
        ->and($d['berkas'])->toMatchArray(['nama' => 'ktp.jpg', 'mime' => 'image/jpeg'])
        ->and($d)->not->toHaveKeys(['berkas_path', 'berkas_sha256']);
    $row = HrisDokumen::query()->find($d['id']);
    Storage::disk('local')->assertExists('hris-dokumen/'.$row->berkas_path);
    expect($row->berkas_sha256)->toHaveLength(64)->and($row->diunggah_oleh)->not->toBe('');

    $list = test()->getJson(dokUrl(), $h)->assertOk()->json('data');
    expect($list)->toHaveCount(1)->and($list[0]['id'])->toBe($d['id'])->and($list[0]['created_at'])->not->toBeNull();
    expect(HrisAudit::query()->where('aksi', 'dokumen_diunggah')->where('ref_id', $d['id'])->exists())->toBeTrue();
});

it('validates kategori, judul, date and the mandatory file', function () {
    dokKaryawan();
    $h = dokHr();
    $post = fn (array $b) => test()->post(dokUrl(), $b, $h);
    $ok = ['kategori' => 'KK', 'judul' => 'Kartu keluarga', 'berkas' => dokFile()];

    $post(['berkas' => dokFile()] + ['judul' => 'x'])->assertStatus(422);
    $post(['kategori' => 'SIM'] + $ok)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    $post(['judul' => ''] + $ok)->assertStatus(422)->assertJsonPath('error.message', 'Judul dokumen wajib diisi.');
    $post(['judul' => str_repeat('a', 121)] + $ok)->assertStatus(422)->assertJsonPath('error.message', 'Judul dokumen maksimal 120 karakter.');
    $post(['berlaku_sampai' => 'kemarin'] + $ok)->assertStatus(422);
    $post(['kategori' => 'KK', 'judul' => 'Tanpa berkas'])->assertStatus(422)->assertJsonPath('error.code', 'berkas_wajib');
    expect(HrisDokumen::query()->count())->toBe(0);
    $post(['judul' => str_repeat('a', 120)] + $ok)->assertCreated();
});

it('rejects files of the wrong type or over 10 MB', function () {
    dokKaryawan();
    $h = dokHr();
    $ok = ['kategori' => 'IJAZAH', 'judul' => 'Ijazah'];

    test()->post(dokUrl(), $ok + ['berkas' => UploadedFile::fake()->createWithContent('a.pdf', 'bukan pdf')], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'berkas_tipe_salah');
    test()->post(dokUrl(), $ok + ['berkas' => UploadedFile::fake()->create('b.pdf', 10241, 'application/pdf')], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'berkas_terlalu_besar');
    test()->post(dokUrl(), $ok + ['berkas' => UploadedFile::fake()->createWithContent('c.pdf', "%PDF-1.4\n%%EOF\n")], $h)->assertCreated();
    expect(Storage::disk('local')->allFiles('hris-dokumen'))->toHaveCount(1);
});

it('updates metadata and soft-deletes: gone from the list and the download, row and file stay', function () {
    dokKaryawan();
    $h = dokHr();
    $d = dokBuat('u-yuzaalfarel');

    $u = test()->patchJson("/api/v1/hris/kelola/dokumen/{$d['id']}", ['judul' => 'KTP baru', 'kategori' => 'LAINNYA',
        'berlaku_sampai' => dokTgl(5), 'catatan' => null], $h)->assertOk()->json('data');
    expect($u)->toMatchArray(['judul' => 'KTP baru', 'kategori' => 'LAINNYA', 'sisa_hari' => 5, 'catatan' => null]);
    test()->patchJson("/api/v1/hris/kelola/dokumen/{$d['id']}", ['berlaku_sampai' => null], $h)->assertOk()->assertJsonPath('data.sisa_hari', null);
    test()->patchJson("/api/v1/hris/kelola/dokumen/{$d['id']}", ['kategori' => 'SIM'], $h)->assertStatus(422);

    test()->deleteJson("/api/v1/hris/kelola/dokumen/{$d['id']}", [], $h)->assertOk();
    expect(test()->getJson(dokUrl(), $h)->json('data'))->toBe([]);
    test()->get("/api/v1/hris/kelola/dokumen/{$d['id']}/berkas", $h)->assertStatus(404);
    test()->patchJson("/api/v1/hris/kelola/dokumen/{$d['id']}", ['judul' => 'x'], $h)->assertStatus(404);
    test()->deleteJson("/api/v1/hris/kelola/dokumen/{$d['id']}", [], $h)->assertStatus(404);

    $row = HrisDokumen::query()->find($d['id']);
    expect($row->dihapus_at)->not->toBeNull()->and($row->dihapus_oleh)->not->toBe('');
    Storage::disk('local')->assertExists('hris-dokumen/'.$row->berkas_path);
    expect(HrisAudit::query()->whereIn('aksi', ['dokumen_diubah', 'dokumen_dihapus'])->count())->toBeGreaterThanOrEqual(3);
});

it('serves the file as a protected download and audits the read', function () {
    dokKaryawan();
    $h = dokHr();
    $d = dokBuat('u-yuzaalfarel');

    $res = test()->get("/api/v1/hris/kelola/dokumen/{$d['id']}/berkas", $h)->assertOk();

    expect($res->headers->get('content-type'))->toContain('image/jpeg')
        ->and($res->headers->get('cache-control'))->toContain('no-store')
        ->and($res->headers->get('x-content-type-options'))->toBe('nosniff');
    expect(HrisAudit::query()->where('aksi', 'dokumen_dibuka')->where('ref_id', $d['id'])->exists())->toBeTrue();
});

it('is HR only even for reads: a Kepala Divisi gets 403 everywhere', function () {
    dokKaryawan();
    $d = dokBuat('u-yuzaalfarel');
    $h = ['Authorization' => 'Bearer '.hrisToken('u-arif')]; // Kepala of bar

    test()->getJson(dokUrl(), $h)->assertStatus(403);
    test()->post(dokUrl(), ['kategori' => 'KTP', 'judul' => 'x', 'berkas' => dokFile()], $h)->assertStatus(403);
    test()->patchJson("/api/v1/hris/kelola/dokumen/{$d['id']}", ['judul' => 'x'], $h)->assertStatus(403);
    test()->deleteJson("/api/v1/hris/kelola/dokumen/{$d['id']}", [], $h)->assertStatus(403);
    test()->get("/api/v1/hris/kelola/dokumen/{$d['id']}/berkas", $h)->assertStatus(403);
    expect(HrisDokumen::query()->whereNull('dihapus_at')->count())->toBe(1);
});

it('is HR only: crew, even the owner, get 403', function () {
    dokKaryawan();
    $d = dokBuat('u-yuzaalfarel');
    $h = ['Authorization' => 'Bearer '.hrisToken('u-yuzaalfarel')];

    test()->getJson(dokUrl(), $h)->assertStatus(403);
    test()->get("/api/v1/hris/kelola/dokumen/{$d['id']}/berkas", $h)->assertStatus(403);
});

it('is HR only: a Pengelola Roster who is not HR gets 403', function () {
    dokKaryawan();
    app(AccountRepository::class)->grantAdmin('u-adit', 'jadwal');
    app(OfficeAccess::class)->forgetUser('u-adit');
    $h = ['Authorization' => 'Bearer '.hrisToken('u-adit')];

    test()->getJson(dokUrl(), $h)->assertStatus(403);
});

it('404s for an unknown Karyawan', function () {
    test()->getJson(dokUrl('u-tidak-ada'), dokHr())->assertStatus(404);
    test()->post(dokUrl('u-tidak-ada'), ['kategori' => 'KTP', 'judul' => 'x', 'berkas' => dokFile()], dokHr())->assertStatus(404);
});

// ------------------------------------------------------------- perhatian

/** HR perhatian at a fixed date (2026-11-16 noon WIB). */
function dokPerhatian(): array
{
    hrisMakeHr('u-admin');

    return collect(app(HrisPerhatianService::class)->untuk(hrisMe('u-admin'), hrisMs(2026, 11, 16, 12, 0)))->keyBy('kode')->all();
}

it('reports documents expiring within 30 days, info, and penting once one has passed', function () {
    dokKaryawan('u-adit');
    dokKaryawan('u-andry');
    dokBuat('u-adit', 'KTP', '2026-12-16'); // +30: in
    dokBuat('u-andry', 'NPWP', '2026-12-17'); // +31: out
    dokBuat('u-andry', 'KK', null); // no expiry: never

    $i = dokPerhatian()['dokumen_segera_habis'];
    expect($i['pesan'])->toBe('1 dokumen habis berlaku dalam 30 hari.')->and($i['tingkat'])->toBe('info')
        ->and($i['layar'])->toBe('/kelola/karyawan?saring=dokumen');

    dokBuat('u-andry', 'BPJS', '2026-11-15'); // yesterday
    $i = dokPerhatian()['dokumen_segera_habis'];
    expect($i['pesan'])->toBe('2 dokumen habis berlaku dalam 30 hari (1 sudah lewat).')->and($i['tingkat'])->toBe('penting');
});

it('counts today as expiring and ignores deleted documents and leavers', function () {
    dokKaryawan('u-adit');
    dokKaryawan('u-andry', ['tanggal_keluar' => '2026-10-01', 'alasan_keluar' => 'RESIGN']);
    $d = dokBuat('u-adit', 'KTP', '2026-11-16');
    dokBuat('u-andry', 'KTP', '2026-11-20');
    expect(dokPerhatian())->toHaveKey('dokumen_segera_habis');

    app(HrisDokumenService::class)->hapus($d['id'], 'Tester');
    expect(dokPerhatian())->not->toHaveKey('dokumen_segera_habis');
});

it('shows the document item to HR only', function () {
    dokKaryawan('u-adit');
    dokBuat('u-adit', 'KTP', '2026-11-20');
    hrisMakeHr('u-admin');
    $kode = fn (string $uid) => array_column(app(HrisPerhatianService::class)->untuk(hrisMe($uid), hrisMs(2026, 11, 16, 12, 0)), 'kode');

    expect($kode('u-admin'))->toContain('dokumen_segera_habis')
        ->and($kode('u-arif'))->not->toContain('dokumen_segera_habis')
        ->and($kode('u-yuzaalfarel'))->not->toContain('dokumen_segera_habis');
});

it('filters the Karyawan list with saring=dokumen for HR', function () {
    dokKaryawan('u-adit');
    dokKaryawan('u-andry');
    dokKaryawan('u-dwipa');
    dokBuat('u-adit', 'KTP', dokTgl(10));
    dokBuat('u-andry', 'KTP', dokTgl(-3));
    dokBuat('u-dwipa', 'KTP', dokTgl(90));

    $rows = test()->getJson('/api/v1/hris/kelola/karyawan?saring=dokumen', dokHr())->assertOk()->json('data');

    expect(collect($rows)->pluck('user_id')->sort()->values()->all())->toBe(['u-adit', 'u-andry']);
});
