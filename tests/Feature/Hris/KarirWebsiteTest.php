<?php

use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisKandidat;
use App\Modules\Hris\Models\HrisKarirPersetujuan;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisKarirService;
use App\Modules\Hris\Services\HrisLamaranService;
use App\Modules\Hris\Services\HrisSettingsService;
use App\Modules\Hris\Services\PunchRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/karir_helpers.php';

/*
 * Recruitment phase 4 (plan 2026-11-21): the public career website API under
 * /api/v1/karir and the HR changes behind it. The public routes take no
 * token; the HR routes go through the service or one bearer per test.
 */

beforeEach(function () {
    Storage::fake('local');
    hrisMakeHr('u-dwipa');
    karirDivisi('bar', ['nama' => 'Bar', 'karir_ringkas' => 'Meracik minuman.', 'karir_deskripsi' => 'Tim bar kami.']);
});

// ---------------------------------------------------------------- public reads

it('lists only open published website vacancies, grouped by division', function () {
    karirDivisi('dapur', ['nama' => 'Dapur', 'urutan' => 20]);
    karirLowongan(['posisi' => 'Barista']);
    karirLowongan(['posisi' => 'Juru Masak', 'divisi' => 'dapur', 'slug' => 'juru-masak', 'jenis_kerja' => 'PEKERJA_HARIAN', 'waktu_kerja' => ['MALAM']]);
    karirLowongan(['posisi' => 'Draf', 'slug' => 'draf', 'status' => 'DRAF', 'terbit_at' => null]);
    karirLowongan(['posisi' => 'Tutup', 'slug' => 'tutup', 'status' => 'TUTUP']);
    karirLowongan(['posisi' => 'Kemarin', 'slug' => 'kemarin', 'tutup_tgl' => PunchRules::tglWib(PunchRules::ms() - 86400000)]);
    karirLowongan(['posisi' => 'Hari Ini', 'slug' => 'hari-ini', 'tutup_tgl' => PunchRules::tglWib(PunchRules::ms())]);
    karirLowongan(['posisi' => 'Rahasia', 'slug' => 'rahasia', 'tampil' => 'LINK']);

    $r = test()->getJson('/api/v1/karir/lowongan')->assertOk();
    expect($r->json('data.jumlah'))->toBe(3)
        ->and(collect($r->json('data.divisi'))->pluck('kode')->all())->toBe(['bar', 'dapur'])
        ->and($r->json('data.divisi.0.ringkas'))->toBe('Meracik minuman.')
        ->and(collect($r->json('data.divisi.0.lowongan'))->pluck('slug')->sort()->values()->all())->toBe(['barista', 'hari-ini'])
        ->and($r->json('data.filter.jenis'))->toBe(['KARYAWAN', 'PEKERJA_HARIAN'])
        ->and($r->json('data.filter.waktu'))->toBe(['PAGI', 'SORE', 'MALAM'])
        ->and($r->json('data.filter.divisi.1'))->toBe(['kode' => 'dapur', 'nama' => 'Dapur', 'jumlah' => 1])
        ->and($r->json('data.instagram'))->toBe('https://instagram.com/laksamanamuda.id');
});

it('filters by search text, division, job type and shift', function () {
    karirDivisi('dapur', ['nama' => 'Dapur', 'urutan' => 20]);
    karirLowongan(['posisi' => 'Barista']);
    karirLowongan(['posisi' => 'Juru Masak', 'divisi' => 'dapur', 'slug' => 'juru-masak', 'jenis_kerja' => 'PEKERJA_HARIAN', 'waktu_kerja' => ['MALAM']]);

    $slugs = fn (string $q) => collect(test()->getJson('/api/v1/karir/lowongan?'.$q)->assertOk()->json('data.divisi'))
        ->flatMap(fn ($d) => collect($d['lowongan'])->pluck('slug'))->all();
    expect($slugs('q=BARI'))->toBe(['barista'])
        ->and($slugs('q=dapur'))->toBe(['juru-masak'])
        ->and($slugs('divisi=bar'))->toBe(['barista'])
        ->and($slugs('divisi=bar,dapur'))->toHaveCount(2)
        ->and($slugs('jenis=PEKERJA_HARIAN'))->toBe(['juru-masak'])
        ->and($slugs('waktu=MALAM'))->toBe(['juru-masak'])
        ->and($slugs('waktu=PAGI&jenis=PEKERJA_HARIAN'))->toBe([])
        ->and($slugs('q=tidak-ada'))->toBe([]);
    // A filter with no match keeps the sidebar options and an empty list, never an error.
    $kosong = test()->getJson('/api/v1/karir/lowongan?q=tidak-ada')->assertOk();
    expect($kosong->json('data.jumlah'))->toBe(0)->and($kosong->json('data.divisi'))->toBe([])
        ->and($kosong->json('data.filter.divisi'))->toHaveCount(2);
});

