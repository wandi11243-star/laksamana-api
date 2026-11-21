<?php

use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisKarirUndangan;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Services\HrisKarirUndanganService;
use App\Modules\Hris\Services\HrisLamaranService;
use App\Modules\Hris\Services\HrisPerhatianService;
use App\Modules\Hris\Services\HrisSettingsService;
use App\Modules\Hris\Services\PunchRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/karir_helpers.php';

/*
 * Career website, "kemudahan" round (plan 2026-11-21-karir-kemudahan): one-tap
 * form answers, photo CVs, status check, the Pekerja Harian sign-up vacancy,
 * duplicating a vacancy, the new-application notice and the applicant source.
 */

function karirHr(): array
{
    return ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];
}

function karirStatus(array $data)
{
    return test()->postJson('/api/v1/karir/status', $data);
}

beforeEach(function () {
    Storage::fake('local');
    hrisMakeHr('u-dwipa');
    karirDivisi('bar', ['nama' => 'Bar']);
});

// ---------------------------------------------------------------- 1. form choices

it('keeps the one-tap experience answer and makes the story optional', function () {
    $low = karirLowongan();
    $r = karirKirim(karirIsian($low, ['pengalaman' => '']))->assertCreated();
    $l = HrisLamaran::query()->firstOrFail();
    expect($l->formulir)->toMatchArray(['pengalaman_lama' => 'SATU_TIGA', 'pengalaman' => null, 'kesiapan' => 'SEMINGGU'])
        ->and($r->json('data.nomor_bukti'))->toBe($l->nomor_bukti);

    foreach (['BELUM', 'KURANG_1', 'SATU_TIGA', 'LEBIH_3'] as $kode) {
        karirKirim(karirIsian($low, ['pengalaman_lama' => $kode]))->assertCreated();
    }
    $r = karirKirim(karirIsian($low, ['pengalaman_lama' => 'SEBULAN']))->assertStatus(422);
    expect($r->json('error.details.fields.pengalaman_lama'))->toContain('lama pengalaman')
        ->and(array_keys($r->json('error.details.fields')))->toBe(['pengalaman_lama']);
    $r = karirKirim(karirIsian($low, ['pengalaman_lama' => '']))->assertStatus(422);
    expect($r->json('error.details.fields.pengalaman_lama'))->toBe('Lama pengalaman wajib diisi.');
});

it('accepts a readiness code and still takes the old free text as typed', function () {
    $low = karirLowongan();
    foreach (['SEGERA', 'SEMINGGU', 'DUA_MINGGU', 'BULAN_DEPAN', 'Bisa mulai tanggal 5 Desember'] as $isi) {
        karirKirim(karirIsian($low, ['kesiapan' => $isi]))->assertCreated();
    }
    expect(HrisLamaran::query()->orderBy('id')->get()->pluck('formulir.kesiapan')->sort()->values()->all())
        ->toBe(collect(['SEGERA', 'SEMINGGU', 'DUA_MINGGU', 'BULAN_DEPAN', 'Bisa mulai tanggal 5 Desember'])->sort()->values()->all());
    $r = karirKirim(karirIsian($low, ['kesiapan' => '']))->assertStatus(422);
    expect($r->json('error.details.fields.kesiapan'))->toBe('Kesiapan mulai kerja wajib diisi.');
    karirKirim(karirIsian($low, ['kesiapan' => str_repeat('a', 201)]))->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['fields' => ['kesiapan']]]]);
});

