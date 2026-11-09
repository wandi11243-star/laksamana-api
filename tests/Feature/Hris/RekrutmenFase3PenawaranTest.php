<?php

use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisPenawaran;
use App\Modules\Hris\Models\HrisPermintaanTenaga;
use App\Modules\Hris\Services\HrisLamaranService;
use App\Modules\Hris\Services\HrisPenawaranService;
use App\Modules\Hris\Services\HrisSettingsService;
use App\Modules\Hris\Services\SuratPenawaran;
use Carbon\Carbon;

require_once __DIR__.'/helpers.php';

function penawaranLowonganF3(array $over = []): HrisLowongan
{
    $request = HrisPermintaanTenaga::query()->create(['divisi' => 'bar', 'posisi' => $over['posisi'] ?? 'Barista', 'jumlah' => 2,
        'status' => 'DISETUJUI', 'pemohon_id' => 'u-arif']);

    return HrisLowongan::query()->create($over + ['permintaan_id' => $request->id, 'divisi' => 'bar', 'posisi' => 'Barista',
        'jenis_kerja' => 'KARYAWAN', 'jumlah' => 2, 'status' => 'BUKA']);
}

function penawaranLamaranF3(HrisLowongan $low): HrisLamaran
{
    return app(HrisLamaranService::class)->buatLamaran(hrisMe('u-dwipa'), $low, ['nama' => 'Rina Pratiwi',
        'hp' => '081277881'.substr((string) random_int(1000, 9999), 0, 3), 'sumber' => 'WA']);
}

function penawaranInputF3(HrisLamaran $l, array $more = []): array
{
    return $more + ['nominal' => 3500000, 'satuan' => 'BULAN', 'tanggal_mulai' => '2026-11-17', 'berubah' => (int) $l->version];
}

beforeEach(function () {
    hrisMakeHr('u-dwipa');
});

it('creates offers with Indonesian messages and versions waiting offers', function () {
    Carbon::setTestNow('2026-11-10 12:00:00');
    $low = penawaranLowonganF3();
    $l = penawaranLamaranF3($low);
    $service = app(HrisPenawaranService::class);
    $one = $service->buat(hrisMe('u-dwipa'), $l, penawaranInputF3($l));
    expect($one['pesan'])->toContain('Rp 3.500.000 per bulan', 'Selasa, 17 November 2026')
        ->and(HrisLamaran::query()->findOrFail($l->id)->tahap)->toBe('DITAWARI')
        ->and($one['penawaran']['nomor_surat'])->toBe('001/OL/HRD/LMB/XI/2026')
        ->and($one['penawaran']['rincian'])->toBeArray()
        ->and($one['penawaran']['rincian']['komponen_training'])->not->toBeEmpty();
    $l->refresh();
    $two = $service->buat(hrisMe('u-dwipa'), $l, penawaranInputF3($l, ['nominal' => 120000, 'satuan' => 'HARI']));
    expect($two['pesan'])->toContain('upah Rp 120.000 per hari')
        ->and(HrisPenawaran::query()->findOrFail($one['penawaran']['id'])->jawaban)->toBe('DIUBAH')
        ->and($two['penawaran']['versi'])->toBe(2)
        ->and($two['penawaran']['nomor_surat'])->toBe('002/OL/HRD/LMB/XI/2026');

    Carbon::setTestNow();
});

