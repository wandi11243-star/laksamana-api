<?php

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/* GET /api/v1/kompas/esb/profit-loss — ESB Core P&L month-to-month + EBITDA. u-wandi is superadmin. */

function plGet(string $query): TestResponse
{
    return test()->withToken(loginAs(officeUser('u-wandi')))->getJson('/api/v1/kompas/esb/profit-loss?'.$query);
}

function plAcc(string $name, array $periods): array
{
    return ['account' => $name, 'allTotal' => array_sum($periods), 'details' => [
        ['area' => null, 'periods' => array_map(fn ($k, $v) => ['key' => $k, 'value' => $v], array_keys($periods), $periods)],
    ]];
}

beforeEach(function () {
    Cache::forget('esb_core_token');
    config(['services.esb_core' => ['url' => 'https://core.test/core', 'username' => 'u', 'password' => 'p']]);
});

it('says the ESB Core account is missing instead of calling ESB', function () {
    config(['services.esb_core.username' => '']);
    Http::fake();
    plGet('year=2026')->assertStatus(503)->assertJsonPath('error.code', 'esb_not_configured');
    Http::assertNothingSent();
});

it('logs in, reads the report and derives EBITDA with depreciation apart', function () {
    Http::fake([
        'core.test/core/auth/login' => Http::response(['result' => ['accessToken' => 'jwt-1']]),
        'core.test/core/report/*' => Http::response(['status' => 'ok', 'result' => [
            'sales' => [plAcc('Penjualan', ['2026-01' => 1000, '2026-02' => 2000])],
            'discounts' => [plAcc('Diskon', ['2026-01' => 100])],
            'cogs' => [plAcc('HPP', ['2026-01' => 300, '2026-02' => 600])],
            'operationalExpenses' => [plAcc('Gaji', ['2026-01' => 200, '2026-02' => 200]), plAcc('Listrik', ['2026-02' => 100])],
            'depreciationAmortizationExpenses' => [plAcc('Penyusutan', ['2026-01' => 50, '2026-02' => 50])],
        ]]),
    ]);
    $res = plGet('year=2026&branchIDs[]=1')->assertOk();
    expect($res->json('data.periods'))->toBe(['2026-01', '2026-02'])
        ->and($res->json('data.ringkasan.total'))->toMatchArray(['danaKeluar' => 1400, 'ebitda' => 1500, 'depresiasi' => 100, 'ebit' => 1400])
        ->and($res->json('data.ringkasan.perPeriode.2026-01.ebitda'))->toEqual(400)
        ->and($res->json('data.sections.operationalExpenses.accounts'))->toHaveCount(2)
        ->and($res->getContent())->not->toContain('jwt-1');
    Http::assertSent(fn (HttpRequest $q) => str_contains($q->url(), '/report/') && $q->hasHeader('Authorization', 'Bearer jwt-1'));
});

it('reports a failed login', function () {
    Http::fake(['core.test/*' => Http::response(['message' => 'bad'], 401)]);
    plGet('year=2026')->assertStatus(502)->assertJsonPath('error.code', 'esb_login_failed');
});

it('rejects a bad year before calling ESB', function () {
    Http::fake();
    plGet('year=abc')->assertStatus(422);
    Http::assertNothingSent();
});

it('saves the report on Refresh, serves it without calling ESB and logs who refreshed', function () {
    Storage::fake('local');
    $tok = loginAs(officeUser('u-wandi'));
    test()->withToken($tok)->getJson('/api/v1/kompas/esb/profit-loss/saved?year=2026')
        ->assertOk()->assertJsonPath('data.laporan', null)->assertJsonPath('data.riwayat', []);

    Http::fake([
        'core.test/core/auth/login' => Http::response(['result' => ['accessToken' => 'jwt-1']]),
        'core.test/core/report/*' => Http::sequence()
            ->push(['result' => ['sales' => [plAcc('Penjualan', ['2026-01' => 1000])]]])
            ->push(['message' => 'down'], 500),
    ]);
    test()->withToken($tok)->postJson('/api/v1/kompas/esb/profit-loss/refresh', ['year' => 2026])
        ->assertOk()->assertJsonPath('data.laporan.periods', ['2026-01'])->assertJsonPath('data.riwayat.0.ok', true);
    test()->withToken($tok)->postJson('/api/v1/kompas/esb/profit-loss/refresh', ['year' => 2026])
        ->assertStatus(502)->assertJsonPath('error.code', 'esb_error');

    Http::fake();
    $res = test()->withToken($tok)->getJson('/api/v1/kompas/esb/profit-loss/saved?year=2026')->assertOk();
    expect($res->json('data.laporan.periods'))->toBe(['2026-01'])
        ->and($res->json('data.diambil'))->not->toBeNull()
        ->and($res->json('data.oleh'))->toBeString()->not->toBe('')
        ->and($res->json('data.riwayat'))->toHaveCount(2)
        ->and($res->json('data.riwayat.0.ok'))->toBeFalse()
        ->and($res->json('data.riwayat.1.ok'))->toBeTrue();
    Http::assertNothingSent();
});
