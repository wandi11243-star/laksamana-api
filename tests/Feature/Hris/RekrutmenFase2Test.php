<?php

use App\Modules\Hris\Models\HrisKandidat;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisPermintaanTenaga;
use App\Modules\Hris\Services\HrisLamaranService;
use App\Modules\Hris\Services\HrisRekrutmenService;
use App\Modules\Hris\Services\NomorHp;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';

/*
 * Recruitment phase 2 (plan 2026-11-09): Kandidat found by name, phone only
 * warns about duplicates, forward-only stages (except screened back to new), quota warning, retention.
 * One HTTP identity per test; other actors go through the service.
 */

function lamaranSvc(): HrisLamaranService
{
    return app(HrisLamaranService::class);
}

function lowonganUji(array $over = []): HrisLowongan
{
    $p = HrisPermintaanTenaga::query()->create(['divisi' => 'bar', 'posisi' => $over['posisi'] ?? 'Barista',
        'jumlah' => $over['jumlah'] ?? 2, 'status' => 'DISETUJUI', 'pemohon_id' => 'u-arif']);

    return HrisLowongan::query()->create($over + ['permintaan_id' => $p->id, 'divisi' => 'bar', 'posisi' => 'Barista',
        'jenis_kerja' => 'KARYAWAN', 'jumlah' => 2, 'status' => 'BUKA']);
}

function lamarBaru(HrisLowongan $low, array $in = []): HrisLamaran
{
    return lamaranSvc()->buatLamaran(hrisMe('u-dwipa'), $low, $in + [
        'nama' => 'Rina Pratiwi', 'hp' => '0812 7788 1020', 'sumber' => 'WA',
    ]);
}

function pindah(HrisLamaran $l, array $in): HrisLamaran
{
    $l = $l->fresh();

    return lamaranSvc()->pindahTahap(hrisMe('u-dwipa'), $l, $in + ['berubah' => (int) $l->version]);
}

beforeEach(function () {
    Storage::fake('local');
    hrisMakeHr('u-dwipa');
});

it('normalises Indonesian phone numbers and masks them', function () {
    expect(NomorHp::normal('0812 7788 1020'))->toBe('+6281277881020')
        ->and(NomorHp::normal('62812-7788-1020'))->toBe('+6281277881020')
        ->and(NomorHp::normal('+62 812 7788 1020'))->toBe('+6281277881020')
        ->and(NomorHp::hash('081277881020'))->toBe(NomorHp::hash('+6281277881020'))
        ->and(NomorHp::samar('081277881020'))->toBe('0812 •••• 1020');
    expect(hrisError(fn () => NomorHp::normal('12ab'))->status)->toBe(422);
});

it('records a new person and finds them again by name', function () {
    $low = lowonganUji();
    $l = lamarBaru($low);
    expect($l->tahap)->toBe('BARU');
    $k = HrisKandidat::query()->findOrFail($l->kandidat_id);
    expect($k->getRawOriginal('hp'))->not->toContain('7788');

    $hasil = lamaranSvc()->cariKandidat('rin');
    expect($hasil)->toHaveCount(1)
        ->and($hasil[0]['hp_samar'])->toBe('0812 •••• 1020')
        ->and($hasil[0]['lamaran_terakhir']['posisi'])->toBe('Barista');
    expect(lamaranSvc()->cariKandidat('pratiwi'))->toHaveCount(1);
});

it('warns on a shared phone number and still allows a second person', function () {
    $low = lowonganUji();
    lamarBaru($low);
    $low2 = lowonganUji(['posisi' => 'Waiter']);

    $e = hrisError(fn () => lamarBaru($low2, ['nama' => 'Rina P.']));
    expect($e->status)->toBe(409)->and($e->errorCode)->toBe('hp_sudah_ada')
        ->and($e->details['kandidat']['nama'])->toBe('Rina Pratiwi');

    $l = lamarBaru($low2, ['nama' => 'Adik Rina', 'tetap_baru' => true]);
    expect(HrisKandidat::query()->count())->toBe(2)->and($l->tahap)->toBe('BARU');
});