it('takes availability slots repeated or comma separated, drops duplicates and orders them day then shift', function () {
    $low = karirLowongan(['posisi' => 'Runner', 'slug' => 'runner', 'jenis_kerja' => 'PEKERJA_HARIAN']);
    karirKirim(karirIsian($low, ['ketersediaan_slot' => ['MIN_MALAM', 'sen_sore', 'SEN_PAGI', 'SEN_SORE', 'JUM_MALAM'], 'ketersediaan' => '']))->assertCreated();
    karirKirim(karirIsian($low, ['ketersediaan_slot' => ' SAB_PAGI, SEL_MALAM,SAB_PAGI ,RAB_SORE', 'ketersediaan' => 'Bisa ditukar']))->assertCreated();

    $rows = HrisLamaran::query()->orderBy('id')->get();
    expect($rows[0]->formulir['ketersediaan_slot'])->toBe(['SEN_PAGI', 'SEN_SORE', 'JUM_MALAM', 'MIN_MALAM'])
        ->and($rows[0]->formulir['ketersediaan'])->toBeNull()
        ->and($rows[1]->formulir['ketersediaan_slot'])->toBe(['SEL_MALAM', 'RAB_SORE', 'SAB_PAGI'])
        ->and($rows[1]->formulir['ketersediaan'])->toBe('Bisa ditukar');
});

it('requires at least one valid slot from a Pekerja Harian and refuses unknown ones', function () {
    $low = karirLowongan(['posisi' => 'Runner', 'slug' => 'runner', 'jenis_kerja' => 'PEKERJA_HARIAN']);
    $kosong = karirKirim(karirIsian($low, ['ketersediaan_slot' => '']))->assertStatus(422);
    expect($kosong->json('error.details.fields.ketersediaan_slot'))->toContain('wajib diisi');
    foreach (['SEN_SIANG', 'XXX_PAGI', 'SEN', 'SEN_PAGI_SORE'] as $salah) {
        $r = karirKirim(karirIsian($low, ['ketersediaan_slot' => ['SEN_PAGI', $salah]]))->assertStatus(422);
        expect(array_keys($r->json('error.details.fields')))->toBe(['ketersediaan_slot']);
    }
    karirKirim(karirIsian($low, ['ketersediaan' => str_repeat('a', 301)]))->assertStatus(422)
        ->assertJsonStructure(['error' => ['details' => ['fields' => ['ketersediaan']]]]);
    expect(HrisLamaran::query()->count())->toBe(0);
});

it('does not ask a KARYAWAN applicant for slots', function () {
    $kar = karirLowongan();
    karirKirim(karirIsian($kar, ['ketersediaan_slot' => []]))->assertCreated();
    expect(HrisLamaran::query()->firstOrFail()->formulir)->not->toHaveKey('ketersediaan_slot')->not->toHaveKey('ketersediaan');
});

it('asks for the one-tap experience on an invitation too, but not on a LENGKAPI link', function () {
    $lama = app(HrisLamaranService::class)->buatLamaran(hrisMe('u-dwipa'), karirLowongan(['posisi' => 'Waiter', 'slug' => 'waiter']),
        ['nama' => 'Budi Hartono', 'hp' => '0812 7788 1020', 'sumber' => 'WA']);
    $low = karirLowongan();
    $svc = app(HrisKarirUndanganService::class);
    $token = fn (array $in) => Str::afterLast(parse_url($svc->buat(hrisMe('u-dwipa'), $in)['url'], PHP_URL_PATH), '/');
    $dasar = karirIsian($low);
    unset($dasar['slug'], $dasar['nama'], $dasar['hp']);

    $lamar = $token(['tujuan' => 'LAMAR', 'kandidat_id' => $lama->kandidat_id, 'lowongan_id' => $low->id]);
    $r = karirKirim(['pengalaman_lama' => ''] + $dasar, '/api/v1/karir/undangan/'.$lamar)->assertStatus(422);
    expect(array_keys($r->json('error.details.fields')))->toBe(['pengalaman_lama']);

    $lengkapi = $token(['tujuan' => 'LENGKAPI', 'kandidat_id' => $lama->kandidat_id, 'lamaran_id' => $lama->id]);
    $isian = ['pengalaman_lama' => 'SEMBARANG'] + $dasar;
    karirKirim($isian, '/api/v1/karir/undangan/'.$lengkapi)->assertStatus(422);
    $isian = ['pengalaman_lama' => 'LEBIH_3', 'pengalaman' => ''] + $dasar;
    karirKirim($isian, '/api/v1/karir/undangan/'.$lengkapi)->assertCreated();
    expect(HrisLamaran::query()->findOrFail($lama->id)->formulir['lengkapi'])->toMatchArray(['pengalaman_lama' => 'LEBIH_3']);
    // Left empty, nothing is written (LENGKAPI is optional).
    $lagi = $token(['tujuan' => 'LENGKAPI', 'kandidat_id' => $lama->kandidat_id, 'lamaran_id' => $lama->id]);
    karirKirim(['pengalaman_lama' => '', 'pengalaman' => ''] + $dasar, '/api/v1/karir/undangan/'.$lagi)->assertCreated();
    expect(HrisKarirUndangan::query()->where('status', 'TERPAKAI')->count())->toBe(2);
});