it('never leaks internal fields in the list or the detail', function () {
    karirLowongan();
    $list = test()->getJson('/api/v1/karir/lowongan')->assertOk();
    $detail = test()->getJson('/api/v1/karir/lowongan/barista')->assertOk();

    expect(array_keys($list->json('data.divisi.0.lowongan.0')))->toBe(['slug', 'posisi', 'jenis_kerja', 'waktu_kerja', 'usia_min', 'tutup_tgl'])
        ->and(array_keys($detail->json('data')))->toBe(['slug', 'posisi', 'jenis_kerja', 'divisi', 'tentang_peran', 'tanggung_jawab', 'kualifikasi',
            'waktu_kerja', 'usia_min', 'tutup_tgl', 'terbit_at', 'terbuka', 'hanya_link'])
        ->and(array_keys($detail->json('data.divisi')))->toBe(['kode', 'nama', 'ringkas', 'deskripsi']);
    $low = HrisLowongan::query()->firstOrFail();
    foreach ([$list->getContent(), $detail->getContent()] as $body) {
        foreach (['RAHASIA-KRITERIA', 'RAHASIA-DESKRIPSI', '3500000', $low->id, $low->permintaan_id, 'biaya', 'hitung', 'kode_link', 'abcd2345', 'kriteria'] as $rahasia) {
            expect($body)->not->toContain($rahasia);
        }
    }
    // The list carries a vacancy count by design; the detail has no counts at all.
    expect($detail->getContent())->not->toContain('jumlah');
});

it('never caches public answers', function () {
    karirLowongan();
    foreach (['/api/v1/karir/lowongan', '/api/v1/karir/lowongan/barista', '/api/v1/karir/persetujuan'] as $uri) {
        $r = test()->getJson($uri)->assertOk()->assertHeaderMissing('ETag');
        expect($r->headers->get('Cache-Control'))->toContain('no-store');
    }
});

it('opens a vacancy by slug, closed ones too, and link-only ones only with the code', function () {
    karirLowongan();
    karirLowongan(['posisi' => 'Kasir', 'slug' => 'kasir', 'status' => 'TUTUP']);
    karirLowongan(['posisi' => 'Penyanyi', 'slug' => 'penyanyi', 'tampil' => 'LINK', 'kode_link' => 'xyz98765']);
    karirLowongan(['posisi' => 'Draf', 'slug' => 'draf', 'status' => 'DRAF', 'terbit_at' => null]);

    $ok = test()->getJson('/api/v1/karir/lowongan/barista')->assertOk();
    expect($ok->json('data.terbuka'))->toBeTrue()->and($ok->json('data.hanya_link'))->toBeFalse()
        ->and($ok->json('data.divisi.deskripsi'))->toBe('Tim bar kami.')
        ->and($ok->json('data.waktu_kerja'))->toBe(['PAGI', 'SORE'])->and($ok->json('data.usia_min'))->toBe(18)
        ->and($ok->json('data.terbit_at'))->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');
    // WEBSITE ones also answer with the code.
    test()->getJson('/api/v1/karir/lowongan/barista-abcd2345')->assertOk()->assertJsonPath('data.slug', 'barista');

    expect(test()->getJson('/api/v1/karir/lowongan/kasir')->assertOk()->json('data.terbuka'))->toBeFalse();
    test()->getJson('/api/v1/karir/lowongan/penyanyi')->assertNotFound()->assertJsonPath('error.code', 'not_found');
    $link = test()->getJson('/api/v1/karir/lowongan/penyanyi-xyz98765')->assertOk();
    expect($link->json('data.hanya_link'))->toBeTrue();
    test()->getJson('/api/v1/karir/lowongan/draf')->assertNotFound();
    test()->getJson('/api/v1/karir/lowongan/tidak-ada')->assertNotFound()->assertJsonPath('error.code', 'not_found');
});