it('copies the last CV when an existing person applies again', function () {
    $low = lowonganUji();
    $l = lamarBaru($low, ['cv' => base64_encode('Pengalaman barista 2 tahun'), 'cv_nama' => 'rina.txt']);
    expect($l->cv_path)->not->toBeNull()->and($l->teks_cv)->toContain('barista');

    $l2 = lamaranSvc()->buatLamaran(hrisMe('u-dwipa'), lowonganUji(['posisi' => 'Waiter']),
        ['kandidat_id' => $l->kandidat_id, 'sumber' => 'ARSIP']);
    expect($l2->cv_path)->not->toBeNull()->not->toBe($l->cv_path)->and($l2->cv_nama)->toBe('rina.txt');
    Storage::disk('local')->assertExists($l2->cv_path);

    $e = hrisError(fn () => lamaranSvc()->buatLamaran(hrisMe('u-dwipa'), $low,
        ['kandidat_id' => $l->kandidat_id, 'sumber' => 'ARSIP']));
    expect($e->errorCode)->toBe('lamaran_sudah_ada')->and($e->details['lamaran_id'])->toBe($l->id);
});

it('accepts a draft vacancy and refuses a closed one', function () {
    expect(lamarBaru(lowonganUji(['status' => 'DRAF']))->tahap)->toBe('BARU');
    $e = hrisError(fn () => lamarBaru(lowonganUji(['status' => 'TUTUP']), ['hp' => '0813 0000 1111']));
    expect($e->errorCode)->toBe('lowongan_tutup');
});

it('moves forward, may skip, never goes back', function () {
    $l = lamarBaru(lowonganUji());
    $l = pindah($l, ['tahap' => 'INTERVIEW']);
    expect($l->tahap)->toBe('INTERVIEW');
    expect(hrisError(fn () => pindah($l, ['tahap' => 'DISARING']))->status)->toBe(422);

    $l = pindah($l, ['tahap' => 'DITERIMA']);
    expect($l->tahap)->toBe('DITERIMA')->and($l->diputus_at)->not->toBeNull();
    expect(hrisError(fn () => pindah($l, ['tahap' => 'DITOLAK', 'alasan' => 'Tidak sesuai kebutuhan']))->status)->toBe(422);
});

it('needs a known reason to reject and a note for Lainnya', function () {
    $l = lamarBaru(lowonganUji());
    expect(hrisError(fn () => pindah($l, ['tahap' => 'DITOLAK']))->status)->toBe(422);
    expect(hrisError(fn () => pindah($l, ['tahap' => 'DITOLAK', 'alasan' => 'Lainnya']))->status)->toBe(422);

    $l = pindah($l, ['tahap' => 'DITOLAK', 'alasan' => 'Tidak datang wawancara']);
    expect($l->tahap)->toBe('DITOLAK')->and($l->alasan_tolak)->toBe('Tidak datang wawancara');
    expect(HrisKandidat::query()->find($l->kandidat_id)->hapus_setelah)->not->toBeNull();
});

it('records a withdrawal and undoes a decision with a reason', function () {
    $l = pindah(lamarBaru(lowonganUji()), ['tahap' => 'DISARING']);
    $l = pindah($l, ['tahap' => 'MUNDUR', 'catatan' => 'Sudah dapat kerja lain']);
    expect($l->tahap)->toBe('MUNDUR');

    $l = lamaranSvc()->batalkan(hrisMe('u-dwipa'), $l, ['alasan' => 'Salah klik', 'berubah' => (int) $l->version]);
    expect($l->tahap)->toBe('DISARING')->and($l->diputus_at)->toBeNull();
    expect(HrisKandidat::query()->find($l->kandidat_id)->hapus_setelah)->toBeNull();
});