// ---------------------------------------------------------------- 2. photo CV

it('stores a photo CV privately with its own name and no extracted text', function () {
    $low = karirLowongan();
    foreach (['jpeg' => 'foto.jpg', 'png' => 'foto.png', 'webp' => 'foto.webp'] as $jenis => $nama) {
        karirKirim(karirIsian($low) + ['cv' => karirFoto($jenis)])->assertCreated();
        $l = HrisLamaran::query()->orderByDesc('id')->first();
        expect($l->cv_nama)->toBe($nama)->and($l->teks_cv)->toBeNull()->and($l->cv_path)->toStartWith('hris-cv/');
        Storage::disk('local')->assertExists($l->cv_path);
    }
    expect(HrisLamaran::query()->count())->toBe(3);
});

it('names the stored CV after what the file really is', function () {
    $low = karirLowongan();
    karirKirim(karirIsian($low) + ['cv' => karirCv(karirPdf(), 'cv-saya.jpg')])->assertCreated();
    karirKirim(karirIsian($low) + ['cv' => karirFoto('jpeg', 'Foto CV.png')])->assertCreated();
    karirKirim(karirIsian($low) + ['cv' => karirFoto('jpeg', 'Scan.JPEG')])->assertCreated();
    expect(HrisLamaran::query()->orderBy('id')->pluck('cv_nama')->all())->toBe(['cv-saya.pdf', 'Foto CV.jpg', 'Scan.JPEG']);
});

it('refuses a photo CV over 5 MB with the size advice', function () {
    $low = karirLowongan();
    $besar = UploadedFile::fake()->createWithContent('besar.jpg', "\xFF\xD8\xFF\xE0".str_repeat('x', 5 * 1024 * 1024));
    $r = karirKirim(karirIsian($low) + ['cv' => $besar])->assertStatus(422);
    expect($r->json('error.details.fields.cv'))->toContain('maksimal 5 MB')->and(HrisLamaran::query()->count())->toBe(0);
});

it('lets HR see the CV kind and opens a photo inline with its real Content-Type', function () {
    $low = karirLowongan();
    karirKirim(karirIsian($low) + ['cv' => karirFoto('png')])->assertCreated();
    $foto = HrisLamaran::query()->firstOrFail();
    karirKirim(karirIsian($low) + ['cv' => karirCv()])->assertCreated();
    $pdf = HrisLamaran::query()->where('id', '!=', $foto->id)->firstOrFail();
    karirKirim(karirIsian($low))->assertCreated();
    $tanpa = HrisLamaran::query()->whereNull('cv_path')->firstOrFail();

    $h = karirHr();
    expect(test()->getJson('/api/v1/hris/lamaran/'.$foto->id, $h)->assertOk()->json('data.cv_jenis'))->toBe('GAMBAR')
        ->and(test()->getJson('/api/v1/hris/lamaran/'.$pdf->id, $h)->json('data.cv_jenis'))->toBe('PDF')
        ->and(test()->getJson('/api/v1/hris/lamaran/'.$tanpa->id, $h)->json('data.cv_jenis'))->toBeNull();

    $r = test()->get('/api/v1/hris/lamaran/'.$foto->id.'/cv', $h)->assertOk();
    expect($r->headers->get('Content-Type'))->toStartWith('image/png')
        ->and($r->headers->get('Content-Disposition'))->toStartWith('inline')->and($r->headers->get('Content-Disposition'))->toContain('foto.png')
        ->and($r->headers->get('Cache-Control'))->toContain('no-store');
    $r = test()->get('/api/v1/hris/lamaran/'.$pdf->id.'/cv', $h)->assertOk();
    expect($r->headers->get('Content-Type'))->toStartWith('application/pdf')->and($r->headers->get('Content-Disposition'))->toStartWith('inline');
});

