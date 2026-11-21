<?php

use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisKandidat;
use App\Modules\Hris\Models\HrisKarirPersetujuan;
use App\Modules\Hris\Models\HrisKarirUndangan;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Services\HrisKarirUndanganService;
use App\Modules\Hris\Services\HrisLamaranService;
use App\Modules\Hris\Services\PunchRules;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/karir_helpers.php';

/*
 * Recruitment phase 4: personal career links. HR makes them (service or one
 * bearer per test); the invited person uses them without any login.
 */

function undanganSvc(): HrisKarirUndanganService
{
    return app(HrisKarirUndanganService::class);
}

/** A person already in the archive through an HR-recorded Lamaran at some other vacancy. */
function karirKandidatLama(array $over = []): HrisLamaran
{
    $low = HrisLowongan::query()->where('slug', 'waiter')->first() ?? karirLowongan(['posisi' => 'Waiter', 'slug' => 'waiter']);

    return app(HrisLamaranService::class)->buatLamaran(hrisMe('u-dwipa'), $low,
        $over + ['nama' => 'Budi Hartono', 'hp' => '0812 7788 1020', 'sumber' => 'WA']);
}

/** @return array{0:array,1:string} the created invitation and its raw token */
function karirUndangan(array $in): array
{
    $u = undanganSvc()->buat(hrisMe('u-dwipa'), $in);
    $token = Str::afterLast(parse_url($u['url'], PHP_URL_PATH), '/');

    return [$u, $token];
}

function karirIsianUndangan(array $over = []): array
{
    $dasar = karirIsian(new HrisLowongan(['slug' => 'x']), $over);
    unset($dasar['slug'], $dasar['nama'], $dasar['hp']);

    return $dasar;
}

beforeEach(function () {
    Storage::fake('local');
    hrisMakeHr('u-dwipa');
    karirDivisi('bar', ['nama' => 'Bar']);
});