it('serves the active consent text with the HR contact', function () {
    app(HrisSettingsService::class)->save(['karirKontakHr' => 'HR: 0812-0000-1111']);
    $r = test()->getJson('/api/v1/karir/persetujuan')->assertOk();
    expect($r->json('data.versi'))->toBe(1)->and($r->json('data.rekrutmen'))->not->toBe('')
        ->and($r->json('data.simpan'))->not->toBe('')->and($r->json('data.kontak_hr'))->toBe('HR: 0812-0000-1111');
});

it('answers CORS for the career origins on /karir only', function () {
    config(['laksamana.karir.origins' => ['https://career.laksamanamuda.id']]);
    $asal = ['Origin' => 'https://career.laksamanamuda.id'];
    test()->withHeaders($asal)->getJson('/api/v1/karir/persetujuan')->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', 'https://career.laksamanamuda.id');
    // With one allowed origin the CORS library always names that origin; a foreign
    // origin must never be echoed back.
    $asing = test()->withHeaders(['Origin' => 'https://evil.example'])->getJson('/api/v1/karir/persetujuan');
    expect($asing->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://evil.example');
    test()->withHeaders($asal)->getJson('/api/v1/hris/settings')->assertHeaderMissing('Access-Control-Allow-Origin');

    $pre = test()->call('OPTIONS', '/api/v1/karir/lamaran', [], [], [], ['HTTP_ORIGIN' => 'https://career.laksamanamuda.id',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type']);
    expect($pre->getStatusCode())->toBe(204)->and($pre->headers->get('Access-Control-Allow-Origin'))->toBe('https://career.laksamanamuda.id');
});

// ---------------------------------------------------------------- submit

it('stores a website application with its consent trail and a private CV', function () {
    $low = karirLowongan();
    $isian = karirIsian($low, ['dari' => 'WA', 'email' => 'rina@example.com', 'setuju_simpan' => '1']);
    $r = karirKirim($isian + ['cv' => karirCv()])->assertCreated();

    expect($r->json('data.nomor_bukti'))->toMatch('/^LM-[2-9A-HJ-NP-Z]{6}$/')->and($r->json('data.posisi'))->toBe('Barista')
        ->and($r->json('data.waktu'))->toMatch('/Z$/');
    $l = HrisLamaran::query()->firstOrFail();
    $k = HrisKandidat::query()->firstOrFail();
    expect($l->sumber)->toBe('WEBSITE')->and($l->tahap)->toBe('PRASELEKSI')->and($l->asal)->toBe('wa')->and($l->nomor_sama)->toBeFalse()
        ->and($l->nomor_bukti)->toBe($r->json('data.nomor_bukti'))->and($l->kunci_kirim)->toBe($isian['kunci'])
        ->and($l->formulir)->toEqual(['pengalaman_lama' => 'SATU_TIGA', 'pengalaman' => 'Dua tahun jadi barista.', 'domisili' => 'Payung Sekaki',
            'kesiapan' => 'SEMINGGU', 'email' => 'rina@example.com'])
        ->and($l->cv_nama)->toBe('cv.pdf')->and($l->teks_cv)->toContain('Barista berpengalaman')
        ->and($k->nama)->toBe('Rina Pratiwi')->and($k->hp)->toBe('+6281277881020')->and($k->sumber_awal)->toBe('WEBSITE');
    Storage::disk('local')->assertExists($l->cv_path);
    expect($l->cv_path)->toStartWith('hris-cv/');

    $rows = HrisKarirPersetujuan::query()->where('lamaran_id', $l->id)->orderBy('jenis')->get();
    $aktif = app(HrisKarirService::class)->persetujuan();
    expect($rows->pluck('jenis')->all())->toBe(['REKRUTMEN', 'SIMPAN'])
        ->and($rows[0]->teks)->toBe($aktif['rekrutmen'])->and($rows[1]->teks)->toBe($aktif['simpan'])
        ->and($rows->pluck('setuju')->all())->toBe([true, true])->and($rows->pluck('versi')->unique()->all())->toBe([1])
        ->and($rows[0]->cv_sha256)->toBe(hash('sha256', karirPdf()))->and($rows[0]->ip_hash)->toHaveLength(64)
        ->and($rows[0]->ip_hash)->not->toContain('127.0.0.1')->and((int) $rows[0]->waktu)->toBeGreaterThan(0);
    expect(HrisAudit::query()->where('aksi', 'lamaran_website')->where('ref_id', $l->id)->exists())->toBeTrue();
});

it('records a "no" to keeping data as its own row', function () {
    $low = karirLowongan();
    karirKirim(karirIsian($low, ['setuju_simpan' => '0']))->assertCreated();
    $simpan = HrisKarirPersetujuan::query()->where('jenis', 'SIMPAN')->firstOrFail();
    expect($simpan->setuju)->toBeFalse()->and($simpan->cv_sha256)->toBeNull();
});

it('applies without a CV', function () {
    $low = karirLowongan();
    karirKirim(karirIsian($low))->assertCreated();
    $l = HrisLamaran::query()->firstOrFail();
    expect($l->cv_path)->toBeNull()->and($l->teks_cv)->toBeNull();
});

it('keeps a PDF without readable text and still saves the application', function () {
    $low = karirLowongan();
    karirKirim(karirIsian($low) + ['cv' => karirCv("%PDF-1.4\n1 0 obj\n<< /Length 5 >>\nstream\n\x00\x01\x02\nendstream\nendobj\ntrailer\n<<>>\n")])->assertCreated();
    $l = HrisLamaran::query()->firstOrFail();
    expect($l->cv_path)->not->toBeNull()->and($l->teks_cv)->toBeNull();
});

it('asks Pekerja Harian for availability slots instead of readiness', function () {
    $low = karirLowongan(['posisi' => 'Runner', 'slug' => 'runner', 'jenis_kerja' => 'PEKERJA_HARIAN']);
    $r = karirKirim(karirIsian($low, ['ketersediaan_slot' => []]))->assertStatus(422);
    expect($r->json('error.code'))->toBe('validation_failed')->and(array_keys($r->json('error.details.fields')))->toBe(['ketersediaan_slot']);

    karirKirim(karirIsian($low, ['kesiapan' => '']))->assertCreated();
    expect(HrisLamaran::query()->firstOrFail()->formulir)
        ->toMatchArray(['ketersediaan_slot' => ['SEN_PAGI', 'SEN_MALAM'], 'ketersediaan' => 'Senin sampai Jumat malam'])
        ->not->toHaveKey('kesiapan');
});

it('reports field errors in Indonesian next to the field', function () {
    $low = karirLowongan();
    $r = karirKirim(['slug' => $low->slug, 'kunci' => Str::random(24), 'situs' => '', 'mulai_ms' => PunchRules::ms() - 20000,
        'versi_persetujuan' => 1, 'hp' => '12ab', 'email' => 'bukan-email'])->assertStatus(422);
    $f = $r->json('error.details.fields');
    expect($r->json('error.code'))->toBe('validation_failed')
        ->and($f['nama'])->toBe('Nama wajib diisi.')->and($f['hp'])->toContain('Nomor WhatsApp')
        ->and($f['domisili'])->toBe('Domisili wajib diisi.')->and($f['pengalaman_lama'])->toBe('Lama pengalaman wajib diisi.')
        ->and($f['kesiapan'])->toBe('Kesiapan mulai kerja wajib diisi.')->and($f['email'])->toBe('Format email belum benar.')
        ->and($f['setuju_rekrutmen'])->toContain('persetujuan')->and($f)->not->toHaveKey('pengalaman')
        ->and(HrisLamaran::query()->count())->toBe(0);
});

it('refuses a missing recruitment consent but lets the keep-data choice stay off', function () {
    $low = karirLowongan();
    karirKirim(karirIsian($low, ['setuju_rekrutmen' => '0']))->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['fields' => ['setuju_rekrutmen']]]]);
    $isian = karirIsian($low);
    unset($isian['setuju_simpan']);
    karirKirim($isian)->assertCreated();
    expect(HrisKarirPersetujuan::query()->where('jenis', 'SIMPAN')->value('setuju'))->toBeFalse();
});