it('warns when hiring past the quota and records the override', function () {
    $low = lowonganUji(['jumlah' => 1]);
    pindah(lamarBaru($low), ['tahap' => 'DITERIMA']);
    $l2 = lamarBaru($low, ['nama' => 'Dimas', 'hp' => '0813 1111 2222']);

    $e = hrisError(fn () => pindah($l2, ['tahap' => 'DITERIMA']));
    expect($e->errorCode)->toBe('kuota_penuh')->and($e->details)->toBe(['terisi' => 1, 'jumlah' => 1]);

    expect(pindah($l2, ['tahap' => 'DITERIMA', 'lewat_kuota' => true])->tahap)->toBe('DITERIMA');
    expect(lamaranSvc()->pemenuhan($low->fresh()))->toMatchArray(['label' => 'TERPENUHI', 'terisi' => 2]);
});

it('refuses a stale version', function () {
    $l = lamarBaru(lowonganUji());
    $e = hrisError(fn () => lamaranSvc()->pindahTahap(hrisMe('u-dwipa'), $l, ['tahap' => 'DISARING', 'berubah' => 99]));
    expect($e->status)->toBe(409);
});

it('rejects the rest when HR closes a vacancy with tolak_sisa', function () {
    $low = lowonganUji();
    $a = lamarBaru($low);
    $b = lamarBaru($low, ['nama' => 'Dimas', 'hp' => '0813 1111 2222']);
    pindah($a, ['tahap' => 'DITERIMA']);

    app(HrisRekrutmenService::class)->tutupLowongan(hrisMe('u-dwipa'), $low->fresh(),
        ['berubah' => (int) $low->fresh()->version, 'tolak_sisa' => true]);
    expect($b->fresh()->tahap)->toBe('DITOLAK')->and($b->fresh()->alasan_tolak)->toBe('Kuota sudah penuh')
        ->and($a->fresh()->tahap)->toBe('DITERIMA');
    expect(lamaranSvc()->pemenuhan($low->fresh())['label'])->toBe('DITUTUP');
});

it('shows a head fulfilment without names or cost', function () {
    $low = lowonganUji();
    pindah(lamarBaru($low), ['tahap' => 'DITERIMA']);

    $t = hrisToken('u-arif');
    $rows = test()->getJson('/api/v1/hris/permintaan', ['Authorization' => 'Bearer '.$t])->assertOk()->json('data');
    $row = collect($rows)->firstWhere('id', $low->permintaan_id);
    expect($row['pemenuhan'])->toBe(['label' => 'TERISI', 'terisi' => 1, 'jumlah' => 2, 'mulai_kerja' => null]);
    expect(json_encode($rows))->not->toContain('Rina')->not->toContain('biaya_per_orang');
});

it('keeps Kepala Divisi out of Lamaran and Kandidat', function () {
    $t = hrisToken('u-arif');
    $h = ['Authorization' => 'Bearer '.$t];
    test()->getJson('/api/v1/hris/lamaran', $h)->assertForbidden();
});

it('lists applications with stage counts over HTTP', function () {
    $low = lowonganUji();
    lamarBaru($low);
    pindah(lamarBaru($low, ['nama' => 'Dimas', 'hp' => '0813 1111 2222']), ['tahap' => 'DITOLAK', 'alasan' => 'Tidak sesuai kebutuhan']);

    $t = hrisToken('u-dwipa');
    $r = test()->getJson('/api/v1/hris/lamaran?lowongan='.$low->id, ['Authorization' => 'Bearer '.$t])->assertOk();
    expect($r->json('data'))->toHaveCount(2)
        ->and($r->json('meta.ringkasan.per_tahap.BARU'))->toBe(1)
        ->and($r->json('meta.ringkasan.selesai'))->toBe(1)
        ->and($r->json('meta.ringkasan.jumlah'))->toBe(2)
        ->and(json_encode($r->json('data')))->not->toContain('7788');
});