// ---------------------------------------------------------------- 5. status check

it('answers a status check with the receipt number and the phone number, in any phone format', function () {
    $low = karirLowongan();
    $bukti = karirKirim(karirIsian($low, ['hp' => '0812 7788 1020']))->assertCreated()->json('data.nomor_bukti');

    foreach (['0812 7788 1020', '+62 812-7788-1020', '6281277881020'] as $hp) {
        $r = karirStatus(['nomor_bukti' => $bukti, 'hp' => $hp])->assertOk();
        expect(array_keys($r->json('data')))->toBe(['nomor_bukti', 'posisi', 'dikirim', 'status', 'keterangan'])
            ->and($r->json('data.nomor_bukti'))->toBe($bukti)->and($r->json('data.posisi'))->toBe('Barista')
            ->and($r->json('data.dikirim'))->toMatch('/Z$/')->and($r->json('data.status'))->toBe('DITERIMA')
            ->and($r->json('data.keterangan'))->toBe('Lamaran sudah diterima HR dan menunggu ditinjau.')
            ->and($r->getContent())->not->toContain('Rina');
        expect($r->headers->get('Cache-Control'))->toContain('no-store')->and($r->headers->get('Referrer-Policy'))->toBe('no-referrer');
    }
    // Lower case and the code without "LM-" are fine; so is a plain form post.
    karirStatus(['nomor_bukti' => strtolower($bukti), 'hp' => '081277881020'])->assertOk();
    karirStatus(['nomor_bukti' => ' '.substr($bukti, 3), 'hp' => '081277881020'])->assertOk();
    test()->post('/api/v1/karir/status', ['nomor_bukti' => $bukti, 'hp' => '081277881020'], ['Accept' => 'application/json'])->assertOk();
});

it('maps the stage to three words and never tells an applicant the outcome', function () {
    $low = karirLowongan();
    $bukti = karirKirim(karirIsian($low))->assertCreated()->json('data.nomor_bukti');
    $l = HrisLamaran::query()->firstOrFail();
    $cek = fn () => karirStatus(['nomor_bukti' => $bukti, 'hp' => '0812 7788 1020'])->assertOk();

    foreach (['DISARING', 'INTERVIEW', 'DITAWARI'] as $tahap) {
        $l->update(['tahap' => $tahap]);
        expect($cek()->json('data'))->toMatchArray(['status' => 'DIPROSES', 'keterangan' => 'Lamaranmu sedang diproses. HR akan menghubungi lewat WhatsApp.']);
    }
    foreach (['DITERIMA', 'DITOLAK', 'MUNDUR'] as $tahap) {
        $l->update(['tahap' => $tahap, 'alasan_tolak' => 'RAHASIA-ALASAN', 'catatan' => 'RAHASIA-CATATAN']);
        $r = $cek();
        expect($r->json('data.status'))->toBe('SELESAI')
            ->and($r->json('data.keterangan'))->toBe('Proses seleksi untuk lamaran ini sudah selesai. Terima kasih sudah melamar.')
            ->and($r->getContent())->not->toContain('RAHASIA')->and($r->getContent())->not->toContain($tahap);
    }
});

it('gives one and the same 404 for every kind of miss', function () {
    $low = karirLowongan();
    $bukti = karirKirim(karirIsian($low, ['hp' => '0812 7788 1020']))->assertCreated()->json('data.nomor_bukti');
    $badan = null;
    foreach ([['nomor_bukti' => $bukti, 'hp' => '0812 7788 9999'], ['nomor_bukti' => 'LM-AAAAAA', 'hp' => '0812 7788 1020'],
        ['nomor_bukti' => $bukti, 'hp' => 'bukan nomor'], ['nomor_bukti' => '', 'hp' => ''], ['nomor_bukti' => ['x'], 'hp' => ['y']], []] as $in) {
        $r = karirStatus($in)->assertNotFound();
        expect($r->json('error.code'))->toBe('tidak_ditemukan')->and($r->json('error.message'))->toBe('Nomor bukti atau nomor WhatsApp tidak cocok.');
        $badan ??= $r->getContent();
        expect($r->getContent())->toBe($badan);
    }
});

