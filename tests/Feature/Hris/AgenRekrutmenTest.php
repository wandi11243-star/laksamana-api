<?php

use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Services\HrisLamaranService;
use App\Modules\Hris\Services\HrisSettingsService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/karir_helpers.php';

/*
 * The recruitment agent: a bot account that does everything in recruitment
 * and reaches nothing else.
 */

beforeEach(function () {
    Storage::fake('local');
    karirDivisi('bar');
});

function buatAgen(): array
{
    expect(Artisan::call('hris:akun-agen', ['nama' => 'Agent Uji', '--username' => 'agent.uji']))->toBe(0);
    preg_match('/PIN\s*: (\d{8})/', Artisan::output(), $m);

    return ['login' => 'agent.uji', 'pin' => $m[1]];
}

function masukAgen(array $akun): array
{
    $r = test()->postJson('/api/v1/auth/login', $akun)->assertOk();

    return ['Authorization' => 'Bearer '.$r->json('data.token')];
}

function calonAgen($low): HrisLamaran
{
    return app(HrisLamaranService::class)->buatLamaran(hrisMe('u-dwipa'), $low, ['nama' => 'Siti Aminah', 'hp' => '081311112222',
        'sumber' => 'WA', 'ke_daftar_calon' => true, 'cv' => base64_encode("Siti Aminah\nBarista"), 'cv_nama' => 'cv.txt']);
}

it('does recruitment end to end, from applicant to decision', function () {
    $low = karirLowongan();
    $l = calonAgen($low);
    $h = masukAgen(buatAgen());

    test()->getJson('/api/v1/hris/me/today', $h)->assertOk()->assertJsonPath('data.lingkup', 'semua')->assertJsonPath('data.bolehKelola', false);
    foreach (['permintaan', 'lowongan', 'rekrutmen/dasbor', 'rekrutmen/buffer', 'rekrutmen/jadwal?rentang=hari_ini', 'lamaran', 'kandidat', 'karir/ringkas', 'kelola/struktur'] as $jalur) {
        test()->getJson("/api/v1/hris/{$jalur}", $h)->assertOk();
    }
    test()->getJson('/api/v1/hris/rekrutmen/analisa-cv?sumber=CALON', $h)->assertOk()->assertJsonPath('data.0.lamaran_id', $l->id);
    test()->getJson("/api/v1/hris/lamaran/{$l->id}/cv", $h)->assertOk();
    test()->patchJson("/api/v1/hris/lowongan/{$low->id}", ['deskripsi' => 'Diubah agen', 'berubah' => (int) $low->fresh()->version], $h)->assertOk();

    $r = test()->postJson("/api/v1/hris/lamaran/{$l->id}/tahap", ['tahap' => 'BARU', 'berubah' => (int) $l->version], $h)
        ->assertOk()->assertJsonPath('data.riwayat.0.oleh', 'Agent Uji');
    test()->postJson("/api/v1/hris/lamaran/{$l->id}/tahap", ['tahap' => 'DITOLAK', 'alasan' => 'Tidak sesuai kebutuhan', 'berubah' => $r->json('data.berubah')], $h)
        ->assertOk()->assertJsonPath('data.tahap', 'DITOLAK');
});

it('does not turn an applicant into an employee', function () {
    $l = calonAgen(karirLowongan());
    $h = masukAgen(buatAgen());
    test()->getJson("/api/v1/hris/lamaran/{$l->id}/konversi", $h)->assertForbidden()->assertJsonPath('error.code', 'agen_tidak_berhak');
    test()->postJson("/api/v1/hris/lamaran/{$l->id}/konversi", [], $h)->assertForbidden()->assertJsonPath('error.code', 'agen_tidak_berhak');
});

