<?php

use App\Modules\Hris\Models\HrisKandidat;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisWawancara;
use App\Modules\Hris\Services\HrisKarirService;
use App\Modules\Hris\Services\NomorHp;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/karir_helpers.php';

/*
 * Quick screening on the applicant list: score, order, filter, flags and
 * filing several at once. Every applicant here is made up.
 */

function calonPalsu(?HrisLowongan $low, string $nama, string $hp, array $l = [], array $k = []): HrisLamaran
{
    $orang = HrisKandidat::query()->create($k + ['nama' => $nama, 'hp' => NomorHp::normal($hp), 'hp_hash' => NomorHp::hash($hp),
        'domisili' => 'Pekanbaru', 'sumber_awal' => 'WEBSITE', 'terakhir_aktif_at' => 1]);

    return HrisLamaran::query()->create($l + ['kandidat_id' => $orang->id, 'lowongan_id' => $low?->id, 'tahap' => 'PRASELEKSI', 'sumber' => 'WEBSITE',
        'formulir' => ['pengalaman_lama' => 'SATU_TIGA', 'pengalaman' => 'Barista di kafe', 'domisili' => 'Pekanbaru']]);
}

beforeEach(function () {
    hrisMakeHr('u-dwipa');
    $this->h = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];
    $this->barista = karirLowongan();
    $this->kasir = karirLowongan(['posisi' => 'Kasir']);
});

it('orders applicants by score and filters by vacancy, keeping those without one', function () {
    $sopir = calonPalsu($this->barista, 'Sopir Contoh', '081300000001', ['formulir' => ['pengalaman_lama' => 'LEBIH_3', 'pengalaman' => 'Sopir truk', 'domisili' => 'Pekanbaru']]);
    $bagus = calonPalsu($this->barista, 'Barista Contoh', '081300000002');
    $kosong = calonPalsu($this->barista, 'Kosong Contoh', '081300000003', ['formulir' => ['pengalaman_lama' => 'LEBIH_3']]);
    $bebas = calonPalsu(null, 'Bebas Contoh', '081300000004', ['formulir' => null, 'sumber' => 'LAINNYA', 'teks_cv' => "Pengalaman Kerja\nKasir Toko 2020 - 2022"]);
    $kasir = calonPalsu($this->kasir, 'Kasir Contoh', '081300000005');

    $url = '/api/v1/hris/rekrutmen/analisa-cv?sumber=CALON&urut=NILAI';
    $r = test()->getJson("{$url}&lowongan={$this->barista->id}", $this->h)->assertOk();
    expect($r->json('data.*.lamaran_id'))->toBe([$bagus->id, $sopir->id, $bebas->id, $kosong->id])
        ->and($r->json('data.0.saring'))->toMatchArray(['posisi' => 'Barista', 'skor' => 21, 'maks' => 23, 'cukup' => true])
        ->and($r->json('data.0.saring.rincian.0.alasan'))->toBe('"barista" ada di jawaban formulir.')
        ->and($r->json('data.3.saring.cukup'))->toBeFalse()->and($r->json('data.0.analisa'))->toBeNull();

    $semua = collect(test()->getJson($url, $this->h)->assertOk()->json('data'))->keyBy('lamaran_id');
    expect($semua)->toHaveCount(5)->and($semua[$bebas->id]['saring']['posisi'])->toBe('Kasir')->and($semua[$kasir->id]['saring']['posisi'])->toBe('Kasir');
    test()->getJson('/api/v1/hris/rekrutmen/analisa-cv?sumber=CALON&urut=SKOR_BOT', $this->h)->assertOk()->assertJsonCount(5, 'data');
    test()->getJson('/api/v1/hris/rekrutmen/analisa-cv?urut=ACAK', $this->h)->assertStatus(422);
});

