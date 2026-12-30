<?php

use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLamaranAnalisa;
use App\Modules\Hris\Models\HrisLamaranAnalisaCocok;
use App\Modules\Hris\Services\HrisKarirService;
use App\Modules\Hris\Services\HrisLamaranService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/karir_helpers.php';

/*
 * The "Analisa CV" page: the AI compares a CV with the open vacancies HR
 * ticked, only when HR presses the button and confirms the candidate agreed.
 */

const CV_UJI = "Siti Aminah\nHP: 0813-1111-2222\nBarista, Kedai Contoh 2021 - 2024\nMembuat latte art";

beforeEach(function () {
    Storage::fake('local');
    karirDivisi('bar');
    config(['hris.ai_key' => 'kunci-uji', 'hris.ai_model' => 'anthropic/claude-haiku-5-5', 'hris.ai_batas_bulan' => 300]);
    Http::preventStrayRequests();
});

/** Answers "met" for a vacancy whose name is in $cocok and "not mentioned" for the rest, one criterion each. */
function aiMenjawab(array $cocok = ['Barista'], int $status = 200, ?array $jawaban = null, string $berhenti = 'end_turn'): void
{
    Http::fake(['api.nusarouter.com/*' => function (Request $q) use ($cocok, $status, $jawaban, $berhenti) {
        preg_match_all('/^Lowongan (\d+): (.+)$/m', $q['messages'][0]['content'], $m, PREG_SET_ORDER);
        $jawaban ??= ['lowongan' => array_map(fn ($x) => ['no' => (int) $x[1], 'kriteria' => [in_array($x[2], $cocok, true)
            ? ['no' => 1, 'status' => 'TERPENUHI', 'kutipan' => 'latte art'] : ['no' => 1, 'status' => 'TIDAK_TERLIHAT', 'kutipan' => '']]], $m),
            'ringkasan' => 'Tiga tahun sebagai barista.', 'kekuatan' => ['Latte art'], 'perlu_digali' => ['Jam ramai'], 'pertanyaan' => ['Ceritakan jam tersibuk.']];

        return Http::response(['content' => [['type' => 'text', 'text' => 'Ini: '.json_encode($jawaban)]],
            'stop_reason' => $berhenti, 'usage' => ['input_tokens' => 4, 'cache_creation_input_tokens' => 896, 'output_tokens' => 300]], $status);
    }]);
}

function analisaMinta(array $lowIds, array $over = []): array
{
    return $over + ['cv' => base64_encode(CV_UJI), 'cv_nama' => 'cv.txt', 'lowongan_ids' => $lowIds, 'nama' => 'Siti Aminah', 'kandidat_setuju' => true];
}

function hrAnalisa(): array
{
    hrisMakeHr('u-dwipa');

    return ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];
}

function analisaLamaran($low, string $nama = 'Siti Aminah', string $hp = '081311112222', string $cv = CV_UJI, string $berkas = 'cv.txt'): HrisLamaran
{
    return app(HrisLamaranService::class)->buatLamaran(hrisMe('u-dwipa'), $low, ['nama' => $nama, 'hp' => $hp,
        'sumber' => 'WA', 'cv' => base64_encode($cv), 'cv_nama' => $berkas]);
}

function daftarAnalisa(array $h, string $sumber, string $lebih = '')
{
    return test()->getJson("/api/v1/hris/rekrutmen/analisa-cv?sumber={$sumber}{$lebih}", $h)->assertOk();
}