it('stops a caller after 10 failed guesses an hour, even with the right answer, but not for successes', function () {
    $low = karirLowongan();
    $bukti = karirKirim(karirIsian($low, ['hp' => '0812 7788 1020']))->assertCreated()->json('data.nomor_bukti');
    for ($i = 0; $i < 5; $i++) {
        karirStatus(['nomor_bukti' => $bukti, 'hp' => '0812 7788 1020'])->assertOk();
    }
    for ($i = 0; $i < 10; $i++) {
        karirStatus(['nomor_bukti' => $bukti, 'hp' => '0812 0000 000'.$i])->assertNotFound();
    }
    $r = karirStatus(['nomor_bukti' => $bukti, 'hp' => '0812 7788 1020'])->assertStatus(429);
    expect($r->json('error.code'))->toBe('terlalu_sering');
});

it('counts failed guesses per caller behind a trusted proxy', function () {
    $low = karirLowongan();
    $bukti = karirKirim(karirIsian($low, ['hp' => '0812 7788 1020']))->assertCreated()->json('data.nomor_bukti');
    config(['laksamana.karir.trusted_proxies' => ['127.0.0.1']]);
    $dari = fn (string $ip, string $hp) => test()->postJson('/api/v1/karir/status', ['nomor_bukti' => $bukti, 'hp' => $hp], ['X-Forwarded-For' => $ip]);
    for ($i = 0; $i < 10; $i++) {
        $dari('203.0.113.7', '0812 1111 222'.$i)->assertNotFound();
    }
    $dari('203.0.113.7', '0812 7788 1020')->assertStatus(429);
    $dari('203.0.113.8', '0812 7788 1020')->assertOk();
});

it('shares the invitation rate limit of 30 requests a minute', function () {
    $low = karirLowongan();
    $bukti = karirKirim(karirIsian($low, ['hp' => '0812 7788 1020']))->assertCreated()->json('data.nomor_bukti');
    for ($i = 0; $i < 30; $i++) {
        karirStatus(['nomor_bukti' => $bukti, 'hp' => '0812 7788 1020'])->assertOk();
    }
    expect(karirStatus(['nomor_bukti' => $bukti, 'hp' => '0812 7788 1020'])->assertStatus(429)->json('error.code'))->toBe('terlalu_sering');
});

// ---------------------------------------------------------------- 7. Pekerja Harian pool

it('shows no pool while HR has not chosen one', function () {
    karirLowongan(['posisi' => 'Runner', 'slug' => 'runner', 'jenis_kerja' => 'PEKERJA_HARIAN']);
    $r = test()->getJson('/api/v1/karir/lowongan')->assertOk();
    expect($r->json('data'))->toHaveKey('pool_dw')->and($r->json('data.pool_dw'))->toBeNull();
});

it('lets HR pick a Pekerja Harian vacancy and shows it as the sign-up pool', function () {
    $ph = karirLowongan(['posisi' => 'Runner', 'slug' => 'runner', 'jenis_kerja' => 'PEKERJA_HARIAN']);
    karirLowongan();
    $s = app(HrisSettingsService::class);
    expect($s->save(['karirPoolDw' => $ph->id])['karirPoolDw'])->toBe($ph->id);
    expect(test()->getJson('/api/v1/karir/lowongan')->json('data.pool_dw'))->toBe(['slug' => 'runner', 'posisi' => 'Runner']);

    // The pool is not listed on the front page when it is link-only, but its card address carries the code.
    $ph->update(['tampil' => 'LINK']);
    expect(test()->getJson('/api/v1/karir/lowongan')->json('data.pool_dw'))->toBe(['slug' => 'runner-abcd2345', 'posisi' => 'Runner']);
    test()->getJson('/api/v1/karir/lowongan/runner-abcd2345')->assertOk();

    expect($s->save(['karirPoolDw' => null])['karirPoolDw'])->toBeNull()
        ->and(test()->getJson('/api/v1/karir/lowongan')->json('data.pool_dw'))->toBeNull();
    expect($s->save(['karirPoolDw' => ['lowongan_id' => $ph->id]])['karirPoolDw'])->toBe($ph->id)
        ->and($s->save(['karirPoolDw' => ''])['karirPoolDw'])->toBeNull();
});