it('keeps HR settings per vacancy, copies them, and never shows them in public', function () {
    $ubah = fn (array $saring) => test()->patchJson("/api/v1/hris/lowongan/{$this->barista->id}",
        ['saring' => $saring, 'berubah' => (int) $this->barista->fresh()->version], $this->h);
    $ubah(['kata_cocok' => ['Peracik kopi'], 'pendidikan_min' => 'SMA/SMK', 'wajib_domisili' => true])->assertOk()
        ->assertJsonPath('data.saring.kata_cocok', ['Peracik kopi'])->assertJsonPath('data.saring.bawaan', false);
    $ubah(['kata_cocok' => ['Wanita']])->assertStatus(422);
    $ubah(['pendidikan_min' => 'TK'])->assertStatus(422);
    test()->postJson("/api/v1/hris/lowongan/{$this->barista->id}/duplikat", [], $this->h)->assertCreated()->assertJsonPath('data.saring.wajib_domisili', true);

    $l = calonPalsu($this->barista, 'Medan Contoh', '081300000006', ['formulir' => ['pengalaman_lama' => 'BELUM', 'domisili' => 'Medan'], 'teks_cv' => 'Pendidikan SMP Contoh']);
    $s = test()->getJson("/api/v1/hris/lamaran/{$l->id}", $this->h)->assertOk()->json('data.saring.syarat');
    expect(array_column($s, 'status'))->toBe(['TIDAK', 'TIDAK'])->and($l->fresh()->tahap)->toBe('PRASELEKSI');
    expect(json_encode(app(HrisKarirService::class)->bentukLowonganPublik($this->barista->fresh())))->not->toContain('Peracik kopi');
});

it('flags what HR should look at, each with its reason', function () {
    $lama = calonPalsu($this->kasir, 'Kembar Satu', '081300000007', ['tahap' => 'DITOLAK']);
    HrisWawancara::query()->create(['lamaran_id' => $lama->id, 'jenis' => 'WAWANCARA', 'mulai_at' => 1_790_000_000_000, 'lokasi' => 'Kantor', 'status' => 'TIDAK_DATANG']);
    $l = calonPalsu($this->barista, 'Kembar Dua', '081300000007', ['formulir' => ['pengalaman_lama' => 'BELUM', 'domisili' => 'Jl. Melati']]);
    DB::connection('core')->table('hris_lamaran')->where('id', $l->id)->update(['created_at' => now()->subDays(200)]);
    DB::connection('core')->table('user')->where('legacy_id', 'u-arif')->update(['no_hp' => '0813-0000-0007', 'aktif' => 1]);
    $bersih = calonPalsu($this->barista, 'Bersih Contoh', '081300000008');

    $tanda = collect(test()->getJson('/api/v1/hris/rekrutmen/analisa-cv?sumber=CALON', $this->h)->assertOk()->json('data'))->pluck('tanda', 'lamaran_id');
    expect(array_column($tanda[$l->id], 'kode'))->toBe(['DOMISILI', 'LAMARAN_LAMA', 'TIDAK_HADIR', 'HP_DOBEL', 'KARYAWAN'])
        ->and($tanda[$l->id][3]['alasan'])->toBe('Nomor HP juga dipakai: Kembar Satu.')
        ->and($tanda[$bersih->id])->toBe([]);
});

it('files the ticked applicants together and tells which ones could not go', function () {
    $a = calonPalsu($this->barista, 'Satu Contoh', '081300000009');
    $b = calonPalsu(null, 'Dua Contoh', '081300000010');
    $basi = calonPalsu($this->barista, 'Tiga Contoh', '081300000011');
    $kirim = fn (array $calon, ?string $low = null) => test()->postJson('/api/v1/hris/rekrutmen/calon/pipeline',
        ['calon' => array_map(fn ($l) => ['lamaran_id' => $l->id, 'berubah' => (int) $l->version + ($l->id === $basi->id ? 5 : 0)], $calon), 'lowongan_id' => $low], $this->h);

    $kirim([$a, $b, $basi])->assertOk()->assertJsonPath('data.dipindah', [$a->id])->assertJsonCount(2, 'data.gagal')
        ->assertJsonPath('data.gagal.0.nama', 'Dua Contoh')->assertJsonPath('data.gagal.0.alasan', 'Belum punya lowongan. Pilih lowongan tujuannya.');
    $kirim([$a, $b], $this->kasir->id)->assertOk()->assertJsonPath('data.dipindah', [$b->id]);
    expect($a->fresh()->tahap)->toBe('BARU')->and($a->fresh()->lowongan_id)->toBe($this->barista->id)
        ->and($b->fresh()->lowongan_id)->toBe($this->kasir->id)->and($basi->fresh()->tahap)->toBe('PRASELEKSI');
    $kirim([])->assertStatus(422);
});