it('compares an unsaved CV with every ticked vacancy in one call, without identity, and keeps the result when filed', function () {
    aiMenjawab();
    $h = hrAnalisa();
    $kasir = karirLowongan(['posisi' => 'Kasir', 'kriteria' => 'Pernah pegang kas']);
    $barista = karirLowongan(['kriteria' => 'Latte art']);

    $r = test()->postJson('/api/v1/hris/rekrutmen/analisa-cv', analisaMinta([$kasir->id, $barista->id]), $h)->assertOk();
    expect($r->json('data.cocok.0'))->toBe(['lowongan_id' => $barista->id, 'posisi' => 'Barista', 'buka' => true, 'kelompok' => 'POTENSIAL', 'skor' => 100,
        'kriteria' => [['teks' => 'Latte art', 'status' => 'TERPENUHI', 'kutipan' => 'latte art', 'wajib' => false]], 'usang' => false])
        ->and($r->json('data.cocok.1'))->toMatchArray(['posisi' => 'Kasir', 'kelompok' => 'PERLU_DICEK', 'skor' => 0])
        ->and($r->json('data.ringkasan'))->toBe('Tiga tahun sebagai barista.')->and($r->json('data.usang'))->toBeFalse();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $q) => $q->hasHeader('Authorization', 'Bearer kunci-uji') && $q['model'] === 'anthropic/claude-haiku-5-5'
        && ! preg_match('/Siti|Aminah|0813|2222/', $q->body()) && str_contains($q->body(), 'Kedai Contoh'));

    test()->postJson("/api/v1/hris/lowongan/{$barista->id}/lamaran", ['nama' => 'Siti Aminah', 'hp' => '081311112222', 'sumber' => 'WA',
        'cv' => base64_encode(CV_UJI), 'cv_nama' => 'cv.txt'], $h)->assertCreated()->assertJsonPath('data.analisa.cocok.0.posisi', 'Barista');
    // The Pipeline shows the fit with the vacancy the person applied for.
    test()->getJson('/api/v1/hris/lamaran?lowongan='.$barista->id, $h)->assertOk()->assertJsonPath('data.0.analisa', ['kelompok' => 'POTENSIAL', 'skor' => 100]);

    $audit = HrisAudit::query()->where('aksi', 'cv_dianalisa_ai')->get();
    expect($audit)->toHaveCount(1)->and($audit[0]->data)->toMatchArray(['kandidat_setuju' => true, 'token_masuk' => 900])
        ->and(json_encode($audit[0]->data))->not->toContain('Siti');
});

it('pays again only for a vacancy not compared yet, and keeps the earlier ones', function () {
    aiMenjawab();
    $h = hrAnalisa();
    $barista = karirLowongan(['kriteria' => 'Latte art']);
    $kasir = karirLowongan(['posisi' => 'Kasir', 'kriteria' => 'Pernah pegang kas']);
    $l = analisaLamaran($barista);
    $minta = fn (array $ids) => test()->postJson("/api/v1/hris/lamaran/{$l->id}/analisa", ['lowongan_ids' => $ids, 'kandidat_setuju' => true], $h)->assertOk();

    $minta([$barista->id])->assertJsonPath('data.lamaran_id', $l->id)->assertJsonPath('data.tahap', 'BARU')->assertJsonCount(1, 'data.analisa.cocok');
    Cache::flush();
    $minta([$barista->id]);
    Http::assertSentCount(1);
    $minta([$kasir->id])->assertJsonCount(2, 'data.analisa.cocok');
    Http::assertSentCount(2);
});