it('makes a single-use link whose token is stored only as a hash', function () {
    $lama = karirKandidatLama();
    $low = karirLowongan();
    [$u, $token] = karirUndangan(['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $low->id]);

    expect($token)->toMatch('/^[A-Za-z0-9_-]{43}$/')->and($u['url'])->toBe(config('laksamana.karir.url').'/undangan/'.$token)
        ->and($u['status'])->toBe('MENUNGGU')->and($u['tujuan'])->toBe('LAMAR')->and($u['lowongan_posisi'])->toBe('Barista')
        ->and($u['dibuat_oleh'])->toBe(hrisMe('u-dwipa')['name'])
        ->and($u['wa_url'])->toStartWith('https://wa.me/6281277881020?text=')->and(rawurldecode($u['wa_url']))->toContain($u['url']);
    $row = HrisKarirUndangan::query()->findOrFail($u['id']);
    expect($row->token_hash)->toBe(hash('sha256', $token))->and(json_encode($row->getAttributes()))->not->toContain($token);
    $audit = HrisAudit::query()->where('aksi', 'karir_undangan_dibuat')->firstOrFail();
    expect(json_encode($audit->data))->not->toContain($token);
});

it('revokes the waiting link for the same person and target when HR makes a new one', function () {
    $lama = karirKandidatLama();
    $low = karirLowongan();
    [$satu, $tokenSatu] = karirUndangan(['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $low->id]);
    $lain = karirLowongan(['posisi' => 'Kasir', 'slug' => 'kasir']);
    [$lainnya] = karirUndangan(['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $lain->id]);
    [$dua, $tokenDua] = karirUndangan(['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $low->id]);

    expect(HrisKarirUndangan::query()->find($satu['id'])->status)->toBe('DICABUT')->and((int) HrisKarirUndangan::query()->find($satu['id'])->dicabut_at)->toBeGreaterThan(0)
        ->and(HrisKarirUndangan::query()->find($lainnya['id'])->status)->toBe('MENUNGGU')
        ->and(HrisKarirUndangan::query()->find($dua['id'])->status)->toBe('MENUNGGU');
    test()->getJson('/api/v1/karir/undangan/'.$tokenSatu)->assertNotFound();
    test()->getJson('/api/v1/karir/undangan/'.$tokenDua)->assertOk();
});

it('refuses a link for a closed vacancy, an existing application or a foreign Lamaran', function () {
    $lama = karirKandidatLama();
    $tutup = karirLowongan(['posisi' => 'Tutup', 'slug' => 'tutup', 'status' => 'TUTUP']);
    $draf = karirLowongan(['posisi' => 'Draf', 'slug' => 'draf', 'status' => 'DRAF', 'terbit_at' => null]);
    $sudah = HrisLowongan::query()->findOrFail($lama->lowongan_id);
    $orang = karirKandidatLama(['nama' => 'Orang Lain', 'hp' => '0813 0000 1111'])->fresh();

    foreach ([$tutup, $draf] as $low) {
        expect(hrisError(fn () => undanganSvc()->buat(hrisMe('u-dwipa'), ['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $low->id]))->status)->toBe(409);
    }
    $e = hrisError(fn () => undanganSvc()->buat(hrisMe('u-dwipa'), ['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $sudah->id]));
    expect($e->errorCode)->toBe('lamaran_sudah_ada')->and($e->status)->toBe(409)
        ->and(hrisError(fn () => undanganSvc()->buat(hrisMe('u-dwipa'), ['tujuan' => 'LENGKAPI', 'kandidat_id' => $lama->kandidat_id, 'lamaran_id' => $orang->id]))->status)->toBe(422)
        ->and(hrisError(fn () => undanganSvc()->buat(hrisMe('u-dwipa'), ['tujuan' => 'LAMAR', 'kandidat_id' => 'tidak-ada', 'lowongan_id' => $tutup->id]))->status)->toBe(404)
        ->and(hrisError(fn () => undanganSvc()->buat(hrisMe('u-dwipa'), ['tujuan' => 'LAIN', 'kandidat_id' => $lama->kandidat_id]))->status)->toBe(422);
});

it('lets HR list, create and revoke links over HTTP, and keeps crew out', function () {
    $lama = karirKandidatLama();
    $low = karirLowongan();
    $h = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];
    $dibuat = test()->postJson('/api/v1/hris/karir/undangan', ['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $low->id], $h)->assertCreated();
    expect($dibuat->json('data.url'))->toContain('/undangan/')->and($dibuat->json('data.wa_url'))->toContain('wa.me');

    $daftar = test()->getJson('/api/v1/hris/karir/undangan?kandidat_id='.$lama->kandidat_id, $h)->assertOk();
    expect(array_keys($daftar->json('data.0')))->toBe(['id', 'tujuan', 'kandidat_id', 'lowongan_id', 'lowongan_posisi', 'lamaran_id', 'status',
        'dibuat_oleh', 'created_at', 'terpakai_at', 'dicabut_at'])
        ->and($daftar->json('data.0.status'))->toBe('MENUNGGU')
        ->and($daftar->getContent())->not->toContain($dibuat->json('data.url'));

    $id = $dibuat->json('data.id');
    expect(test()->postJson("/api/v1/hris/karir/undangan/{$id}/cabut", [], $h)->assertOk()->json('data.status'))->toBe('DICABUT');
    test()->postJson("/api/v1/hris/karir/undangan/{$id}/cabut", [], $h)->assertStatus(409)->assertJsonPath('error.code', 'undangan_tidak_menunggu');
    test()->postJson('/api/v1/hris/karir/undangan', ['tujuan' => 'LAMAR'], $h)->assertStatus(422);
});

it('keeps crew who are not HR out of the link routes', function () {
    $h = ['Authorization' => 'Bearer '.hrisToken('u-arif')];
    test()->getJson('/api/v1/hris/karir/undangan', $h)->assertForbidden();
    test()->postJson('/api/v1/hris/karir/undangan', ['tujuan' => 'LAMAR', 'kandidat_id' => 'x'], $h)->assertForbidden();
    test()->postJson('/api/v1/hris/karir/undangan/abc/cabut', [], $h)->assertForbidden();
});

it('shows only a masked identity and the vacancy, with no-referrer headers', function () {
    $lama = karirKandidatLama();
    $low = karirLowongan();
    [, $token] = karirUndangan(['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $low->id]);

    $r = test()->getJson('/api/v1/karir/undangan/'.$token)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
    expect($r->headers->get('Cache-Control'))->toContain('no-store')
        ->and($r->json('data.tujuan'))->toBe('LAMAR')->and($r->json('data.nama_samar'))->toBe('Bu***o')
        ->and($r->json('data.hp_samar'))->toMatch('/^08\*{7}020$/')
        ->and($r->json('data.lowongan.slug'))->toBe('barista')->and($r->json('data.persetujuan.versi'))->toBe(1);
    expect($r->getContent())->not->toContain('Budi')->and($r->getContent())->not->toContain('Hartono')->and($r->getContent())->not->toContain('7788');
});

it('answers every dead link the same way', function () {
    $lama = karirKandidatLama();
    $low = karirLowongan();
    [$cabut, $tokenCabut] = karirUndangan(['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $low->id]);
    undanganSvc()->cabut(hrisMe('u-dwipa'), $cabut['id']);
    [$pakai, $tokenPakai] = karirUndangan(['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $low->id]);
    HrisKarirUndangan::query()->findOrFail($pakai['id'])->fill(['status' => 'TERPAKAI', 'terpakai_at' => PunchRules::ms()])->save();
    $tutupLow = karirLowongan(['posisi' => 'Kasir', 'slug' => 'kasir']);
    [, $tokenTutup] = karirUndangan(['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $tutupLow->id]);
    $tutupLow->fill(['status' => 'TUTUP'])->save();

    $badan = [];
    foreach ([$tokenCabut, $tokenPakai, $tokenTutup, Str::random(43), 'pendek', str_repeat('a', 70)] as $token) {
        $r = test()->getJson('/api/v1/karir/undangan/'.$token)->assertNotFound()->assertJsonPath('error.code', 'undangan_tidak_berlaku');
        expect($r->headers->get('Referrer-Policy'))->toBe('no-referrer');
        $badan[] = $r->getContent();
    }
    expect(array_unique($badan))->toHaveCount(1);
    // A POST with a dead token gets the same answer and stores nothing.
    $post = karirKirim(karirIsianUndangan(), '/api/v1/karir/undangan/'.$tokenCabut)->assertNotFound();
    expect($post->getContent())->toBe($badan[0])->and(HrisLamaran::query()->where('sumber', 'WEBSITE')->count())->toBe(0);
});

it('turns a LAMAR link into an application without touching the stored person', function () {
    $lama = karirKandidatLama();
    $low = karirLowongan();
    [$u, $token] = karirUndangan(['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $low->id]);
    $kandidatSebelum = HrisKandidat::query()->findOrFail($lama->kandidat_id)->getAttributes();

    $isian = karirIsianUndangan(['kontak_baru' => 'Nomor baru 0899 1111 2222', 'dari' => 'ig', 'email' => 'budi@example.com']);
    $r = karirKirim($isian + ['cv' => karirCv()], '/api/v1/karir/undangan/'.$token)->assertCreated();
    expect($r->json('data.posisi'))->toBe('Barista')->and($r->json('data.nomor_bukti'))->toMatch('/^LM-/');

    $l = HrisLamaran::query()->where('lowongan_id', $low->id)->firstOrFail();
    expect($l->kandidat_id)->toBe($lama->kandidat_id)->and($l->sumber)->toBe('WEBSITE')->and($l->undangan_id)->toBe($u['id'])
        ->and($l->tahap)->toBe('BARU')->and($l->asal)->toBe('ig')->and($l->nomor_sama)->toBeFalse()->and($l->cv_nama)->toBe('cv.pdf')
        ->and($l->formulir['kontak_baru'])->toBe('Nomor baru 0899 1111 2222')->and($l->formulir['domisili'])->toBe('Payung Sekaki');
    $kandidatSesudah = HrisKandidat::query()->findOrFail($lama->kandidat_id)->getAttributes();
    foreach (['nama', 'hp', 'hp_hash', 'email', 'domisili'] as $kolom) {
        expect($kandidatSesudah[$kolom])->toBe($kandidatSebelum[$kolom]);
    }
    $undangan = HrisKarirUndangan::query()->findOrFail($u['id']);
    expect($undangan->status)->toBe('TERPAKAI')->and((int) $undangan->terpakai_at)->toBeGreaterThan(0)->and($undangan->lamaran_id)->toBe($l->id)
        ->and(HrisKarirPersetujuan::query()->where('lamaran_id', $l->id)->count())->toBe(2);

    // Spent: the link is dead now, but a retry with the same form key gets the same receipt.
    test()->getJson('/api/v1/karir/undangan/'.$token)->assertNotFound();
    $ulang = karirKirim($isian, '/api/v1/karir/undangan/'.$token)->assertOk();
    expect($ulang->json('data'))->toBe($r->json('data'));
    karirKirim(karirIsianUndangan(), '/api/v1/karir/undangan/'.$token)->assertNotFound();
    expect(HrisLamaran::query()->where('lowongan_id', $low->id)->count())->toBe(1);
});

it('does not spend a link on opening it, on a validation error or on a stale consent', function () {
    $lama = karirKandidatLama();
    $low = karirLowongan();
    [$u, $token] = karirUndangan(['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $low->id]);
    test()->getJson('/api/v1/karir/undangan/'.$token)->assertOk();
    test()->getJson('/api/v1/karir/undangan/'.$token)->assertOk();

    $salah = karirKirim(karirIsianUndangan(['pengalaman_lama' => '', 'cv' => karirCv('bukan pdf')]), '/api/v1/karir/undangan/'.$token)->assertStatus(422);
    expect(array_keys($salah->json('error.details.fields')))->toEqualCanonicalizing(['pengalaman_lama', 'cv']);
    karirKirim(karirIsianUndangan(['versi_persetujuan' => 99]), '/api/v1/karir/undangan/'.$token)->assertStatus(409)
        ->assertJsonPath('error.code', 'persetujuan_berubah');
    expect(HrisKarirUndangan::query()->findOrFail($u['id'])->status)->toBe('MENUNGGU')
        ->and(HrisLamaran::query()->where('lowongan_id', $low->id)->count())->toBe(0);
    test()->getJson('/api/v1/karir/undangan/'.$token)->assertOk();
    karirKirim(karirIsianUndangan(), '/api/v1/karir/undangan/'.$token)->assertCreated();
});

it('refuses a second application at the same vacancy and leaves the link waiting', function () {
    $lama = karirKandidatLama();
    $low = karirLowongan();
    [$u, $token] = karirUndangan(['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $low->id]);
    // HR records the same person at that vacancy after the link went out.
    app(HrisLamaranService::class)->buatLamaran(hrisMe('u-dwipa'), $low, ['kandidat_id' => $lama->kandidat_id, 'sumber' => 'WA']);

    $r = karirKirim(karirIsianUndangan(), '/api/v1/karir/undangan/'.$token)->assertStatus(409);
    expect($r->json('error.code'))->toBe('lamaran_sudah_ada')->and($r->getContent())->not->toContain('Budi')
        ->and(HrisKarirUndangan::query()->findOrFail($u['id'])->status)->toBe('MENUNGGU');
});

it('adds a CV and consent to an existing Lamaran through a LENGKAPI link without changing its source', function () {
    $lama = karirKandidatLama();
    $sebelum = HrisLamaran::query()->findOrFail($lama->id);
    expect($sebelum->cv_path)->toBeNull();
    [$u, $token] = karirUndangan(['tujuan' => 'LENGKAPI', 'kandidat_id' => $lama->kandidat_id, 'lamaran_id' => $lama->id]);

    $info = test()->getJson('/api/v1/karir/undangan/'.$token)->assertOk();
    expect($info->json('data.tujuan'))->toBe('LENGKAPI')->and($info->json('data.lowongan.slug'))->toBe('waiter');

    $isian = karirIsianUndangan(['pengalaman' => 'Tambahan: pernah jadi runner.']);
    unset($isian['kesiapan'], $isian['ketersediaan'], $isian['ketersediaan_slot'], $isian['domisili']);
    $r = karirKirim($isian + ['cv' => karirCv(karirPdf('CV dilengkapi'))], '/api/v1/karir/undangan/'.$token)->assertCreated();
    expect($r->json('data.posisi'))->toBe('Waiter')->and($r->json('data.nomor_bukti'))->toMatch('/^LM-/');

    $l = HrisLamaran::query()->findOrFail($lama->id);
    expect($l->sumber)->toBe('WA')->and($l->tahap)->toBe('BARU')->and($l->asal)->toBeNull()->and($l->undangan_id)->toBeNull()
        ->and($l->cv_nama)->toBe('cv.pdf')->and($l->teks_cv)->toContain('CV dilengkapi')
        ->and($l->formulir['lengkapi']['pengalaman'])->toBe('Tambahan: pernah jadi runner.')
        ->and(HrisLamaran::query()->count())->toBe(1);
    Storage::disk('local')->assertExists($l->cv_path);
    $rows = HrisKarirPersetujuan::query()->where('lamaran_id', $l->id)->orderBy('jenis')->get();
    expect($rows->pluck('jenis')->all())->toBe(['REKRUTMEN', 'SIMPAN'])->and($rows[0]->cv_sha256)->toBe(hash('sha256', karirPdf('CV dilengkapi')))
        ->and(HrisKarirUndangan::query()->findOrFail($u['id'])->status)->toBe('TERPAKAI');

    $hr = test()->getJson('/api/v1/hris/lamaran/'.$l->id, ['Authorization' => 'Bearer '.hrisToken('u-dwipa')])->assertOk();
    expect($hr->json('data.sumber'))->toBe('WA')->and(collect($hr->json('data.persetujuan'))->pluck('jenis')->all())->toBe(['REKRUTMEN', 'SIMPAN']);
});

it('replaces an HR-uploaded CV on a LENGKAPI link and removes the old file', function () {
    $lama = karirKandidatLama(['cv' => base64_encode(karirPdf('CV dari HR')), 'cv_nama' => 'hr.pdf']);
    $lamaPath = HrisLamaran::query()->findOrFail($lama->id)->cv_path;
    Storage::disk('local')->assertExists($lamaPath);
    [, $token] = karirUndangan(['tujuan' => 'LENGKAPI', 'kandidat_id' => $lama->kandidat_id, 'lamaran_id' => $lama->id]);

    karirKirim(karirIsianUndangan(['setuju_simpan' => '0']) + ['cv' => karirCv(karirPdf('CV dari pelamar'))], '/api/v1/karir/undangan/'.$token)->assertCreated();
    $l = HrisLamaran::query()->findOrFail($lama->id);
    expect($l->cv_path)->not->toBe($lamaPath)->and($l->teks_cv)->toContain('CV dari pelamar');
    Storage::disk('local')->assertMissing($lamaPath);
    Storage::disk('local')->assertExists($l->cv_path);
    expect(HrisKarirPersetujuan::query()->where('jenis', 'SIMPAN')->value('setuju'))->toBeFalse();
});

it('limits link submissions like public ones', function () {
    $lama = karirKandidatLama();
    $low = karirLowongan();
    [, $token] = karirUndangan(['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $low->id]);
    for ($i = 0; $i < 10; $i++) {
        karirKirim(karirIsianUndangan(['situs' => 'x']), '/api/v1/karir/undangan/'.$token)->assertCreated();
    }
    karirKirim(karirIsianUndangan(['situs' => 'x']), '/api/v1/karir/undangan/'.$token)->assertStatus(429)->assertJsonPath('error.code', 'terlalu_sering');
    expect(HrisKarirUndangan::query()->where('status', 'MENUNGGU')->count())->toBe(1);
});