it('sorts applicants into tabs, counts them, and archives on request only', function () {
    $cocok = calonPalsu($this->barista, 'Cocok Contoh', '081300000021');
    $belum = calonPalsu($this->barista, 'Sopir Contoh', '081300000022', ['formulir' => ['pengalaman_lama' => 'BELUM', 'pengalaman' => 'Sopir truk', 'domisili' => 'Pekanbaru']]);
    $bebas = calonPalsu(null, 'Koki Contoh', '081300000023', ['formulir' => ['pengalaman_lama' => 'SATU_TIGA', 'pengalaman' => 'Koki di hotel', 'domisili' => 'Pekanbaru']]);
    $kosong = calonPalsu($this->barista, 'Kosong Contoh', '081300000024', ['formulir' => ['pengalaman_lama' => 'LEBIH_3']]);
    $ambil = fn (string $q = '') => test()->getJson('/api/v1/hris/rekrutmen/analisa-cv?sumber=CALON'.$q, $this->h)->assertOk();

    $r = $ambil('&urut=NILAI');
    expect($r->json('meta.kelompok'))->toBe(['COCOK' => 1, 'POTENSIAL' => 1, 'BELUM_PASTI' => 1, 'BELUM_COCOK' => 1])->and($r->json('meta.total'))->toBe(4);
    foreach (['COCOK' => $cocok, 'POTENSIAL' => $bebas, 'BELUM_PASTI' => $kosong, 'BELUM_COCOK' => $belum] as $k => $l) {
        foreach (['NILAI', 'TERBARU', 'SKOR_BOT'] as $urut) {
            $r = $ambil("&urut={$urut}&kelompok={$k}");
            expect($r->json('data.*.lamaran_id'))->toBe([$l->id])->and($r->json('data.0.kelompok'))->toBe($k)
                ->and($r->json('data.0.alasan_kelompok'))->not->toBe('')->and($r->json('meta.total'))->toBe(1)
                ->and(array_sum($r->json('meta.kelompok')))->toBe(4);
        }
    }
    test()->getJson('/api/v1/hris/rekrutmen/analisa-cv?sumber=CALON&kelompok=ACAK', $this->h)->assertStatus(422);
    // Reading the list moves nobody.
    expect($belum->fresh()->tahap)->toBe('PRASELEKSI');

    test()->postJson('/api/v1/hris/rekrutmen/calon/arsip', ['calon' => [['lamaran_id' => $belum->id, 'berubah' => (int) $belum->version],
        ['lamaran_id' => $kosong->id, 'berubah' => 99]]], $this->h)->assertOk()->assertJsonPath('data.dipindah', [$belum->id])->assertJsonPath('data.gagal.0.nama', 'Kosong Contoh');
    expect($belum->fresh()->only(['tahap', 'alasan_tolak']))->toBe(['tahap' => 'ARSIP', 'alasan_tolak' => 'Belum cocok'])
        ->and($ambil()->json('meta.kelompok.BELUM_COCOK'))->toBe(0);
    test()->postJson("/api/v1/hris/lamaran/{$belum->id}/batalkan", ['alasan' => 'Salah pilih', 'berubah' => (int) $belum->fresh()->version], $this->h)->assertOk();
    expect($belum->fresh()->tahap)->toBe('PRASELEKSI');
});

it('counts per vacancy who still waits on the applicant list', function () {
    $a = calonPalsu($this->barista, 'Satu Contoh', '081300000031');
    calonPalsu($this->barista, 'Dua Contoh', '081300000032');
    calonPalsu(null, 'Bebas Contoh', '081300000033');
    $baca = fn () => collect(test()->getJson('/api/v1/hris/lowongan', $this->h)->assertOk()->json('data'))->keyBy('id');
    expect($baca()[$this->barista->id]['menunggu'])->toBe(2)->and($baca()[$this->kasir->id]['menunggu'])->toBe(0);
    $a->update(['tahap' => 'BARU']);
    expect($baca()[$this->barista->id])->toMatchArray(['menunggu' => 1])->and($baca()[$this->barista->id]['hitung']['BARU'])->toBe(1);
});