it('refuses a pool that is not a Pekerja Harian vacancy', function () {
    $kar = karirLowongan();
    $s = app(HrisSettingsService::class);
    expect(hrisError(fn () => $s->save(['karirPoolDw' => $kar->id]))->status)->toBe(422)
        ->and(hrisError(fn () => $s->save(['karirPoolDw' => 'tidak-ada']))->status)->toBe(422)
        ->and(hrisError(fn () => $s->save(['karirPoolDw' => ['lowongan_id' => ['x']]]))->status)->toBe(422)
        ->and($s->get('karirPoolDw'))->toBeNull();
    test()->putJson('/api/v1/hris/settings', ['data' => ['karirPoolDw' => $kar->id]], karirHr())->assertStatus(422);
    $ph = karirLowongan(['posisi' => 'Runner', 'slug' => 'runner', 'jenis_kerja' => 'PEKERJA_HARIAN']);
    test()->putJson('/api/v1/hris/settings', ['data' => ['karirPoolDw' => $ph->id]], karirHr())->assertOk();
    expect(test()->getJson('/api/v1/hris/settings', karirHr())->json('data.karirPoolDw'))->toBe($ph->id);
});

it('hides the pool again when the vacancy closes, lapses or is no longer Pekerja Harian', function () {
    $ph = karirLowongan(['posisi' => 'Runner', 'slug' => 'runner', 'jenis_kerja' => 'PEKERJA_HARIAN']);
    app(HrisSettingsService::class)->save(['karirPoolDw' => $ph->id]);
    $pool = fn () => test()->getJson('/api/v1/karir/lowongan')->json('data.pool_dw');
    expect($pool())->not->toBeNull();

    $ph->update(['tutup_tgl' => PunchRules::tglWib(PunchRules::ms() - 86400000)]);
    expect($pool())->toBeNull();
    $ph->update(['tutup_tgl' => null, 'status' => 'TUTUP']);
    expect($pool())->toBeNull();
    $ph->update(['status' => 'BUKA', 'jenis_kerja' => 'KARYAWAN']);
    expect($pool())->toBeNull();
    $ph->update(['jenis_kerja' => 'PEKERJA_HARIAN']);
    expect($pool())->toBe(['slug' => 'runner', 'posisi' => 'Runner']);
    $ph->update(['status' => 'DRAF', 'terbit_at' => null]);
    expect($pool())->toBeNull();
});

it('keeps the pool setting behind HR', function () {
    $ph = karirLowongan(['posisi' => 'Runner', 'slug' => 'runner', 'jenis_kerja' => 'PEKERJA_HARIAN']);
    test()->putJson('/api/v1/hris/settings', ['data' => ['karirPoolDw' => $ph->id]], ['Authorization' => 'Bearer '.hrisToken('u-arif')])->assertForbidden();
});

// ---------------------------------------------------------------- 8. duplicate a vacancy