it('moves a CV from the unread list to the results, and carries the result into another vacancy', function () {
    aiMenjawab(['Kasir']);
    $h = hrAnalisa();
    $barista = karirLowongan(['kriteria' => 'Latte art']);
    $kasir = karirLowongan(['posisi' => 'Kasir', 'kriteria' => 'Pernah pegang kas']);
    karirLowongan(['posisi' => 'Cook', 'kriteria' => '', 'kualifikasi_publik' => null]);
    $l = analisaLamaran($barista);
    analisaLamaran($barista, 'Tanpa Teks', '081311113333', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 'cv.png');

    $r = daftarAnalisa($h, 'BELUM')->assertJsonPath('meta.total', 2)->assertJsonPath('meta.ai', ['aktif' => true, 'terpakai' => 0, 'batas' => 300]);
    expect(array_column($r->json('data'), 'cv_terbaca', 'nama'))->toBe(['Tanpa Teks' => false, 'Siti Aminah' => true])
        ->and(array_column($r->json('meta.lowongan'), 'kriteria', 'posisi'))->toBe(['Barista' => 1, 'Cook' => 0, 'Kasir' => 1]);

    test()->postJson("/api/v1/hris/lamaran/{$l->id}/analisa", ['lowongan_ids' => [$barista->id, $kasir->id], 'kandidat_setuju' => true], $h)->assertOk()
        ->assertJsonPath('data.analisa.cocok.0.posisi', 'Kasir');
    daftarAnalisa($h, 'BELUM')->assertJsonPath('meta.total', 1);
    daftarAnalisa($h, 'SUDAH')->assertJsonPath('meta.total', 1)->assertJsonPath('meta.ai.terpakai', 1)->assertJsonPath('data.0.terdaftar.0.lowongan_id', $barista->id);

    // HR files the person for the better fit, long after the cached result is gone.
    Cache::flush();
    $baru = test()->postJson("/api/v1/hris/lowongan/{$kasir->id}/lamaran", ['kandidat_id' => $l->kandidat_id, 'sumber' => 'ARSIP'], $h)->assertCreated()->json('data.id');
    $r = daftarAnalisa($h, 'SUDAH')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.lamaran_id', $baru);
    expect(array_column($r->json('data.0.terdaftar'), 'lowongan_id'))->toEqualCanonicalizing([$barista->id, $kasir->id]);
    Http::assertSentCount(1);
});

it('puts the best fit first, for all vacancies or the one HR filters by', function () {
    $h = hrAnalisa();
    $barista = karirLowongan(['kriteria' => 'Latte art']);
    $kasir = karirLowongan(['posisi' => 'Kasir', 'kriteria' => 'Pernah pegang kas']);
    $skor = [['Ani', 60, 90], ['Budi', 80, null], ['Cici', 70, 10]];
    foreach ($skor as $i => [$nama, $b, $k]) {
        $l = analisaLamaran($barista, $nama, '08131111444'.$i, CV_UJI.$i);
        $a = HrisLamaranAnalisa::query()->create(['lamaran_id' => $l->id, 'hasil' => [], 'sidik' => 'x', 'model' => 'm', 'versi_prompt' => 'v', 'oleh' => 'HR', 'waktu' => 1]);
        foreach (array_filter([$barista->id => $b, $kasir->id => $k], fn ($s) => $s !== null) as $id => $s) {
            $a->cocok()->create(['lowongan_id' => $id, 'kelompok' => 'PERLU_DICEK', 'skor' => $s, 'kriteria' => [], 'sidik' => 'x']);
        }
    }
    $nama = fn (string $lebih = '') => array_column(daftarAnalisa($h, 'SUDAH', $lebih)->json('data'), 'nama');
    expect($nama())->toBe(['Ani', 'Budi', 'Cici'])->and($nama('&lowongan='.$barista->id))->toBe(['Budi', 'Cici', 'Ani'])
        ->and($nama('&lowongan='.$kasir->id))->toBe(['Ani', 'Cici']);
    // A closed vacancy no longer lifts anyone.
    $kasir->update(['status' => 'TUTUP']);
    expect($nama())->toBe(['Budi', 'Cici', 'Ani']);
});

it('lists the buffer whether analysed or not', function () {
    $h = hrAnalisa();
    $l = analisaLamaran(karirLowongan(['kriteria' => 'Latte art']));
    daftarAnalisa($h, 'BUFFER')->assertJsonPath('meta.total', 0);
    $l->update(['tahap' => 'DITOLAK', 'alasan_tolak' => HrisLamaranService::ALASAN_BUFFER]);
    daftarAnalisa($h, 'BUFFER')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.nama', 'Siti Aminah');
    daftarAnalisa($h, 'BELUM')->assertJsonPath('meta.total', 0);
});

