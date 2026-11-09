<?php

use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisPermintaanTenaga;
use App\Modules\Hris\Models\HrisWawancara;
use App\Modules\Hris\Services\HrisLamaranService;
use App\Modules\Hris\Services\HrisPerhatianService;
use App\Modules\Hris\Services\HrisSettingsService;
use App\Modules\Hris\Services\HrisWawancaraService;

require_once __DIR__.'/helpers.php';

function lowonganF3(array $over = []): HrisLowongan
{
    $p = HrisPermintaanTenaga::query()->create(['divisi' => 'bar', 'posisi' => $over['posisi'] ?? 'Barista', 'jumlah' => 2, 'status' => 'DISETUJUI', 'pemohon_id' => 'u-arif']);

    return HrisLowongan::query()->create($over + ['permintaan_id' => $p->id, 'divisi' => 'bar', 'posisi' => 'Barista', 'jenis_kerja' => 'KARYAWAN', 'jumlah' => 2, 'status' => 'BUKA']);
}
function lamarF3(HrisLowongan $low): HrisLamaran
{
    return app(HrisLamaranService::class)->buatLamaran(hrisMe('u-dwipa'), $low, ['nama' => 'Rina Pratiwi', 'hp' => '0812778810'.substr((string) random_int(100, 999), 0, 3), 'sumber' => 'WA']);
}
function jadwalInputF3(HrisLamaran $l, array $more = []): array
{
    return $more + ['jenis' => 'WAWANCARA', 'tanggal' => '2026-11-11', 'jam' => '10:30', 'lokasi' => 'Kantor Laksamana', 'berubah' => (int) $l->version];
}

beforeEach(function () {
    hrisMakeHr('u-dwipa');
});

it('schedules, previews, edits, cancels and records interview results', function () {
    $low = lowonganF3();
    $l = lamarF3($low);
    $svc = app(HrisWawancaraService::class);
    $preview = $svc->pratinjau($l, jadwalInputF3($l));
    expect(HrisWawancara::query()->count())->toBe(0)->and($preview['pesan'])->toContain('Rina Pratiwi', 'Barista', '11 November 2026')->and($preview['wa_url'])->toStartWith('https://wa.me/62');
    $out = $svc->jadwalkan(hrisMe('u-dwipa'), $l, jadwalInputF3($l, ['buka_wa' => true]));
    $w = HrisWawancara::query()->findOrFail($out['wawancara']['id']);
    expect($w->wa_dibuka_at)->not->toBeNull()->and(HrisLamaran::query()->findOrFail($l->id)->tahap)->toBe('INTERVIEW');
    expect(hrisError(fn () => $svc->jadwalkan(hrisMe('u-dwipa'), $l->fresh(), jadwalInputF3($l->fresh())))->errorCode)->toBe('jadwal_sudah_ada');
    $l2 = lamarF3(lowonganF3(['posisi' => 'Kasir']));
    $custom = $svc->jadwalkan(hrisMe('u-dwipa'), $l2, jadwalInputF3($l2, ['pesan' => 'Pesan dari HR']));
    expect($custom['pesan'])->toBe('Pesan dari HR');
    $w->refresh();
    $updated = $svc->ubah(hrisMe('u-dwipa'), $w, ['tanggal' => '2026-11-12', 'jam' => '12:00', 'lokasi' => 'Cabang', 'berubah' => (int) $w->version]);
    expect($updated['wawancara']['mulai_at'])->not->toBe($out['wawancara']['mulai_at'])->and($updated['pesan'])->toContain('ubah');
    $w->refresh();
    $svc->batal(hrisMe('u-dwipa'), $w, ['catatan' => 'Kandidat meminta batal', 'berubah' => (int) $w->version]);
    expect($w->fresh()->status)->toBe('DIBATALKAN');
    $w2 = HrisWawancara::query()->findOrFail($custom['wawancara']['id']);
    $svc->catatHasil(hrisMe('u-dwipa'), $w2, ['datang' => false, 'berubah' => (int) $w2->version]);
    expect($w2->fresh()->status)->toBe('TIDAK_DATANG');
    $w3 = $svc->jadwalkan(hrisMe('u-dwipa'), $l2->fresh(), jadwalInputF3($l2->fresh(), ['tanggal' => '2026-11-13']))['wawancara'];
    $row = HrisWawancara::query()->findOrFail($w3['id']);
    // The web sends every criterion; unrated ones carry skor null (scoring is optional).
    $criteria = array_map(fn ($i) => ['label' => $i['label'], 'skor' => $i['label'] === 'Sikap' ? 4 : null], $row->kriteria);
    $result = $svc->catatHasil(hrisMe('u-dwipa'), $row, ['datang' => true, 'kriteria' => $criteria, 'kesimpulan' => 'LANJUT', 'berubah' => (int) $row->version]);
    expect($result['status'])->toBe('HADIR')->and(HrisLamaran::query()->findOrFail($l2->id)->tahap)->toBe('INTERVIEW');
    expect(collect($result['kriteria'])->pluck('skor', 'label')->all())->toMatchArray(['Sikap' => 4, 'Komunikasi' => null]);
    $row->refresh();
    expect(hrisError(fn () => $svc->catatHasil(hrisMe('u-dwipa'), $row, ['datang' => true, 'kriteria' => [['label' => 'Sikap', 'skor' => 6]], 'berubah' => (int) $row->version]))->status)->toBe(422);
    expect(hrisError(fn () => $svc->catatHasil(hrisMe('u-dwipa'), $row, ['datang' => true, 'kriteria' => [['label' => 'Asing', 'skor' => 4]], 'berubah' => (int) $row->version]))->status)->toBe(422);
});