it('copies a vacancy as a new draft without its address, stamps or request', function () {
    $sumber = karirLowongan(['tutup_tgl' => '2099-01-01', 'terbit_oleh' => 'HR Lama', 'tampil' => 'LINK', 'deskripsi' => 'Deskripsi HR']);
    $r = test()->postJson('/api/v1/hris/lowongan/'.$sumber->id.'/duplikat', [], karirHr())->assertCreated();
    $d = $r->json('data');

    expect($d['id'])->not->toBe($sumber->id)->and($d['status'])->toBe('DRAF')
        ->and($d)->toMatchArray(['posisi' => 'Barista', 'divisi' => 'bar', 'jenis_kerja' => 'KARYAWAN', 'jumlah' => 2, 'biaya_per_orang' => 3500000,
            'deskripsi' => 'Deskripsi HR', 'kriteria' => 'RAHASIA-KRITERIA', 'tentang_peran' => 'Meracik kopi.',
            'tanggung_jawab' => "- Menyeduh\n- Bersih-bersih", 'kualifikasi_publik' => '- Rapi', 'waktu_kerja' => ['PAGI', 'SORE'],
            'usia_min' => 18, 'tampil' => 'LINK'])
        ->and($d['slug'])->toBeNull()->and($d['kode_link'])->toBeNull()->and($d['url_publik'])->toBeNull()
        ->and($d['terbit_at'])->toBeNull()->and($d['terbit_oleh'])->toBe('')->and($d['tutup_tgl'])->toBeNull()
        ->and($d['permintaan_id'])->toBeNull();
    $baru = HrisLowongan::query()->findOrFail($d['id']);
    expect($baru->terbit_at)->toBeNull()->and($baru->slug)->toBeNull()
        ->and(HrisAudit::query()->where('aksi', 'lowongan_diduplikat')->where('ref_id', $baru->id)->exists())->toBeTrue();
    // The source is untouched and still the only public one.
    $sumber->refresh();
    expect($sumber->slug)->toBe('barista')->and($sumber->status)->toBe('BUKA');
    test()->getJson('/api/v1/karir/lowongan/barista-abcd2345')->assertOk();
});

it('duplicates a vacancy in any status and lets the copy be published with its own slug', function () {
    foreach (['DRAF', 'BUKA', 'TUTUP'] as $status) {
        $sumber = karirLowongan(['posisi' => 'Kasir', 'slug' => 'kasir-'.strtolower($status), 'status' => $status,
            'terbit_at' => $status === 'DRAF' ? null : now()]);
        $r = test()->postJson('/api/v1/hris/lowongan/'.$sumber->id.'/duplikat', [], karirHr())->assertCreated();
        expect($r->json('data.status'))->toBe('DRAF')->and($r->json('data.posisi'))->toBe('Kasir');
    }
    $salinan = HrisLowongan::query()->where('status', 'DRAF')->where('posisi', 'Kasir')->whereNull('slug')->orderBy('id')->first();
    $terbit = karirRekrutmen()->terbitkan(hrisMe('u-dwipa'), $salinan, []);
    expect($terbit->status)->toBe('BUKA')->and($terbit->slug)->toBe('kasir')->and($terbit->kode_link)->toHaveLength(8);
});

it('keeps duplicating behind HR and answers 404 for an unknown vacancy', function () {
    $sumber = karirLowongan();
    // HR first: the test auth guard keeps the first resolved user for the whole test.
    test()->postJson('/api/v1/hris/lowongan/01ARZ3NDEKTSV4RRFFQ69G5FAV/duplikat', [], karirHr())->assertNotFound();
    app('auth')->forgetGuards();
    test()->postJson('/api/v1/hris/lowongan/'.$sumber->id.'/duplikat', [], ['Authorization' => 'Bearer '.hrisToken('u-arif')])->assertForbidden();
    expect(HrisLowongan::query()->count())->toBe(1);
});

// ---------------------------------------------------------------- 9. new-application notice