it('stores the agent\'s own reading, with quotes checked and the score computed here', function () {
    $low = karirLowongan(['kriteria' => "Latte art\nPernah pegang kas", 'syarat_wajib' => 'Pengalaman barista']);
    $l = app(HrisLamaranService::class)->buatLamaran(hrisMe('u-dwipa'), $low, ['nama' => 'Siti Aminah', 'hp' => '081311112222', 'sumber' => 'WA',
        'cv' => base64_encode("Siti Aminah\nHP: 0813-1111-2222\nBarista, Kedai Contoh 2021 - 2024\nMembuat latte art"), 'cv_nama' => 'cv.txt']);
    $h = masukAgen(buatAgen());
    $url = "/api/v1/hris/lamaran/{$l->id}/analisa";

    $bahan = test()->getJson("{$url}/bahan", $h)->assertOk()->json('data');
    expect($bahan['teks_cv'])->toContain('latte art')->not->toContain('Siti')->not->toContain('0813')
        ->and($bahan['lowongan'][0]['lowongan_id'])->toBe($low->id)
        ->and($bahan['lowongan'][0]['kriteria'])->toBe([['no' => 1, 'teks' => 'Pengalaman barista', 'wajib' => true],
            ['no' => 2, 'teks' => 'Latte art', 'wajib' => false], ['no' => 3, 'teks' => 'Pernah pegang kas', 'wajib' => false]]);

    $kirim = ['sidik' => $bahan['sidik'], 'model' => 'bot-uji', 'ringkasan' => 'Tiga tahun sebagai barista.', 'pertanyaan' => ['Jam tersibuk?'],
        'lowongan' => [['lowongan_id' => $low->id, 'sidik' => $bahan['lowongan'][0]['sidik'], 'kriteria' => [
            ['no' => 1, 'status' => 'TERPENUHI', 'kutipan' => 'Barista, Kedai Contoh'],
            ['no' => 2, 'status' => 'TERPENUHI', 'kutipan' => 'latte art', 'alasan' => 'Membuat latte art di Kedai Contoh.'],
            ['no' => 3, 'status' => 'TERPENUHI', 'kutipan' => 'kasir lima tahun', 'alasan' => 'Lama jadi kasir.']]]]];
    $r = test()->postJson("{$url}/hasil", $kirim, $h)->assertOk()->assertJsonPath('data.analisa.oleh', 'Agent Uji')
        ->assertJsonPath('data.analisa.model', 'bot-uji')->assertJsonPath('data.analisa.usang', false);
    // The invented quote does not count: 2 of 3.
    expect($r->json('data.analisa.cocok.0'))->toMatchArray(['skor' => 67, 'kelompok' => 'PERLU_DICEK', 'usang' => false])
        ->and($r->json('data.analisa.cocok.0.kriteria.2'))->toMatchArray(['status' => 'TIDAK_TERLIHAT', 'kutipan' => null])->not->toHaveKey('alasan')
        ->and($r->json('data.analisa.cocok.0.kriteria.1.alasan'))->toBe('Membuat latte art di Kedai Contoh.');
    test()->getJson("/api/v1/hris/lamaran/{$l->id}", $h)->assertOk()->assertJsonPath('data.analisa.ringkasan', 'Tiga tahun sebagai barista.');

    $kurang = $kirim;
    array_pop($kurang['lowongan'][0]['kriteria']);
    test()->postJson("{$url}/hasil", $kurang, $h)->assertStatus(422);
    $low->update(['kriteria' => 'Latte art']);
    test()->postJson("{$url}/hasil", $kirim, $h)->assertStatus(409)->assertJsonPath('error.code', 'bahan_berubah');
    test()->postJson($url, ['lowongan_ids' => [$low->id], 'kandidat_setuju' => true], $h)->assertForbidden()->assertJsonPath('error.code', 'agen_tidak_berhak');

    hrisMakeHr('u-dwipa');
    // Another login within one test: the guard keeps the first user otherwise.
    app('auth')->forgetGuards();
    $hr = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];
    test()->getJson("{$url}/bahan", $hr)->assertForbidden();
    test()->postJson("{$url}/hasil", $kirim, $hr)->assertForbidden();
});