it('limits the schedule endpoint to HR', function () {
    $token = hrisToken('u-arif');
    test()->getJson('/api/v1/hris/rekrutmen/jadwal', ['Authorization' => 'Bearer '.$token])->assertForbidden();
});

it('lets HR update interview settings and rejects unknown template placeholders', function () {
    $token = hrisToken('u-dwipa');
    $templates = app(HrisSettingsService::class)->get('rekrutmenTemplatePesan');
    test()->putJson('/api/v1/hris/settings', ['data' => ['rekrutmenTemplatePesan' => $templates]], ['Authorization' => 'Bearer '.$token])->assertOk();
    $bad = $templates;
    $bad['panggil_wawancara'] .= ' {asing}';
    test()->putJson('/api/v1/hris/settings', ['data' => ['rekrutmenTemplatePesan' => $bad]], ['Authorization' => 'Bearer '.$token])->assertUnprocessable();
});

it('lists only today schedules in WIB and omits candidate phone numbers', function () {
    $svc = app(HrisWawancaraService::class);
    $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
    $input = ['jenis' => 'WAWANCARA', 'tanggal' => $today->format('Y-m-d'), 'jam' => $today->modify('+1 hour')->format('H:i'), 'lokasi' => 'Kantor'];
    $todayLamaran = lamarF3(lowonganF3());
    $todayOut = $svc->jadwalkan(hrisMe('u-dwipa'), $todayLamaran, $input + ['berubah' => (int) $todayLamaran->version]);
    $tomorrow = $today->modify('+1 day');
    $otherLamaran = lamarF3(lowonganF3(['posisi' => 'Kasir']));
    $svc->jadwalkan(hrisMe('u-dwipa'), $otherLamaran, ['jenis' => 'WAWANCARA', 'tanggal' => $tomorrow->format('Y-m-d'),
        'jam' => '10:00', 'lokasi' => 'Kantor', 'berubah' => (int) $otherLamaran->version]);
    $rows = $svc->jadwal('hari_ini');
    expect(array_column($rows, 'id'))->toContain($todayOut['wawancara']['id'])
        ->and(array_column($rows, 'lamaran_id'))->not->toContain($otherLamaran->id)
        ->and($rows[0])->not->toHaveKey('hp');
});