it('judges the people in a CV folder for the real vacancies', function () {
    $wadah = karirLowongan(['posisi' => 'El Oasis - Kumpulan CV', 'kriteria' => '', 'kualifikasi_publik' => null]);
    $waiters = karirLowongan(['posisi' => 'Waiters']);
    $cv = fn (string $teks) => ['formulir' => null, 'sumber' => 'LAINNYA', 'teks_cv' => "Pengalaman Kerja\n{$teks}"];
    $pramusaji = calonPalsu($wadah, 'Pramusaji Contoh', '081300000041', $cv('Pramusaji Restoran Contoh 2020 - 2024'));
    $hotel = calonPalsu($wadah, 'Hotel Contoh', '081300000042', $cv('Bellboy Hotel Contoh 2020 - 2024'));
    $ambil = fn (string $q = '') => test()->getJson('/api/v1/hris/rekrutmen/analisa-cv?sumber=CALON&urut=NILAI'.$q, $this->h)->assertOk();

    $r = $ambil();
    $baris = collect($r->json('data'))->keyBy('lamaran_id');
    expect($baris[$pramusaji->id])->toMatchArray(['kelompok' => 'COCOK', 'kumpulan' => true])
        ->and($baris[$pramusaji->id]['saring'])->toMatchArray(['posisi' => 'Waiters', 'kena_posisi' => true])
        ->and($baris[$hotel->id]['kelompok'])->toBe('POTENSIAL')->and($baris[$hotel->id]['saring']['kena_posisi'])->toBeFalse()
        ->and(collect($r->json('meta.lowongan'))->pluck('kumpulan', 'id')->all())->toBe(collect($r->json('meta.lowongan'))->mapWithKeys(fn ($l) => [$l['id'] => $l['id'] === $wadah->id])->all());
    // Under a real vacancy they are judged for it; the folder itself only shows its own people.
    expect($ambil("&lowongan={$waiters->id}")->json('data.*.lamaran_id'))->toBe([$pramusaji->id, $hotel->id])
        ->and($ambil("&lowongan={$this->kasir->id}&kelompok=COCOK")->json('data'))->toBe([]);
    calonPalsu($this->barista, 'Barista Contoh', '081300000043');
    expect($ambil("&lowongan={$wadah->id}")->json('data.*.lamaran_id'))->toBe([$pramusaji->id, $hotel->id])
        ->and($ambil("&lowongan={$wadah->id}")->json('data.0.saring.posisi'))->toBe('Waiters');
    test()->getJson("/api/v1/hris/lamaran/{$pramusaji->id}", $this->h)->assertOk()->assertJsonPath('data.saring.posisi', 'Waiters')->assertJsonPath('data.kumpulan', true);

    $kirim = fn (?string $low) => test()->postJson('/api/v1/hris/rekrutmen/calon/pipeline',
        ['calon' => [['lamaran_id' => $pramusaji->id, 'berubah' => (int) $pramusaji->version]], 'lowongan_id' => $low], $this->h)->assertOk();
    $kirim(null)->assertJsonPath('data.gagal.0.alasan', 'Masih di Kumpulan CV. Pilih lowongan tujuannya.');
    $kirim($waiters->id)->assertJsonPath('data.dipindah', [$pramusaji->id]);
});

it('lets HR fill the criteria of a vacancy already open', function () {
    $ubah = fn (array $isi) => test()->patchJson("/api/v1/hris/lowongan/{$this->barista->id}", $isi + ['berubah' => (int) $this->barista->fresh()->version], $this->h);
    $ubah(['kriteria' => 'Latte art'])->assertOk()->assertJsonPath('data.kriteria', 'Latte art')->assertJsonPath('data.kumpulan', false);
    $ubah(['jumlah' => 9])->assertStatus(422);
});

it('is for HR only', function () {
    $h = ['Authorization' => 'Bearer '.hrisToken('u-arif')];
    test()->getJson('/api/v1/hris/rekrutmen/analisa-cv?sumber=CALON&urut=NILAI', $h)->assertForbidden();
    test()->postJson('/api/v1/hris/rekrutmen/calon/pipeline', ['calon' => []], $h)->assertForbidden();
    test()->postJson('/api/v1/hris/rekrutmen/calon/arsip', ['calon' => []], $h)->assertForbidden();
});