it('marks what is outdated, and deletes the analysis with the person', function () {
    aiMenjawab();
    $h = hrAnalisa();
    $low = karirLowongan(['kriteria' => 'Latte art']);
    $l = analisaLamaran($low);
    $detail = fn () => test()->getJson("/api/v1/hris/lamaran/{$l->id}", $h)->assertOk();
    $detail()->assertJsonPath('data.analisa', null);
    test()->postJson("/api/v1/hris/lamaran/{$l->id}/analisa", ['lowongan_ids' => [$low->id], 'kandidat_setuju' => true], $h)->assertOk();
    $detail()->assertJsonPath('data.analisa.usang', false)->assertJsonPath('data.analisa.cocok.0.usang', false);

    $low->update(['kriteria' => 'Bahasa Inggris']);
    $l->update(['teks_cv' => 'CV baru']);
    $detail()->assertJsonPath('data.analisa.usang', true)->assertJsonPath('data.analisa.cocok.0.usang', true);

    HrisLamaran::query()->whereKey($l->id)->delete();
    expect(HrisLamaranAnalisa::query()->count())->toBe(0)->and(HrisLamaranAnalisaCocok::query()->count())->toBe(0);
});

it('never calls the AI without consent, a key, an open vacancy with criteria, text, or room in the month', function (array $ubah, int $status, string $kode) {
    Http::fake();
    config($ubah['config'] ?? []);
    if (isset($ubah['audit'])) {
        HrisAudit::query()->create(['waktu' => now()->getTimestampMs(), 'aktor' => 'HR', 'aksi' => 'cv_dianalisa_ai', 'ref_tipe' => '', 'ref_id' => '']);
    }
    $h = hrAnalisa();
    $low = karirLowongan(($ubah['low'] ?? []) + ['kriteria' => 'Latte art', 'kualifikasi_publik' => null]);
    test()->postJson('/api/v1/hris/rekrutmen/analisa-cv', analisaMinta([$low->id], $ubah['isi'] ?? []), $h)
        ->assertStatus($status)->assertJsonPath('error.code', $kode);
    Http::assertNothingSent();
})->with([
    'no consent' => [['isi' => ['kandidat_setuju' => false]], 422, 'validation_failed'],
    'no vacancy' => [['isi' => ['lowongan_ids' => []]], 422, 'validation_failed'],
    'too many vacancies' => [['isi' => ['lowongan_ids' => range('a', 'i')]], 422, 'validation_failed'],
    'a closed vacancy' => [['low' => ['status' => 'TUTUP']], 409, 'lowongan_tutup'],
    'no key' => [['config' => ['hris.ai_key' => '']], 503, 'ai_belum_dikonfigurasi'],
    'a free model' => [['config' => ['hris.ai_model' => 'openai/gpt-oss-120b:free']], 503, 'ai_belum_dikonfigurasi'],
    'no criteria' => [['low' => ['kriteria' => '']], 422, 'kriteria_kosong'],
    'a photo' => [['isi' => ['cv' => base64_encode("\xFF\xD8\xFF\xE0 foto"), 'cv_nama' => 'cv.jpg']], 422, 'cv_tanpa_teks'],
    'monthly limit' => [['config' => ['hris.ai_batas_bulan' => 1], 'audit' => true], 429, 'ai_batas_bulan'],
]);

it('says what went wrong when the AI fails, and saves nothing', function (int $status, ?array $jawaban, string $berhenti = 'end_turn') {
    aiMenjawab([], $status, $jawaban, $berhenti);
    $h = hrAnalisa();
    $low = karirLowongan(['kriteria' => 'Latte art']);
    test()->postJson('/api/v1/hris/rekrutmen/analisa-cv', analisaMinta([$low->id]), $h)
        ->assertStatus(503)->assertJsonPath('error.code', 'ai_gagal');
    expect(HrisAudit::query()->where('aksi', 'cv_dianalisa_ai')->count())->toBe(0);
})->with([
    'provider down' => [500, null],
    'answer outside the contract' => [200, ['lowongan' => 'bagus']],
    'model refuses' => [200, null, 'refusal'],
    'answer cut off' => [200, null, 'max_tokens'],
]);