it('tells HR how many website applications nobody has looked at yet', function () {
    $low = karirLowongan();
    $h = karirHr();
    expect(test()->getJson('/api/v1/hris/karir/ringkas', $h)->assertOk()->json('data'))->toBe(['lamaran_baru' => 0]);
    $kode = fn () => array_column(app(HrisPerhatianService::class)->untuk(hrisMe('u-dwipa')), 'kode');
    expect($kode())->not->toContain('lamaran_website_baru');

    karirKirim(karirIsian($low))->assertCreated();
    karirKirim(karirIsian($low))->assertCreated();
    // An application HR typed in is new too, but not from the website.
    app(HrisLamaranService::class)->buatLamaran(hrisMe('u-dwipa'), $low, ['nama' => 'Siti Aminah', 'hp' => '081200000001', 'sumber' => 'WA']);

    expect(test()->getJson('/api/v1/hris/karir/ringkas', $h)->json('data'))->toBe(['lamaran_baru' => 2]);
    $item = collect(app(HrisPerhatianService::class)->untuk(hrisMe('u-dwipa')))->firstWhere('kode', 'lamaran_website_baru');
    expect($item['pesan'])->toBe('2 lamaran baru dari website belum ditinjau.')
        ->and($item['layar'])->toBe('/kelola/rekrutmen/lamaran?tahap=BARU&sumber=WEBSITE');

    HrisLamaran::query()->where('sumber', 'WEBSITE')->first()->update(['tahap' => 'DISARING']);
    expect(test()->getJson('/api/v1/hris/karir/ringkas', $h)->json('data'))->toBe(['lamaran_baru' => 1]);
    HrisLamaran::query()->where('sumber', 'WEBSITE')->where('tahap', 'BARU')->first()->update(['tahap' => 'DITOLAK']);
    expect(test()->getJson('/api/v1/hris/karir/ringkas', $h)->json('data'))->toBe(['lamaran_baru' => 0])
        ->and($kode())->not->toContain('lamaran_website_baru');
});

it('keeps the new-application notice for HR only', function () {
    $low = karirLowongan();
    karirKirim(karirIsian($low))->assertCreated();
    test()->getJson('/api/v1/hris/karir/ringkas', ['Authorization' => 'Bearer '.hrisToken('u-arif')])->assertForbidden();
    expect(array_column(app(HrisPerhatianService::class)->untuk(hrisMe('u-arif')), 'kode'))->not->toContain('lamaran_website_baru');
});

// ---------------------------------------------------------------- 10. applicant source per vacancy

it('counts website applicants per source on every vacancy, "langsung" when there is none', function () {
    $a = karirLowongan();
    $b = karirLowongan(['posisi' => 'Waiter', 'slug' => 'waiter']);
    $kosong = karirLowongan(['posisi' => 'Kasir', 'slug' => 'kasir']);
    foreach (['wa', 'wa', 'ig', null] as $dari) {
        karirKirim(karirIsian($a, $dari === null ? [] : ['dari' => $dari]))->assertCreated();
    }
    karirKirim(karirIsian($b, ['dari' => 'fb']))->assertCreated();
    // Typed in by HR: not a website applicant, so not counted.
    app(HrisLamaranService::class)->buatLamaran(hrisMe('u-dwipa'), $a, ['nama' => 'Siti Aminah', 'hp' => '081200000001', 'sumber' => 'WA']);

    $r = test()->getJson('/api/v1/hris/lowongan', karirHr())->assertOk();
    $per = collect($r->json('data'))->keyBy('id');
    expect($per[$a->id]['asal_hitung'])->toBe(['wa' => 2, 'ig' => 1, 'langsung' => 1])
        ->and($per[$b->id]['asal_hitung'])->toBe(['fb' => 1])
        ->and($per[$kosong->id]['asal_hitung'])->toBe([]);
    // An empty count is an object on the wire, never a list.
    expect($r->getContent())->toContain('"asal_hitung":{}');
});

it('counts the source on a single vacancy answer and without a query per vacancy', function () {
    $low = karirLowongan();
    karirKirim(karirIsian($low, ['dari' => 'tiktok']))->assertCreated();
    $r = test()->patchJson('/api/v1/hris/lowongan/'.$low->id, ['berubah' => (int) $low->version, 'tentang_peran' => 'Baru.'], karirHr())->assertOk();
    expect($r->json('data.asal_hitung'))->toBe(['tiktok' => 1]);

    foreach (range(1, 6) as $i) {
        $x = karirLowongan(['posisi' => 'Posisi '.$i, 'slug' => 'posisi-'.$i]);
        karirKirim(karirIsian($x, ['dari' => 'ig']))->assertCreated();
    }
    $asalQueries = 0;
    DB::connection('core')->listen(function ($q) use (&$asalQueries) {
        if (str_contains($q->sql, 'group by') && str_contains($q->sql, '`asal`')) {
            $asalQueries++;
        }
    });
    test()->getJson('/api/v1/hris/lowongan', karirHr())->assertOk();
    expect($asalQueries)->toBe(1);
});