it('creates an application over HTTP and answers a shared number with 409', function () {
    $low = lowonganUji();
    lamarBaru($low);

    $t = hrisToken('u-dwipa');
    test()->postJson("/api/v1/hris/lowongan/{$low->id}/lamaran",
        ['nama' => 'Orang Lain', 'hp' => '081277881020', 'sumber' => 'DATANG'], ['Authorization' => 'Bearer '.$t])
        ->assertStatus(409)->assertJsonPath('error.code', 'hp_sudah_ada')
        ->assertJsonPath('error.details.kandidat.nama', 'Rina Pratiwi');
});

it('deletes past-due people and skips those still applying', function () {
    $lama = lamarBaru(lowonganUji());
    pindah($lama, ['tahap' => 'DITOLAK', 'alasan' => 'Tidak sesuai kebutuhan']);
    HrisKandidat::query()->whereKey($lama->kandidat_id)->update(['hapus_setelah' => '2020-01-01']);

    $jalan = lamarBaru(lowonganUji(['posisi' => 'Waiter']), ['nama' => 'Dimas', 'hp' => '0813 1111 2222']);
    HrisKandidat::query()->whereKey($jalan->kandidat_id)->update(['hapus_setelah' => '2020-01-01']);

    expect(lamaranSvc()->hapusKedaluwarsa('2026-11-09'))->toBe(1);
    expect(HrisKandidat::query()->find($lama->kandidat_id))->toBeNull()
        ->and(HrisLamaran::query()->find($lama->id))->toBeNull()
        ->and(HrisKandidat::query()->find($jalan->kandidat_id))->not->toBeNull();
});

it('deletes a person with files on request', function () {
    $l = lamarBaru(lowonganUji(), ['cv' => base64_encode('CV'), 'cv_nama' => 'cv.txt']);
    $k = HrisKandidat::query()->findOrFail($l->kandidat_id);
    expect(hrisError(fn () => lamaranSvc()->hapusKandidat(hrisMe('u-dwipa'), $k, ['berubah' => (int) $k->version]))->status)->toBe(422);

    lamaranSvc()->hapusKandidat(hrisMe('u-dwipa'), $k, ['alasan' => 'Diminta orangnya', 'berubah' => (int) $k->version]);
    expect(HrisKandidat::query()->find($k->id))->toBeNull();
    Storage::disk('local')->assertMissing($l->cv_path);
});

it('does not delete converted candidates manually or through retention', function () {
    $l = lamarBaru(lowonganUji());
    HrisLamaran::query()->whereKey($l->id)->update(['konversi' => 'SELESAI']);
    $k = HrisKandidat::query()->findOrFail($l->kandidat_id);
    expect(hrisError(fn () => lamaranSvc()->hapusKandidat(hrisMe('u-dwipa'), $k, [
        'alasan' => 'Permintaan', 'berubah' => (int) $k->version,
    ]))->status)->toBe(409);
    HrisKandidat::query()->whereKey($k->id)->update(['hapus_setelah' => '2020-01-01']);
    $k->refresh();
    lamaranSvc()->hitungRetensi($k);
    expect($k->fresh()->hapus_setelah)->toBeNull()
        ->and(lamaranSvc()->hapusKedaluwarsa('2026-11-09'))->toBe(0)
        ->and(HrisKandidat::query()->find($k->id))->not->toBeNull();
});

it('lets a screened candidate go back to new, and nothing further back', function () {
    $l = pindah(lamarBaru(lowonganUji()), ['tahap' => 'DISARING']);
    $l = pindah($l, ['tahap' => 'BARU']);
    expect($l->tahap)->toBe('BARU')->and($l->diputus_at)->toBeNull();
    expect(lamaranSvc()->detailLamaran($l)['riwayat'][0])->toMatchArray(['dari' => 'DISARING', 'ke' => 'BARU']);

    $l = pindah(pindah($l, ['tahap' => 'DISARING']), ['tahap' => 'INTERVIEW']);
    foreach (['BARU', 'DISARING'] as $ke) {
        expect(hrisError(fn () => pindah($l, ['tahap' => $ke]))->status)->toBe(422);
    }
});