it('sets apart who fails a must-have, and archives them only when HR presses, with the reason', function () {
    aiMenjawab([], 200, ['lowongan' => [
        ['no' => 1, 'kriteria' => [['no' => 1, 'status' => 'BERTENTANGAN', 'kutipan' => 'Barista, Kedai Contoh'], ['no' => 2, 'status' => 'TERPENUHI', 'kutipan' => 'latte art']]],
        ['no' => 2, 'kriteria' => [['no' => 1, 'status' => 'SEBAGIAN', 'kutipan' => 'latte art']]],
    ]]);
    $h = hrAnalisa();
    $it = karirLowongan(['posisi' => 'Staf IT', 'syarat_wajib' => 'Lulusan IT', 'kriteria' => "Lulusan IT\nTeliti", 'tanggung_jawab' => "- Merawat server\n- Membantu kasir"]);
    $barista = karirLowongan(['kriteria' => 'Latte art']);
    $l = analisaLamaran($it);
    $lain = analisaLamaran($barista, 'Budi Santoso', '081311115555', CV_UJI.' lain');
    test()->postJson("/api/v1/hris/lamaran/{$l->id}/analisa", ['lowongan_ids' => [$it->id, $barista->id], 'kandidat_setuju' => true], $h)->assertOk()
        // Half a fit still comes before a failed must-have.
        ->assertJsonPath('data.analisa.cocok.0.posisi', 'Barista')
        ->assertJsonPath('data.analisa.cocok.1.kelompok', 'TIDAK_SYARAT')->assertJsonPath('data.analisa.cocok.1.kriteria.0.wajib', true)
        ->assertJsonPath('data.analisa.cocok.1.kriteria.1.wajib', false)->assertJsonPath('data.tahap', 'BARU');
    Http::assertSent(fn (Request $q) => str_contains($q['messages'][0]['content'], 'Merawat server') && substr_count($q['messages'][0]['content'], 'Lulusan IT') === 1);

    daftarAnalisa($h, 'GUGUR')->assertJsonPath('meta.total', 1)->assertJsonPath('meta.gugur', 1)->assertJsonPath('data.0.lamaran_id', $l->id);
    $arsip = fn () => test()->postJson('/api/v1/hris/rekrutmen/analisa-cv/arsip', ['lamaran_ids' => [$l->id, $lain->id]], $h)->assertOk();
    // The requirement changed since the reading: nobody is archived on an old answer.
    $it->update(['syarat_wajib' => 'Lulusan IT atau sederajat']);
    $arsip()->assertJsonPath('data', ['diarsipkan' => [], 'dilewati' => 2]);
    $it->update(['syarat_wajib' => 'Lulusan IT']);
    $arsip()->assertJsonPath('data', ['diarsipkan' => [$l->id], 'dilewati' => 1]);

    $l->refresh();
    expect([$l->tahap, $l->alasan_tolak, $l->alasan_catatan])->toBe(['DITOLAK', HrisLamaranService::ALASAN_SYARAT, 'Syarat wajib tidak terpenuhi: Lulusan IT (di CV: Barista, Kedai Contoh)'])
        ->and($lain->refresh()->tahap)->toBe('BARU');
    daftarAnalisa($h, 'GUGUR')->assertJsonPath('meta.total', 0);
    daftarAnalisa($h, 'SUDAH')->assertJsonPath('meta.total', 0);
    daftarAnalisa($h, 'BUFFER')->assertJsonPath('meta.total', 0);
    test()->postJson("/api/v1/hris/lamaran/{$l->id}/batalkan", ['alasan' => 'Salah baca', 'berubah' => $l->version], $h)->assertOk();
    expect($l->refresh()->tahap)->toBe('BARU');
});