it('reads the vacancy of an approved request before it is published, and files the applicant there', function () {
    $draf = karirLowongan(['status' => 'DRAF', 'terbit_at' => null, 'kriteria' => 'Latte art']);
    $salinan = karirLowongan(['posisi' => 'Kasir', 'status' => 'DRAF', 'terbit_at' => null, 'permintaan_id' => null, 'kriteria' => 'Pegang kas']);
    $tutup = karirLowongan(['posisi' => 'Cook', 'status' => 'TUTUP', 'kriteria' => 'Masak']);
    $l = calonAgen(null);
    $h = masukAgen(buatAgen());

    $id = array_column(test()->getJson("/api/v1/hris/lamaran/{$l->id}/analisa/bahan", $h)->assertOk()->json('data.lowongan'), 'lowongan_id');
    expect($id)->toContain($draf->id)->not->toContain($salinan->id)->not->toContain($tutup->id);
    $meta = array_column(test()->getJson('/api/v1/hris/rekrutmen/analisa-cv?sumber=CALON', $h)->assertOk()->json('meta.lowongan'), 'id');
    expect($meta)->toContain($draf->id)->not->toContain($salinan->id)->not->toContain($tutup->id);

    foreach ([$salinan, $tutup] as $low) {
        test()->postJson("/api/v1/hris/lamaran/{$l->id}/tahap", ['tahap' => 'BARU', 'lowongan_id' => $low->id, 'berubah' => (int) $l->version], $h)->assertStatus(409);
    }
    test()->postJson("/api/v1/hris/lamaran/{$l->id}/tahap", ['tahap' => 'BARU', 'lowongan_id' => $draf->id, 'berubah' => (int) $l->version], $h)
        ->assertOk()->assertJsonPath('data.tahap', 'BARU')->assertJsonPath('data.lowongan_id', $draf->id);
    // Still not on the career website.
    expect($draf->fresh()->status)->toBe('DRAF');
});

it('refuses every route outside recruitment', function () {
    $h = masukAgen(buatAgen());
    $boleh = ['GET api/v1/hris/me/today', 'GET api/v1/hris/settings', 'GET api/v1/hris/kelola/struktur'];
    $diuji = 0;
    foreach (Route::getRoutes() as $rute) {
        $cara = $rute->methods()[0];
        $uri = $rute->uri();
        if (! str_starts_with($uri, 'api/v1/hris/') || in_array("{$cara} {$uri}", $boleh, true)
            || preg_match('#^api/v1/hris/(permintaan|lowongan|rekrutmen|lamaran|wawancara|penawaran|kandidat|karir)(/|$)#', $uri)) {
            continue;
        }
        $url = '/'.preg_replace('/\{[^}]+\}/', '1', $uri);
        $status = test()->json($cara, $url, [], $h)->status();
        // 404/405: the placeholder does not fit the route's own pattern.
        expect($status)->toBeIn([403, 404, 405], "{$cara} {$url}");
        $diuji += $status === 403 ? 1 : 0;
    }
    expect($diuji)->toBeGreaterThan(120);
    foreach (['/api/v1/account/roster', '/api/v1/hris/payroll/struktur', '/api/v1/hris/kelola/karyawan', '/api/v1/hris/punches'] as $url) {
        test()->getJson($url, $h)->assertForbidden()->assertJsonPath('error.code', 'agen_tidak_berhak');
    }
    test()->putJson('/api/v1/hris/settings', ['data' => ['hr' => []]], $h)->assertForbidden();
});

it('loses its rights as soon as it leaves the list', function () {
    $h = masukAgen(buatAgen());
    app(HrisSettingsService::class)->save(['agenRekrutmen' => []]);
    app()->forgetInstance(HrisSettingsService::class);

    test()->getJson('/api/v1/hris/rekrutmen/analisa-cv', $h)->assertForbidden();
    test()->getJson('/api/v1/hris/payroll/struktur', $h)->assertForbidden()->assertJsonPath('error.code', 'agen_tidak_berhak');
});

it('keeps an ordinary login of HR unrestricted and lets only the module admin edit the list', function () {
    hrisSettings(['hr' => ['u-arif']]);
    $h = ['Authorization' => 'Bearer '.hrisToken('u-arif')];
    test()->getJson('/api/v1/hris/kandidat', $h)->assertOk();
    test()->putJson('/api/v1/hris/settings', ['data' => ['agenRekrutmen' => ['u-arif']]], $h)->assertForbidden();
});