it('rejects a file that is neither PDF nor a photo by its content, whatever its name says', function () {
    $low = karirLowongan();
    $pesan = 'CV harus berupa PDF atau foto (JPG, PNG).';
    $r = karirKirim(karirIsian($low) + ['cv' => karirCv('MZ bukan pdf, hanya diberi nama .pdf')])->assertStatus(422);
    expect($r->json('error.details.fields.cv'))->toBe($pesan);
    $r = karirKirim(karirIsian($low) + ['cv' => karirCv('GIF89a'.str_repeat('x', 40), 'cv.jpg')])->assertStatus(422);
    expect($r->json('error.details.fields.cv'))->toBe($pesan);
    $r = karirKirim(karirIsian($low) + ['cv' => karirCv('RIFF'.str_repeat('x', 40), 'cv.webp')])->assertStatus(422);
    expect($r->json('error.details.fields.cv'))->toBe($pesan)
        ->and(HrisLamaran::query()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('rejects a CV over 5 MB with advice that helps', function () {
    $low = karirLowongan();
    $r = karirKirim(karirIsian($low) + ['cv' => UploadedFile::fake()->create('besar.pdf', 5200)])->assertStatus(422);
    expect($r->json('error.details.fields.cv'))
        ->toBe('Ukuran CV maksimal 5 MB. Simpan ulang dari Canva atau aplikasi lain dengan ukuran lebih kecil.');
});

it('answers a closed or unknown vacancy without saving anything', function () {
    $tutup = karirLowongan(['slug' => 'tutup', 'status' => 'TUTUP']);
    karirKirim(karirIsian($tutup))->assertStatus(409)->assertJsonPath('error.code', 'lowongan_tutup');
    $lewat = karirLowongan(['posisi' => 'Lewat', 'slug' => 'lewat', 'tutup_tgl' => PunchRules::tglWib(PunchRules::ms() - 86400000)]);
    karirKirim(karirIsian($lewat))->assertStatus(409)->assertJsonPath('error.code', 'lowongan_tutup');
    karirKirim(karirIsian($tutup, ['slug' => 'tidak-ada']))->assertNotFound()->assertJsonPath('error.code', 'not_found');
    expect(HrisKandidat::query()->count())->toBe(0);
});

it('fakes success for a filled honeypot or a too-fast form and stores nothing', function () {
    $low = karirLowongan();
    $a = karirKirim(karirIsian($low, ['situs' => 'http://spam.example']))->assertCreated();
    $b = karirKirim(karirIsian($low, ['mulai_ms' => PunchRules::ms() - 500]))->assertCreated();
    foreach ([$a, $b] as $r) {
        expect($r->json('data.nomor_bukti'))->toMatch('/^LM-[2-9A-HJ-NP-Z]{6}$/')->and($r->json('data.posisi'))->toBe('Barista');
    }
    expect(HrisLamaran::query()->count())->toBe(0)->and(HrisKandidat::query()->count())->toBe(0)
        ->and(HrisKarirPersetujuan::query()->count())->toBe(0);
});

it('answers a repeated form key with the same receipt and one application', function () {
    $low = karirLowongan();
    $isian = karirIsian($low);
    $satu = karirKirim($isian)->assertCreated();
    $dua = karirKirim($isian)->assertOk();
    expect($dua->json('data'))->toBe($satu->json('data'))->and(HrisLamaran::query()->count())->toBe(1)
        ->and(HrisKandidat::query()->count())->toBe(1);
    // A fresh key from the same phone is a new application.
    karirKirim(karirIsian($low, ['hp' => '0812 7788 1020']))->assertCreated();
    expect(HrisLamaran::query()->count())->toBe(2);
});

it('flags a shared phone number for HR without telling the applicant anything', function () {
    $low = karirLowongan();
    $lama = app(HrisLamaranService::class)->buatLamaran(hrisMe('u-dwipa'), karirLowongan(['posisi' => 'Waiter', 'slug' => 'waiter']),
        ['nama' => 'Siti Aminah Lama', 'hp' => '081277881020', 'sumber' => 'WA']);

    $r = karirKirim(karirIsian($low))->assertCreated();
    expect($r->getContent())->not->toContain('Siti')->and($r->getContent())->not->toContain('nomor_sama')
        ->and(array_keys($r->json('data')))->toBe(['nomor_bukti', 'posisi', 'waktu']);
    $baru = HrisLamaran::query()->where('sumber', 'WEBSITE')->firstOrFail();
    expect($baru->nomor_sama)->toBeTrue()->and($baru->kandidat_id)->not->toBe($lama->kandidat_id)
        ->and(HrisKandidat::query()->count())->toBe(2)
        ->and(HrisKandidat::query()->findOrFail($lama->kandidat_id)->nama)->toBe('Siti Aminah Lama');

    $hr = test()->getJson('/api/v1/hris/lamaran/'.$baru->id, ['Authorization' => 'Bearer '.hrisToken('u-dwipa')])->assertOk();
    expect($hr->json('data.nomor_sama'))->toBeTrue()->and($hr->json('data.asal'))->toBeNull()
        ->and($hr->json('data.nomor_bukti'))->toBe($baru->nomor_bukti)
        ->and($hr->json('data.formulir.pengalaman'))->toBe('Dua tahun jadi barista.')
        ->and(collect($hr->json('data.persetujuan'))->pluck('jenis')->all())->toBe(['REKRUTMEN', 'SIMPAN'])
        ->and(array_keys($hr->json('data.persetujuan.0')))->toBe(['jenis', 'versi', 'setuju', 'waktu']);
});

it('refuses a form filled against an older consent text', function () {
    $low = karirLowongan();
    $isian = karirIsian($low);
    app(HrisSettingsService::class)->save(['karirPersetujuan' => ['rekrutmen' => 'Teks rekrutmen baru.', 'simpan' => 'Teks simpan baru.']]);

    $r = karirKirim($isian)->assertStatus(409);
    expect($r->json('error.code'))->toBe('persetujuan_berubah')->and($r->json('error.details.versi'))->toBe(2)
        ->and($r->json('error.details.rekrutmen'))->toBe('Teks rekrutmen baru.')->and(HrisLamaran::query()->count())->toBe(0);
    karirKirim(['versi_persetujuan' => 2] + $isian)->assertCreated();
    $baris = HrisKarirPersetujuan::query()->where('jenis', 'REKRUTMEN')->firstOrFail();
    expect($baris->teks)->toBe('Teks rekrutmen baru.')->and($baris->versi)->toBe(2);
});

it('limits submissions to 10 an hour per caller and counts callers behind a trusted proxy apart', function () {
    $low = karirLowongan();
    $bot = fn (string $ip) => test()->post('/api/v1/karir/lamaran', karirIsian($low, ['situs' => 'x']), ['Accept' => 'application/json', 'X-Forwarded-For' => $ip]);
    config(['laksamana.karir.trusted_proxies' => ['127.0.0.1']]);
    for ($i = 0; $i < 10; $i++) {
        $bot('203.0.113.7')->assertCreated();
    }
    $bot('203.0.113.7')->assertStatus(429)->assertJsonPath('error.code', 'terlalu_sering');
    $bot('203.0.113.8')->assertCreated();
});

it('ignores X-Forwarded-For when the proxy is not trusted', function () {
    $low = karirLowongan();
    config(['laksamana.karir.trusted_proxies' => []]);
    for ($i = 0; $i < 10; $i++) {
        test()->post('/api/v1/karir/lamaran', karirIsian($low, ['situs' => 'x']), ['Accept' => 'application/json', 'X-Forwarded-For' => '198.51.100.'.$i])->assertCreated();
    }
    test()->post('/api/v1/karir/lamaran', karirIsian($low, ['situs' => 'x']), ['Accept' => 'application/json', 'X-Forwarded-For' => '198.51.100.99'])
        ->assertStatus(429);
});

it('marks a person who declined keeping data for removal right after the decision', function () {
    $low = karirLowongan();
    karirKirim(karirIsian($low, ['setuju_simpan' => '0']))->assertCreated();
    karirKirim(karirIsian($low, ['hp' => '0813 1111 2222', 'nama' => 'Dewi Simpan', 'setuju_simpan' => '1']))->assertCreated();

    $tolak = function (string $nama) {
        $k = HrisKandidat::query()->where('nama', $nama)->firstOrFail();
        $l = HrisLamaran::query()->where('kandidat_id', $k->id)->firstOrFail();
        expect($k->hapus_setelah)->toBeNull();
        app(HrisLamaranService::class)->pindahTahap(hrisMe('u-dwipa'), $l, ['tahap' => 'DITOLAK', 'alasan' => 'Tidak sesuai kebutuhan', 'berubah' => (int) $l->version]);

        return HrisKandidat::query()->findOrFail($k->id)->hapus_setelah->format('Y-m-d');
    };
    $hariIni = PunchRules::tglWib(PunchRules::ms());
    expect($tolak('Rina Pratiwi'))->toBe($hariIni)
        ->and($tolak('Dewi Simpan'))->toBe(HrisBalanceService::tambahBulan($hariIni, 12));
});

it('removes consent rows together with the person on deletion', function () {
    $low = karirLowongan();
    karirKirim(karirIsian($low))->assertCreated();
    $k = HrisKandidat::query()->firstOrFail();
    app(HrisLamaranService::class)->hapusKandidat(hrisMe('u-dwipa'), $k, ['alasan' => 'Permintaan pelamar', 'berubah' => (int) $k->version]);
    expect(HrisKarirPersetujuan::query()->count())->toBe(0)->and(HrisLamaran::query()->count())->toBe(0);
});

// ---------------------------------------------------------------- HR side

it('gives a published vacancy a stable slug, a link code and the chosen display', function () {
    $draf = fn (string $posisi) => karirLowongan(['posisi' => $posisi, 'slug' => null, 'kode_link' => null, 'status' => 'DRAF', 'terbit_at' => null]);
    $a = karirRekrutmen()->terbitkan(hrisMe('u-dwipa'), $draf('Barista'), []);
    $b = karirRekrutmen()->terbitkan(hrisMe('u-dwipa'), $draf('Barista'), ['tampil' => 'LINK']);
    $c = karirRekrutmen()->terbitkan(hrisMe('u-dwipa'), $draf('Kasir Admin!'), []);

    expect($a->slug)->toBe('barista')->and($a->tampil)->toBe('WEBSITE')->and($a->kode_link)->toHaveLength(8)
        ->and($b->slug)->toBe('barista-2')->and($b->tampil)->toBe('LINK')->and($c->slug)->toBe('kasir-admin');
    $config = config('laksamana.karir.url');
    $bentuk = karirRekrutmen()->bentukLowongan($b);
    expect(karirRekrutmen()->bentukLowongan($a)['url_publik'])->toBe($config.'/lowongan/barista')
        ->and($bentuk['url_publik'])->toBe($config.'/lowongan/barista-2-'.$b->kode_link)
        ->and($bentuk)->toMatchArray(['slug' => 'barista-2', 'tampil' => 'LINK', 'tentang_peran' => 'Meracik kopi.', 'usia_min' => 18,
            'waktu_kerja' => ['PAGI', 'SORE']])
        ->and(HrisAudit::query()->where('aksi', 'lowongan_diterbitkan')->where('ref_id', $b->id)->first()->data)->toBe(['tampil' => 'LINK']);
    // The link code opens a LINK vacancy; the bare slug does not.
    test()->getJson('/api/v1/karir/lowongan/barista-2')->assertNotFound();
    test()->getJson('/api/v1/karir/lowongan/barista-2-'.$b->kode_link)->assertOk();
});

it('lets HR edit only the public fields of an open vacancy, and audits them', function () {
    $low = karirLowongan();
    $hr = hrisMe('u-dwipa');
    $l = karirRekrutmen()->ubahLowongan($hr, $low, ['berubah' => (int) $low->version, 'tentang_peran' => 'Baru.', 'waktu_kerja' => ['malam', 'pagi'],
        'usia_min' => null, 'tampil' => 'LINK', 'tutup_tgl' => '2099-01-01', 'deskripsi' => 'Catatan HR', 'posisi' => 'Barista', 'jumlah' => 2,
        'biaya_per_orang' => 3500000, 'kriteria' => 'RAHASIA-KRITERIA']);
    expect($l->tentang_peran)->toBe('Baru.')->and($l->waktu_kerja)->toBe(['PAGI', 'MALAM'])->and($l->usia_min)->toBeNull()
        ->and($l->tampil)->toBe('LINK')->and($l->tutup_tgl->format('Y-m-d'))->toBe('2099-01-01')->and($l->slug)->toBe('barista');
    $audit = HrisAudit::query()->where('aksi', 'lowongan_publik_diubah')->where('ref_id', $l->id)->firstOrFail();
    expect($audit->data['kunci'])->toEqualCanonicalizing(['tentang_peran', 'waktu_kerja', 'usia_min', 'tampil', 'tutup_tgl', 'deskripsi']);

    foreach ([['posisi' => 'Barista Senior'], ['jumlah' => 5], ['biaya_per_orang' => 1], ['kriteria' => 'lain']] as $dilarang) {
        $e = hrisError(fn () => karirRekrutmen()->ubahLowongan($hr, $l->fresh(), $dilarang));
        expect($e->status)->toBe(422);
    }
    expect(hrisError(fn () => karirRekrutmen()->ubahLowongan($hr, $l->fresh(), ['waktu_kerja' => ['SIANG']]))->status)->toBe(422)
        ->and(hrisError(fn () => karirRekrutmen()->ubahLowongan($hr, $l->fresh(), ['usia_min' => 5]))->status)->toBe(422)
        ->and(hrisError(fn () => karirRekrutmen()->ubahLowongan($hr, $l->fresh(), ['tampil' => 'SEMUA']))->status)->toBe(422);
    $tutup = karirLowongan(['posisi' => 'Tutup', 'slug' => 'tutup', 'status' => 'TUTUP']);
    expect(hrisError(fn () => karirRekrutmen()->ubahLowongan($hr, $tutup, ['tentang_peran' => 'x']))->status)->toBe(422);
});

it('still edits a draft in full and keeps the old cost audit', function () {
    $low = karirLowongan(['status' => 'DRAF', 'terbit_at' => null, 'slug' => null]);
    $l = karirRekrutmen()->ubahLowongan(hrisMe('u-dwipa'), $low, ['posisi' => 'Barista Senior', 'jumlah' => 4, 'biaya_per_orang' => 4000000]);
    expect($l->posisi)->toBe('Barista Senior')->and((int) $l->jumlah)->toBe(4)
        ->and(HrisAudit::query()->where('aksi', 'lowongan_draf_diubah')->where('ref_id', $l->id)->first()->data['biaya_per_orang'])
        ->toBe(['lama' => 3500000, 'baru' => 4000000]);
});

it('gives an address to an open vacancy that predates the career website when HR saves it', function () {
    $low = karirLowongan(['slug' => null, 'kode_link' => null]);
    expect(karirRekrutmen()->bentukLowongan($low)['url_publik'])->toBeNull();
    $l = karirRekrutmen()->ubahLowongan(hrisMe('u-dwipa'), $low, ['tentang_peran' => 'Isi.']);
    expect($l->slug)->toBe('barista')->and($l->kode_link)->toHaveLength(8)
        ->and(HrisAudit::query()->where('aksi', 'lowongan_publik_diubah')->first()->data['kunci'])->toContain('slug');
});

it('keeps vacancy edits behind HR over HTTP', function () {
    $low = karirLowongan();
    $r = test()->patchJson('/api/v1/hris/lowongan/'.$low->id, ['berubah' => (int) $low->version, 'tentang_peran' => 'Lewat HTTP.', 'waktu_kerja' => ['MALAM']],
        ['Authorization' => 'Bearer '.hrisToken('u-dwipa')])->assertOk();
    expect($r->json('data.tentang_peran'))->toBe('Lewat HTTP.')->and($r->json('data.waktu_kerja'))->toBe(['MALAM'])
        ->and($r->json('data.url_publik'))->toEndWith('/lowongan/barista');
});

it('stores the public Divisi copy and shows it on the division shape', function () {
    $d = karirDivisi('bar');
    $r = test()->patchJson('/api/v1/hris/kelola/divisi/'.$d->id, ['berubah' => (int) $d->version, 'karir_ringkas' => 'Racik kopi dan minuman.',
        'karir_deskripsi' => 'Bar adalah jantung kedai.'], ['Authorization' => 'Bearer '.hrisToken('u-dwipa')])->assertOk();
    expect($r->json('data.karir_ringkas'))->toBe('Racik kopi dan minuman.')->and($r->json('data.karir_deskripsi'))->toBe('Bar adalah jantung kedai.');
    karirLowongan();
    expect(test()->getJson('/api/v1/karir/lowongan/barista')->json('data.divisi.ringkas'))->toBe('Racik kopi dan minuman.');
});

it('raises the consent version only when the wording changes', function () {
    $s = app(HrisSettingsService::class);
    $teks = ['rekrutmen' => 'A.', 'simpan' => 'B.'];
    expect($s->get('karirPersetujuan')['versi'])->toBe(1)
        ->and($s->save(['karirPersetujuan' => $teks])['karirPersetujuan']['versi'])->toBe(2)
        ->and($s->save(['karirPersetujuan' => $teks])['karirPersetujuan']['versi'])->toBe(2)
        ->and($s->save(['karirPersetujuan' => ['rekrutmen' => 'A.', 'simpan' => 'C.']])['karirPersetujuan']['versi'])->toBe(3)
        ->and($s->save(['karirKontakHr' => 'HR', 'karirInstagram' => 'https://instagram.com/lm'])['karirPersetujuan']['versi'])->toBe(3);
    expect(hrisError(fn () => $s->save(['karirPersetujuan' => ['rekrutmen' => '', 'simpan' => 'B.']]))->status)->toBe(422)
        ->and(hrisError(fn () => $s->save(['karirInstagram' => 'instagram.com/lm']))->status)->toBe(422);
});