it('lets HR set must-haves on a vacancy that is already open, never on the website', function () {
    $h = hrAnalisa();
    $low = karirLowongan(['kriteria' => 'Teliti']);
    test()->patchJson("/api/v1/hris/lowongan/{$low->id}", ['syarat_wajib' => " Lulusan IT\nBisa Excel ", 'berubah' => $low->version], $h)
        ->assertOk()->assertJsonPath('data.syarat_wajib', "Lulusan IT\nBisa Excel");
    test()->postJson("/api/v1/hris/lowongan/{$low->id}/duplikat", [], $h)->assertCreated()->assertJsonPath('data.syarat_wajib', "Lulusan IT\nBisa Excel");
    expect(json_encode(app(HrisKarirService::class)->bentukLowonganPublik($low->fresh())))->not->toContain('syarat_wajib');
});

it('is closed to crew', function () {
    $h = ['Authorization' => 'Bearer '.hrisToken('u-arif')];
    test()->postJson('/api/v1/hris/rekrutmen/analisa-cv', analisaMinta([karirLowongan()->id]), $h)->assertForbidden();
    test()->getJson('/api/v1/hris/rekrutmen/analisa-cv', $h)->assertForbidden();
    test()->postJson('/api/v1/hris/rekrutmen/analisa-cv/arsip', ['lamaran_ids' => ['x']], $h)->assertForbidden();
});

it('holds a website applicant outside the pipeline until HR picks a vacancy for them', function () {
    $h = hrAnalisa();
    $barista = karirLowongan();
    $kasir = karirLowongan(['posisi' => 'Kasir', 'slug' => 'kasir']);
    karirKirim(karirIsian($barista))->assertCreated();
    $l = HrisLamaran::query()->firstOrFail();
    $pindah = fn (array $isi) => test()->postJson("/api/v1/hris/lamaran/{$l->id}/tahap", $isi + ['berubah' => (int) $l->fresh()->version], $h);

    expect($l->tahap)->toBe('PRASELEKSI')
        ->and(app(HrisLamaranService::class)->hitungPerTahap($barista->id)['BARU'])->toBe(0);
    expect(array_column(daftarAnalisa($h, 'CALON')->assertOk()->json('data'), 'lamaran_id'))->toBe([$l->id]);
    $pindah(['tahap' => 'DISARING'])->assertStatus(422);

    $pindah(['tahap' => 'BARU', 'lowongan_id' => $kasir->id])->assertOk();
    expect($l->fresh()->tahap)->toBe('BARU')->and($l->fresh()->lowongan_id)->toBe($kasir->id)
        ->and(daftarAnalisa($h, 'CALON')->json('data'))->toBe([]);
});

it('lists a rejected waiting applicant as archived', function () {
    $h = hrAnalisa();
    karirKirim(karirIsian(karirLowongan()))->assertCreated();
    $l = HrisLamaran::query()->firstOrFail();
    $arsip = fn () => array_column(test()->getJson('/api/v1/hris/kandidat?arsip=1', $h)->assertOk()->json('data'), 'id');
    expect($arsip())->toBe([]);

    test()->postJson("/api/v1/hris/lamaran/{$l->id}/tahap", ['tahap' => 'DITOLAK', 'alasan' => 'Disimpan ke buffer', 'berubah' => (int) $l->version], $h)->assertOk();
    expect($l->fresh()->tahap)->toBe('ARSIP')->and($arsip())->toBe([$l->kandidat_id]);
});