it('uses the Gaji Pokok component and leaves daily-worker offer details empty', function () {
    Carbon::setTestNow('2026-11-10 12:00:00');
    $low = penawaranLowonganF3();
    $l = penawaranLamaranF3($low);
    $rincian = SuratPenawaran::rincianBawaan(app(HrisSettingsService::class)->get('rekrutmenSuratPenawaran'));
    $rincian['komponen_training'][0]['nominal'] = 4200000;
    $offer = app(HrisPenawaranService::class)->buat(hrisMe('u-dwipa'), $l, penawaranInputF3($l, ['nominal' => 3000000, 'rincian' => $rincian]))['penawaran'];
    expect($offer['nominal'])->toBe(4200000);

    $daily = penawaranLowonganF3(['jenis_kerja' => 'PEKERJA_HARIAN']);
    $dailyApplication = penawaranLamaranF3($daily);
    $dailyOffer = app(HrisPenawaranService::class)->buat(hrisMe('u-dwipa'), $dailyApplication,
        penawaranInputF3($dailyApplication, ['nominal' => 120000]))['penawaran'];
    expect($dailyOffer['nomor_surat'])->toBeNull()->and($dailyOffer['rincian'])->toBeNull();
    Carbon::setTestNow();
});

it('rejects incomplete offer-letter settings', function () {
    $token = hrisToken('u-dwipa');
    $settings = app(HrisSettingsService::class)->get('rekrutmenSuratPenawaran');
    $settings['alamat'] = 'Teks {placeholder_asing}';
    test()->putJson('/api/v1/hris/settings', ['data' => ['rekrutmenSuratPenawaran' => $settings]],
        ['Authorization' => 'Bearer '.$token])->assertUnprocessable();
    $settings = app(HrisSettingsService::class)->get('rekrutmenSuratPenawaran');
    $settings['training_bulan'] = 0;
    test()->putJson('/api/v1/hris/settings', ['data' => ['rekrutmenSuratPenawaran' => $settings]],
        ['Authorization' => 'Bearer '.$token])->assertUnprocessable();
});

it('records acceptance, quota override, rejection and single answers', function () {
    $service = app(HrisPenawaranService::class);
    $low = penawaranLowonganF3(['jumlah' => 1]);
    $l1 = penawaranLamaranF3($low);
    $offer1 = $service->buat(hrisMe('u-dwipa'), $l1, penawaranInputF3($l1))['penawaran'];
    $service->jawab(hrisMe('u-dwipa'), HrisPenawaran::query()->findOrFail($offer1['id']),
        ['jawaban' => 'TERIMA', 'berubah' => $offer1['berubah']]);
    expect(HrisLamaran::query()->findOrFail($l1->id)->tahap)->toBe('DITERIMA');

    $l2 = penawaranLamaranF3($low);
    $offer2 = $service->buat(hrisMe('u-dwipa'), $l2, penawaranInputF3($l2))['penawaran'];
    expect(hrisError(fn () => $service->jawab(hrisMe('u-dwipa'), HrisPenawaran::query()->findOrFail($offer2['id']),
        ['jawaban' => 'TERIMA', 'berubah' => $offer2['berubah']]))->errorCode)->toBe('kuota_penuh');
    expect(HrisPenawaran::query()->findOrFail($offer2['id'])->jawaban)->toBe('MENUNGGU');
    $service->jawab(hrisMe('u-dwipa'), HrisPenawaran::query()->findOrFail($offer2['id']),
        ['jawaban' => 'TERIMA', 'lewat_kuota' => true, 'berubah' => $offer2['berubah']]);

    $l3 = penawaranLamaranF3(penawaranLowonganF3());
    $offer3 = $service->buat(hrisMe('u-dwipa'), $l3, penawaranInputF3($l3))['penawaran'];
    $service->jawab(hrisMe('u-dwipa'), HrisPenawaran::query()->findOrFail($offer3['id']),
        ['jawaban' => 'TOLAK', 'catatan' => 'Jadwal tidak cocok', 'berubah' => $offer3['berubah']]);
    expect(HrisLamaran::query()->findOrFail($l3->id)->tahap)->toBe('MUNDUR');
    expect(hrisError(fn () => $service->jawab(hrisMe('u-dwipa'), HrisPenawaran::query()->findOrFail($offer3['id']),
        ['jawaban' => 'TOLAK', 'berubah' => $offer3['berubah']]))->status)->toBe(422);
});

