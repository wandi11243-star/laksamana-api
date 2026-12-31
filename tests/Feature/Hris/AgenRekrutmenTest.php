<?php

use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisPenawaran;
use App\Modules\Hris\Services\HrisLamaranService;
use App\Modules\Hris\Services\HrisSettingsService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/karir_helpers.php';

/*
 * The recruitment agent: a bot account that screens applicants and puts them
 * into the Pipeline, and reaches nothing else.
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

it('screens an applicant and moves them into the Pipeline, but decides no later stage', function () {
    $low = karirLowongan();
    $l = calonAgen($low);
    $h = masukAgen(buatAgen());

    test()->getJson('/api/v1/hris/me/today', $h)->assertOk()->assertJsonPath('data.lingkup', 'semua')->assertJsonPath('data.bolehKelola', false);
    test()->getJson('/api/v1/hris/rekrutmen/analisa-cv?sumber=CALON', $h)->assertOk()->assertJsonPath('data.0.lamaran_id', $l->id);
    test()->getJson("/api/v1/hris/lamaran/{$l->id}/cv", $h)->assertOk();
    // Reaches the analysis itself: consent is still asked for.
    test()->postJson("/api/v1/hris/lamaran/{$l->id}/analisa", ['lowongan_ids' => [$low->id]], $h)->assertStatus(422);

    test()->postJson("/api/v1/hris/lamaran/{$l->id}/tahap", ['tahap' => 'DITOLAK', 'alasan' => 'Lainnya', 'catatan' => 'x', 'berubah' => $l->version], $h)
        ->assertForbidden()->assertJsonPath('error.code', 'agen_tidak_berhak');
    $r = test()->postJson("/api/v1/hris/lamaran/{$l->id}/tahap", ['tahap' => 'BARU', 'berubah' => $l->version], $h)
        ->assertOk()->assertJsonPath('data.tahap', 'BARU')->assertJsonPath('data.riwayat.0.oleh', 'Agent Uji');
    test()->postJson("/api/v1/hris/lamaran/{$l->id}/tahap", ['tahap' => 'DISARING', 'berubah' => $r->json('data.berubah')], $h)->assertForbidden();
});

it('never receives salary figures', function () {
    $low = karirLowongan(['biaya_per_orang' => 3500000]);
    $l = calonAgen($low);
    HrisPenawaran::query()->create(['lamaran_id' => $l->id, 'versi' => 1, 'posisi' => 'Barista', 'nominal' => 7654321, 'satuan' => 'BULAN',
        'rincian' => [], 'tanggal_mulai' => '2027-01-04', 'catatan' => '', 'jawaban' => 'MENUNGGU', 'jawaban_catatan' => '']);
    $h = masukAgen(buatAgen());

    test()->getJson('/api/v1/hris/lowongan', $h)->assertOk()->assertJsonPath('data.0.biaya_per_orang', null);
    test()->getJson("/api/v1/hris/lamaran/{$l->id}", $h)->assertOk()->assertJsonPath('data.penawaran', []);
});

it('refuses every other route', function () {
    $h = masukAgen(buatAgen());
    $boleh = ['GET api/v1/me', 'POST api/v1/auth/logout', 'GET api/v1/hris/me/today', 'GET api/v1/hris/settings', 'GET api/v1/hris/lowongan',
        'GET api/v1/hris/rekrutmen/analisa-cv', 'GET api/v1/hris/lamaran', 'GET api/v1/hris/lamaran/{id}', 'GET api/v1/hris/lamaran/{id}/cv',
        'POST api/v1/hris/lamaran/{id}/analisa', 'POST api/v1/hris/lamaran/{id}/tahap'];
    $diuji = 0;
    foreach (Route::getRoutes() as $rute) {
        $cara = $rute->methods()[0];
        if (! str_starts_with($rute->uri(), 'api/v1/hris/') || in_array($cara.' '.$rute->uri(), $boleh, true)) {
            continue;
        }
        $url = '/'.preg_replace('/\{[^}]+\}/', '1', $rute->uri());
        $status = test()->json($cara, $url, [], $h)->status();
        // 404/405: the placeholder does not fit the route's own pattern.
        expect($status)->toBeIn([403, 404, 405], "{$cara} {$url}");
        $diuji += $status === 403 ? 1 : 0;
    }
    expect($diuji)->toBeGreaterThan(150);
    foreach (['/api/v1/account/roster', '/api/v1/hris/payroll/struktur', '/api/v1/hris/kelola/karyawan', '/api/v1/hris/kandidat'] as $url) {
        test()->getJson($url, $h)->assertForbidden()->assertJsonPath('error.code', 'agen_tidak_berhak');
    }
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