it('keeps a CV without a vacancy, compares it with one opened later, and files it there on HR\'s press', function () {
    aiMenjawab();
    $h = hrAnalisa();
    $isi = ['nama' => 'Siti Aminah', 'hp' => '081311112222', 'sumber' => 'WA', 'cv' => base64_encode(CV_UJI), 'cv_nama' => 'cv.txt'];
    $id = test()->postJson('/api/v1/hris/rekrutmen/calon', $isi, $h)->assertCreated()
        ->assertJsonPath('data.tahap', 'PRASELEKSI')->assertJsonPath('data.lowongan_id', null)->assertJsonPath('data.posisi', null)->json('data.id');
    $l = HrisLamaran::query()->findOrFail($id);
    test()->postJson('/api/v1/hris/rekrutmen/calon', ['kandidat_id' => $l->kandidat_id, 'sumber' => 'ARSIP'], $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'lamaran_sudah_ada');

    test()->getJson('/api/v1/hris/lamaran', $h)->assertOk()->assertJsonPath('meta.total', 0);
    test()->getJson("/api/v1/hris/lamaran/{$id}", $h)->assertOk()->assertJsonPath('data.aksi', null);
    test()->getJson('/api/v1/hris/rekrutmen/dasbor', $h)->assertOk();
    test()->getJson('/api/v1/hris/rekrutmen/buffer', $h)->assertOk()->assertJsonPath('data.total', 0);
    test()->getJson("/api/v1/hris/kandidat/{$l->kandidat_id}", $h)->assertOk()->assertJsonPath('data.lamaran.0.posisi', null);
    daftarAnalisa($h, 'CALON')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.posisi', null);
    test()->postJson("/api/v1/hris/lamaran/{$id}/tahap", ['tahap' => 'BARU', 'berubah' => (int) $l->version], $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'lowongan_tutup');

    $barista = karirLowongan(['kriteria' => 'Latte art']);
    test()->postJson("/api/v1/hris/lamaran/{$id}/analisa", ['lowongan_ids' => [$barista->id], 'kandidat_setuju' => true], $h)->assertOk()
        ->assertJsonPath('data.analisa.cocok.0.kelompok', 'POTENSIAL')->assertJsonPath('data.tahap', 'PRASELEKSI');
    daftarAnalisa($h, 'SUDAH')->assertJsonPath('data.0.lamaran_id', $id);

    test()->postJson("/api/v1/hris/lamaran/{$id}/tahap", ['tahap' => 'BARU', 'lowongan_id' => $barista->id, 'berubah' => (int) $l->fresh()->version], $h)
        ->assertOk()->assertJsonPath('data.posisi', 'Barista');
    expect(HrisLamaran::query()->count())->toBe(1);
    test()->getJson('/api/v1/hris/lamaran?lowongan='.$barista->id, $h)->assertOk()->assertJsonPath('data.0.analisa.kelompok', 'POTENSIAL');
});

it('archives a CV without a vacancy and brings it back', function () {
    $h = hrAnalisa();
    $id = test()->postJson('/api/v1/hris/rekrutmen/calon', ['nama' => 'Budi', 'hp' => '081311113333', 'sumber' => 'WA'], $h)->assertCreated()->json('data.id');
    $l = HrisLamaran::query()->findOrFail($id);
    test()->postJson("/api/v1/hris/lamaran/{$id}/tahap", ['tahap' => 'DITOLAK', 'alasan' => 'Disimpan ke buffer', 'berubah' => (int) $l->version], $h)
        ->assertOk()->assertJsonPath('data.tahap', 'ARSIP');
    test()->postJson("/api/v1/hris/lamaran/{$id}/batalkan", ['alasan' => 'Salah tekan', 'berubah' => (int) $l->fresh()->version], $h)
        ->assertOk()->assertJsonPath('data.tahap', 'PRASELEKSI');
});

it('refuses crew keeping a CV without a vacancy', function () {
    test()->postJson('/api/v1/hris/rekrutmen/calon', ['nama' => 'X', 'hp' => '081311114444', 'sumber' => 'WA'],
        ['Authorization' => 'Bearer '.hrisToken('u-arif')])->assertForbidden();
});