it('returns the next action for each recruitment state and includes interview details', function () {
    $service = app(HrisLamaranService::class);
    $future = (int) (new DateTimeImmutable('+2 days', new DateTimeZone('Asia/Jakarta')))->getTimestamp() * 1000;
    $past = (int) (new DateTimeImmutable('-2 days', new DateTimeZone('Asia/Jakarta')))->getTimestamp() * 1000;
    $cases = [
        ['BARU', 'KARYAWAN', null, 'SARING'],
        ['DISARING', 'KARYAWAN', null, 'PANGGIL'],
        ['INTERVIEW', 'KARYAWAN', $future, 'LIHAT_JADWAL'],
        ['INTERVIEW', 'KARYAWAN', $past, 'CATAT_HASIL'],
        ['INTERVIEW', 'KARYAWAN', null, 'TAWARKAN'],
        ['DITAWARI', 'KARYAWAN', null, 'CATAT_JAWABAN'],
        ['DITERIMA', 'KARYAWAN', null, 'JADIKAN_KARYAWAN'],
        ['DITERIMA', 'PEKERJA_HARIAN', null, 'MASUKKAN_POOL'],
    ];
    $ids = [];
    $pastWawancara = null;
    foreach ($cases as [$tahap, $jenisKerja, $jadwalMs, $expected]) {
        $low = lowonganF3(['jenis_kerja' => $jenisKerja]);
        $lamaran = lamarF3($low);
        $lamaran->tahap = $tahap;
        $lamaran->save();
        $ids[] = $lamaran->id;
        if ($jadwalMs !== null) {
            $w = HrisWawancara::query()->create(['lamaran_id' => $lamaran->id, 'jenis' => 'WAWANCARA',
                'mulai_at' => $jadwalMs, 'lokasi' => 'Kantor', 'yang_dibawa' => '', 'status' => 'TERJADWAL',
                'kriteria' => [], 'catatan' => '', 'batal_catatan' => '']);
            if ($tahap === 'INTERVIEW' && $jadwalMs === $past) {
                $pastWawancara = $w;
            }
        }
    }
    [$rows] = $service->daftarLamaran('', '', 1);
    $byId = collect($rows)->keyBy('id');
    foreach ($cases as $index => [, , $jadwalMs, $expected]) {
        expect($byId[$ids[$index]]['aksi'])->toBe($expected);
        if ($jadwalMs !== null) {
            expect($byId[$ids[$index]]['jadwal_berikut'])->toHaveKeys(['id', 'mulai_at', 'jenis', 'status']);
        }
    }
    $detail = $service->detailLamaran(HrisLamaran::query()->findOrFail($pastWawancara->lamaran_id));
    expect($detail['wawancara'])->toHaveCount(1)
        ->and($detail['wawancara'][0]['id'])->toBe($pastWawancara->id)
        ->and($detail['konversi'])->toHaveKeys(['status', 'user_id', 'onboarding_id', 'dw_pekerja_id'])
        ->and($detail['aksi'])->toBe('CATAT_HASIL');
});

it('adds a today interview reminder for HR', function () {
    $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
    $lamaran = lamarF3(lowonganF3());
    HrisWawancara::query()->create(['lamaran_id' => $lamaran->id, 'jenis' => 'COBA_KERJA',
        'mulai_at' => (int) $today->getTimestamp() * 1000, 'lokasi' => 'Kantor', 'yang_dibawa' => '',
        'status' => 'TERJADWAL', 'kriteria' => [], 'catatan' => '', 'batal_catatan' => '']);

    $item = collect(app(HrisPerhatianService::class)->untuk(hrisMe('u-dwipa')))->firstWhere('kode', 'wawancara_hari_ini');
    expect($item)->toBe(['kode' => 'wawancara_hari_ini', 'judul' => 'Wawancara hari ini',
        'pesan' => '1 wawancara atau coba kerja hari ini.', 'layar' => '/kelola/rekrutmen/lamaran', 'tingkat' => 'info']);
});
