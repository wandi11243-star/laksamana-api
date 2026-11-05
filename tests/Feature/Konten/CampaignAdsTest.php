<?php

use App\Modules\Konten\Services\CampaignAnalytics;
use App\Support\Modules;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/helpers.php';

/* Meta Ads langsung (kartu Jalan + Kelola): u-andry holds module `konten`
   but is no campaign admin; the superadmin passes the campaign-admin gate. */

beforeEach(function () {
    config(['laksamana.modules.konten.data_dir' => storage_path('framework/testing/konten-db')]);
    app(CampaignAnalytics::class)->ensureTables();
    config(['laksamana.konten.secrets.META_MODEL_API_KEY' => '']);
    config(['laksamana.konten.secrets.META_ADS_TOKEN' => '']);
    kadsDb()->delete("DELETE FROM cg_setting WHERE k IN ('ads_token','ads_akun','kategori')");
});

function kadsDb()
{
    return Modules::db('konten');
}

function kadsToken(): string
{
    return loginAs(officeUser('u-andry'));
}

function adsSeedAkun(): void
{
    kadsDb()->update("INSERT INTO cg_setting (k, v) VALUES ('ads_akun', '111')
        ON DUPLICATE KEY UPDATE v = VALUES(v)");
}

function adsFakeJalan(): void
{
    Http::fake(function ($request) {
        $url = (string) $request->url();
        $q = [];
        parse_str((string) $request->toPsrRequest()->getUri()->getQuery(), $q);
        if (str_contains($url, '/act_111/campaigns')) {
            return Http::response(['data' => [
                ['id' => '201', 'name' => 'Promo Weekend', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE',
                    'daily_budget' => '5000000', 'lifetime_budget' => '0',
                    'start_time' => '2026-10-01T00:00:00+0700', 'stop_time' => '',
                    'adsets' => ['data' => [[
                        'id' => '301', 'name' => 'Set 1', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE',
                        'start_time' => '2026-10-01T00:00:00+0700', 'end_time' => null,
                        'ads' => ['data' => [
                            ['id' => '901', 'name' => 'Iklan A', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE'],
                            ['id' => '902', 'name' => 'Iklan B', 'status' => 'PAUSED', 'effective_status' => 'PAUSED'],
                        ]],
                    ]]]],
                ['id' => '202', 'name' => 'Lebaran Lalu', 'status' => 'PAUSED', 'effective_status' => 'PAUSED',
                    'daily_budget' => '0', 'lifetime_budget' => '10000000',
                    'start_time' => '2026-03-01T00:00:00+0700', 'stop_time' => '2026-03-31T00:00:00+0700'],
            ]]);
        }
        if (str_contains($url, '/act_111/insights')) {
            $preset = $q['date_preset'] ?? '';
            $spend = ['today' => '15000.5', 'this_month' => '300000', 'maximum' => '1500000'][$preset] ?? '0';

            return Http::response(['data' => [
                ['campaign_id' => '201', 'spend' => $spend],
                ['campaign_id' => '202', 'spend' => '0'],
            ]]);
        }
        if (preg_match('#/act_111(\?|$)#', $url)) {
            return Http::response(['name' => 'Laksamana Ads', 'currency' => 'IDR',
                'amount_spent' => '5000000', 'balance' => '100000', 'spend_cap' => '10000000']);
        }

        return Http::response(['error' => ['message' => 'tak dikenal']], 400);
    });
}

it('reads the jalan card live: account + active and paused campaigns', function () {
    config(['laksamana.konten.secrets.META_ADS_TOKEN' => 'tok_live']);
    adsSeedAkun();
    adsFakeJalan();

    $res = $this->withToken(kadsToken())->getJson('/api/v1/konten/analytics/ads/jalan')->assertOk();
    $akun = $res->json('data.akun');
    expect($akun)->toHaveCount(1)
        ->and($akun[0]['nama'])->toBe('Laksamana Ads')
        ->and($akun[0]['mataUang'])->toBe('IDR')
        ->and((float) $akun[0]['totalBelanja'])->toBe(50000.0)
        ->and((float) $akun[0]['tagihan'])->toBe(1000.0)
        ->and((float) $akun[0]['spendCap'])->toBe(100000.0)
        ->and((float) $akun[0]['sisaSpendCap'])->toBe(50000.0);

    $km = $res->json('data.kampanye');
    expect($km)->toHaveCount(2);
    $aktif = collect($km)->firstWhere('id', '201');
    expect($aktif['status'])->toBe('ACTIVE')
        ->and((float) $aktif['budgetHarian'])->toBe(50000.0)
        ->and($aktif['budgetTotal'])->toBeNull()
        ->and($aktif['sumberBudget'])->toBe('harian')
        ->and((float) $aktif['belanjaHariIni'])->toBe(15000.5)
        ->and((float) $aktif['belanjaBulanIni'])->toBe(300000.0)
        ->and((float) $aktif['sejakMulai'])->toBe(1500000.0)
        ->and($aktif['mulai'])->toBe('2026-10-01')
        ->and($aktif['selesai'])->toBeNull()
        ->and($aktif['jalanTerus'])->toBeTrue()
        ->and($aktif['iklanAktif'])->toBe(1)
        ->and($aktif['adIdPertama'])->toBe('901');
    $berhenti = collect($km)->firstWhere('id', '202');
    expect($berhenti['status'])->toBe('PAUSED')
        ->and($berhenti['budgetHarian'])->toBeNull()
        ->and((float) $berhenti['budgetTotal'])->toBe(100000.0)
        ->and($berhenti['sumberBudget'])->toBe('total')
        ->and($berhenti['mulai'])->toBe('2026-03-01')
        ->and($berhenti['selesai'])->toBe('2026-03-31')
        ->and($berhenti['jalanTerus'])->toBeFalse();
});

it('filters the jalan list server-side by status', function () {
    config(['laksamana.konten.secrets.META_ADS_TOKEN' => 'tok_live']);
    adsSeedAkun();
    adsFakeJalan();

    $aktif = $this->withToken(kadsToken())->getJson('/api/v1/konten/analytics/ads/jalan?status=aktif')->assertOk();
    expect($aktif->json('data.kampanye'))->toHaveCount(1)->and($aktif->json('data.kampanye.0.id'))->toBe('201');
    $berhenti = $this->withToken(kadsToken())->getJson('/api/v1/konten/analytics/ads/jalan?status=berhenti')->assertOk();
    expect($berhenti->json('data.kampanye'))->toHaveCount(1)->and($berhenti->json('data.kampanye.0.id'))->toBe('202');
});

it('refuses the jalan card without token and accounts', function () {
    $this->withToken(kadsToken())->getJson('/api/v1/konten/analytics/ads/jalan')
        ->assertStatus(422)->assertJsonPath('error.message', 'Token iklan & ID akun iklan belum diisi di Pengaturan.');
});

it('reads one ad object for the kelola form', function () {
    config(['laksamana.konten.secrets.META_ADS_TOKEN' => 'tok_live']);
    adsSeedAkun();
    Http::fake(fn ($request) => Http::response(['id' => '201', 'name' => 'Promo Weekend',
        'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'daily_budget' => '5000000', 'lifetime_budget' => '0']));

    $res = $this->withToken(kadsToken())->getJson('/api/v1/konten/analytics/ads/objek?jenis=campaign&id=201')->assertOk();
    expect($res->json('data.nama'))->toBe('Promo Weekend')
        ->and((float) $res->json('data.budgetHarian'))->toBe(50000.0)
        ->and($res->json('data.sumberBudget'))->toBe('harian');
});

it('keeps ad changes behind the campaign admin', function () {
    config(['laksamana.konten.secrets.META_ADS_TOKEN' => 'tok_live']);
    adsSeedAkun();

    // One token per test: the Sanctum guard keeps the first user it sees
    // for later calls in the same test, so the admin half lives below.
    $this->withToken(kadsToken())->postJson('/api/v1/konten/analytics/ads/ubah',
        ['jenis' => 'campaign', 'id' => '201', 'aksi' => 'jeda'])->assertStatus(403);
});

it('lets a campaign admin pause an ad and audits it', function () {
    config(['laksamana.konten.secrets.META_ADS_TOKEN' => 'tok_live']);
    adsSeedAkun();
    kadsDb()->delete("DELETE FROM cg_ads_log WHERE objek_id = '201'");
    Http::fake(function ($request) {
        if ($request->method() === 'GET') {
            return Http::response(['id' => '201', 'name' => 'Promo Weekend', 'effective_status' => 'ACTIVE',
                'daily_budget' => '5000000', 'lifetime_budget' => '0']);
        }

        return Http::response(['success' => true]);
    });

    $admin = loginAs(anyActiveUser(true));
    $res = $this->withToken($admin)->postJson('/api/v1/konten/analytics/ads/ubah',
        ['jenis' => 'campaign', 'id' => '201', 'aksi' => 'jeda'])->assertOk();
    expect($res->json('data.status'))->toBe('PAUSED');
    $log = kadsDb()->selectOne("SELECT jenis, objek_id, aksi, sebelum, sesudah FROM cg_ads_log WHERE objek_id = '201'");
    expect($log->aksi)->toBe('jeda')->and($log->sesudah)->toBe('PAUSED');
});

it('rejects a budget over 5x and a budget where none exists', function () {
    config(['laksamana.konten.secrets.META_ADS_TOKEN' => 'tok_live']);
    adsSeedAkun();
    // One catch-all fake: Http::fake() appends stubs and the first
    // non-null answer wins, so a second fake would never be reached.
    Http::fake(function ($request) {
        if ($request->method() === 'GET') {
            if (str_contains($request->url(), '/901')) {
                return Http::response(['id' => '901', 'name' => 'Iklan A', 'effective_status' => 'ACTIVE']);
            }

            return Http::response(['id' => '201', 'name' => 'Promo', 'effective_status' => 'ACTIVE',
                'daily_budget' => '5000000', 'lifetime_budget' => '0']);
        }

        return Http::response(['success' => true]);
    });
    $admin = loginAs(anyActiveUser(true));

    $this->withToken($admin)->postJson('/api/v1/konten/analytics/ads/ubah',
        ['jenis' => 'campaign', 'id' => '201', 'budget' => '250001'])
        ->assertStatus(422)
        ->assertJsonPath('error.message', 'Budget baru lebih dari 5× budget sekarang (50.000) — periksa lagi angkanya.');

    $this->withToken($admin)->postJson('/api/v1/konten/analytics/ads/ubah',
        ['jenis' => 'ad', 'id' => '901', 'budget' => '50000'])
        ->assertStatus(422)
        ->assertJsonPath('error.message', 'Tingkat ini tidak punya budget harian maupun total — budget hanya bisa diubah di tingkat yang memilikinya.');
});

it('runs research with a period and drops an off-list fokus', function () {
    config(['laksamana.konten.secrets.META_MODEL_API_KEY' => 'fake-key']);
    kadsDb()->update("INSERT INTO cg_setting (k, v) VALUES ('kategori', '[\"Hook 3 Detik\",\"Promo\"]')
        ON DUPLICATE KEY UPDATE v = VALUES(v)");
    Http::fake([
        'api.meta.ai/*' => Http::response(['content' => [['type' => 'text', 'text' => '{"ringkasan":"R","pola":[],"tren":[],"ide":[],"waktuTayang":[],"hashtag":[],"peringatan":[]}']],
            'model' => CampaignAnalytics::AI_MODELS[0]]),
    ]);
    $res = $this->withToken(kadsToken())->postJson('/api/v1/konten/analytics/research',
        ['topik' => 'kopi', 'periode' => '7', 'fokus' => 'Bukan Pilar'])->assertOk();
    expect($res->json('data.hasil.ringkasan'))->toBe('R');

    $this->withToken(kadsToken())->postJson('/api/v1/konten/analytics/research',
        ['topik' => 'kopi', 'periode' => 'kapan'])->assertStatus(422);
});

it('generates the bank from evidence range and pilar filter', function () {
    config(['laksamana.konten.secrets.META_MODEL_API_KEY' => 'fake-key']);
    kadsDb()->update("INSERT INTO cg_setting (k, v) VALUES ('kategori', '[\"Hook 3 Detik\",\"Promo\"]')
        ON DUPLICATE KEY UPDATE v = VALUES(v)");
    Http::fake([
        'api.meta.ai/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode([
            'ringkasan' => 'R',
            'ide' => [
                ['judul' => 'Ide hook', 'platform' => 'TikTok', 'pilar' => 'Hook 3 Detik', 'tanggal' => '2026-11-05'],
                ['judul' => 'Ide lain', 'platform' => 'TikTok', 'pilar' => 'Promo', 'tanggal' => 'bukan-tanggal'],
            ],
        ])]],
            'model' => CampaignAnalytics::AI_MODELS[0]]),
    ]);
    $res = $this->withToken(kadsToken())->postJson('/api/v1/konten/analytics/bank/generate',
        ['dataDari' => '2026-10-01', 'dataSampai' => '2026-10-31', 'pilar' => ['Hook 3 Detik']])->assertOk();
    expect($res->json('data.jumlah'))->toBe(1);
    $ide = kadsDb()->selectOne('SELECT judul, pilar, tanggal FROM cg_bank WHERE batch = ?', [$res->json('data.batch')]);
    expect($ide->judul)->toBe('Ide hook')->and($ide->pilar)->toBe('Hook 3 Detik');

    $this->withToken(kadsToken())->postJson('/api/v1/konten/analytics/bank/generate',
        ['dataDari' => '2026-10-01'])->assertStatus(422);
});