it('rejects dates before today and serves a private PDF', function () {
    $l = penawaranLamaranF3(penawaranLowonganF3());
    $service = app(HrisPenawaranService::class);
    expect(hrisError(fn () => $service->buat(hrisMe('u-dwipa'), $l,
        penawaranInputF3($l, ['tanggal_mulai' => '2026-11-08'])))->status)->toBe(422);
    $offer = $service->buat(hrisMe('u-dwipa'), $l, penawaranInputF3($l))['penawaran'];
    $token = hrisToken('u-dwipa');
    $response = test()->get('/api/v1/hris/penawaran/'.$offer['id'].'/surat', ['Authorization' => 'Bearer '.$token]);
    $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
    expect($response->getContent())->toStartWith('%PDF')
        ->and(preg_match_all('#/Type\s*/Page[^s]#', $response->getContent()))->toBeGreaterThanOrEqual(2);
});

it('fills the letter with the texts from the offer-letter setting', function () {
    $l = penawaranLamaranF3(penawaranLowonganF3());
    $service = app(HrisPenawaranService::class);
    $offer = $service->buat(hrisMe('u-dwipa'), $l, penawaranInputF3($l))['penawaran'];
    $settings = app(HrisSettingsService::class)->get('rekrutmenSuratPenawaran');
    $html = $service->suratHtml(HrisPenawaran::query()->findOrFail($offer['id']))['html'];

    expect($html)->toContain(e($settings['lampiran']), e($settings['pembuka']), e($settings['judul_sop']))
        ->and(substr_count($html, '<li>'))->toBeGreaterThanOrEqual(count($settings['ketentuan']) + count($settings['sop']));
});

it('rejects a daily-worker offer letter', function () {
    Carbon::setTestNow('2026-11-10 12:00:00');
    $low = penawaranLowonganF3(['jenis_kerja' => 'PEKERJA_HARIAN']);
    $lamaran = penawaranLamaranF3($low);
    $offer = app(HrisPenawaranService::class)->buat(hrisMe('u-dwipa'), $lamaran,
        penawaranInputF3($lamaran, ['nominal' => 2000000]))['penawaran'];
    test()->getJson('/api/v1/hris/penawaran/'.$offer['id'].'/surat', ['Authorization' => 'Bearer '.hrisToken('u-dwipa')])
        ->assertUnprocessable()->assertJsonPath('error.message', 'Pekerja Harian tidak memakai surat penawaran.');
    Carbon::setTestNow();
});

it('escapes HR text while rendering bold and italic markers in the offer letter', function () {
    $settings = app(HrisSettingsService::class)->get('rekrutmenSuratPenawaran');
    $rincian = SuratPenawaran::rincianBawaan($settings, 2000000);
    $html = view('hris.surat-penawaran', ['settings' => $settings, 'nomor' => '001/OL/HRD/LMB/XI/2026',
        'nama' => 'Rina Pratiwi', 'posisi' => 'Barista', 'divisi' => 'Bar', 'rincian' => $rincian,
        'training' => SuratPenawaran::periodeTraining('2026-11-17', (int) $rincian['training_bulan']),
        'kontrak' => SuratPenawaran::periodeKontrak('2027-02-17', (int) $rincian['kontrak_bulan']),
        'tanggalSurat' => '10 November 2026', 'logo' => 'data:image/jpeg;base64,', 'ketentuan' => [
            ['teks' => '<script>x</script> **tebal** _miring_'],
        ]])->render();

    expect($html)->toContain('&lt;script&gt;', '<b>tebal</b>', '<i>miring</i>')
        ->and($html)->not->toContain('<script>');
});

it('gates offer operations from division heads before request validation', function () {
    $token = hrisToken('u-arif');
    test()->postJson('/api/v1/hris/lamaran/not-a-real-id/penawaran', [], ['Authorization' => 'Bearer '.$token])->assertForbidden();
});
