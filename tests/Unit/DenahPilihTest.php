<?php

use App\Modules\Automation\Feeds\ReservasiHarian;
use App\Modules\Automation\Maps\DenahLink;
use App\Modules\Automation\Maps\DenahMap;
use App\Modules\Automation\Support\ReadDb;
use App\Modules\Reservasi\Services\ReservasiState;
use App\Support\Modules;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/*
 * Guest seat picker (office-vue /d/<token>): a denah link minted for one chat
 * lets the guest pick tables and send them back to that chat through the n8n
 * webhook. Boots the app without a real database: the reservasi connection is
 * an in-memory SQLite, so the master read fails (built-in plan) and the
 * reservation feed is mocked where the test does not build its own rows.
 */
uses(LaravelTestCase::class);

const DENAH_TEST_DATE = '2031-07-10';

beforeEach(function () {
    $conn = Modules::connectionName('reservasi');
    config([
        "database.connections.$conn" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'database.connections.automation_ro.host' => '',
        'denah.pilih_webhook' => 'https://n8n.example.test/webhook/denah-pilih',
        'denah.pilih_secret' => 'rahasia-uji',
    ]);
});

/** U1 is booked at 20:00; anything within 180 minutes of the link time counts. */
function denahMockFeed(): void
{
    test()->mock(ReservasiHarian::class, function ($m) {
        $m->shouldReceive('daily')->andReturn(['rows' => [['time' => '20:00', 'tables' => 'U1']]]);
        $m->shouldReceive('publicRows')->andReturn([['id' => 'r1', 'name' => 'Tamu', 'date' => DENAH_TEST_DATE, 'time' => '20:00', 'table' => 'U1', 'status' => 'Confirmed', 'pax' => 4]]);
    });
}

function denahPilihToken(int $conv = 401, int $ttlOffset = 0): string
{
    return DenahLink::mint(DENAH_TEST_DATE, '19:00', time() + $ttlOffset, '', 0, $conv)['token'];
}

function denahPilihPost(string $token, array $tables): TestResponse
{
    return test()->postJson('/api/v1/automation/denah-pilih', ['t' => $token, 'tables' => $tables]);
}

it('carries the conversation id only in chat links', function () {
    $withConv = DenahLink::verify(denahPilihToken(401), time());
    expect($withConv['ok'])->toBeTrue()->and($withConv['conv'])->toBe(401);

    $plain = DenahLink::mint(DENAH_TEST_DATE, '19:00', time());
    $checked = DenahLink::verify($plain['token'], time());
    expect($checked['ok'])->toBeTrue()->and($checked['conv'])->toBe(0);
});

it('serves the plan data, and says whether the link may pick', function () {
    denahMockFeed();

    $this->getJson('/api/v1/automation/denah-data?t='.denahPilihToken())
        ->assertOk()
        ->assertJsonPath('data.date', DENAH_TEST_DATE)
        ->assertJsonPath('data.time', '19:00')
        ->assertJsonPath('data.pick', true)
        ->assertJsonPath('data.reservations.0.table', 'U1');

    $plain = DenahLink::mint(DENAH_TEST_DATE, '19:00', time())['token'];
    $this->getJson('/api/v1/automation/denah-data?t='.$plain)->assertOk()->assertJsonPath('data.pick', false);
    $this->getJson('/api/v1/automation/denah-data?t='.denahPilihToken(401, -DenahLink::TTL_SECONDS - 5))->assertStatus(410);
    $this->getJson('/api/v1/automation/denah-data?t=rusak')->assertStatus(403);
});

it('strips every guest detail from the public rows', function () {
    $db = ReadDb::for('reservasi');
    $t = ReservasiState::t('reservations');
    $db->statement("CREATE TABLE {$t} (tanggal TEXT, data TEXT)");
    $rows = [
        ['id' => 'res-1', 'name' => 'Budi Rahasia', 'phone' => '081234567890', 'date' => DENAH_TEST_DATE, 'time' => '20:00', 'table' => '21, 22', 'pax' => 6,
            'status' => 'Confirmed', 'note' => 'ulang tahun', 'dpAmount' => 300000, 'arrivals' => [['pax' => 2, 'name' => 'Budi Rahasia']], 'checkinAt' => 1000],
        ['id' => 'res-2', 'name' => 'Batal', 'phone' => '0899', 'date' => DENAH_TEST_DATE, 'time' => '19:00', 'table' => 'U2', 'pax' => 2, 'status' => 'Cancelled'],
    ];
    foreach ($rows as $r) {
        $db->insert("INSERT INTO {$t} (tanggal, data) VALUES (?, ?)", [DENAH_TEST_DATE, json_encode($r)]);
    }

    $out = app(ReservasiHarian::class)->publicRows('2031-07-09', '2031-07-11');
    expect($out)->toHaveCount(1)
        ->and($out[0])->toMatchArray(['id' => 'r1', 'name' => 'Tamu', 'table' => '21, 22', 'pax' => 6, 'checkinAt' => 1000, 'arrivals' => [['pax' => 2]]]);
    $json = json_encode($out);
    expect($json)->not->toContain('Budi')->not->toContain('0812')->not->toContain('res-1')
        ->not->toContain('ulang tahun')->not->toContain('300000');
});

it('relays a confirmed choice of several free tables to n8n', function () {
    denahMockFeed();
    Http::fake(['n8n.example.test/*' => Http::response(['ok' => true])]);

    denahPilihPost(denahPilihToken(), ['U2', 'U3', 'U2'])
        ->assertOk()
        ->assertJsonPath('data.tables', ['U2', 'U3']);

    Http::assertSent(function (ClientRequest $r) {
        return $r->url() === 'https://n8n.example.test/webhook/denah-pilih'
            && $r->header('X-Denah-Secret') === ['rahasia-uji']
            && $r['conversation_id'] === 401
            && $r['date'] === DENAH_TEST_DATE
            && $r['time'] === '19:00'
            && $r['tables'] === ['U2', 'U3'];
    });
});

it('refuses a table that is already booked and names it', function () {
    denahMockFeed();
    Http::fake();

    denahPilihPost(denahPilihToken(), ['U2', 'U1'])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'taken')
        ->assertJsonPath('error.details.tables', ['U1']);
    Http::assertNothingSent();
});

it('refuses empty, unknown or too many tables', function () {
    denahMockFeed();
    Http::fake();
    $token = denahPilihToken();

    denahPilihPost($token, [])->assertStatus(422);
    denahPilihPost($token, ['ZZ99'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_tables');
    denahPilihPost($token, ['A1', 'A2', 'A3', 'A4', 'A5', 'A6', 'A7', 'A8', 'A9'])->assertStatus(422);
    Http::assertNothingSent();
});

it('refuses view-only, expired and tampered links', function () {
    denahMockFeed();
    Http::fake();
    $plain = DenahLink::mint(DENAH_TEST_DATE, '19:00', time())['token'];

    denahPilihPost($plain, ['U2'])->assertStatus(403)->assertJsonPath('error.code', 'not_pickable');
    denahPilihPost(denahPilihToken(401, -DenahLink::TTL_SECONDS - 5), ['U2'])->assertStatus(410);
    denahPilihPost(denahPilihToken().'x', ['U2'])->assertStatus(403);
    Http::assertNothingSent();
});

it('says so when picking is not configured or the relay fails', function () {
    denahMockFeed();
    config(['denah.pilih_secret' => '']);
    denahPilihPost(denahPilihToken(), ['U2'])->assertStatus(503)->assertJsonPath('error.code', 'not_configured');

    config(['denah.pilih_secret' => 'rahasia-uji']);
    Http::fake(['n8n.example.test/*' => Http::response('down', 500)]);
    denahPilihPost(denahPilihToken(), ['U2'])->assertStatus(502)->assertJsonPath('error.code', 'relay_failed');
});

it('lets a link send one choice only, then points back to WhatsApp', function () {
    denahMockFeed();
    config(['denah.wa_number' => '+62 856-5839-2519']);
    Http::fake(['n8n.example.test/*' => Http::response(['ok' => true])]);
    $token = denahPilihToken();

    $this->getJson('/api/v1/automation/denah-data?t='.$token)->assertOk()->assertJsonPath('data.wa', '6285658392519');
    denahPilihPost($token, ['U2'])->assertOk()->assertJsonPath('data.wa', '6285658392519');

    denahPilihPost($token, ['U3'])->assertStatus(410)->assertJsonPath('error.code', 'used')->assertJsonPath('error.details.wa', '6285658392519');
    $this->getJson('/api/v1/automation/denah-data?t='.$token)->assertStatus(410)->assertJsonPath('error.code', 'used');
    Http::assertSentCount(1);

    // A new link (the bot's answer to "ganti meja") works again.
    denahPilihPost(denahPilihToken(401, 1), ['U3'])->assertOk();
});

it('keeps a table taken until its seat-until time, and frees it once the guest has left', function () {
    test()->mock(ReservasiHarian::class, function ($m) {
        $m->shouldReceive('daily')->andReturn(['rows' => [
            ['time' => '16:00', 'timeEnd' => '21:00', 'tables' => '5'],
            ['time' => '16:00', 'timeEnd' => '21:00', 'tables' => '6', 'leftAt' => 1796000000000],
            ['time' => '16:00', 'tables' => '7'],
            ['time' => '20:00', 'timeEnd' => '00:30', 'tables' => '8'],
        ]]);
    });
    $booked = app(DenahMap::class)->bookedFor(DENAH_TEST_DATE, '20:00');

    expect($booked)->toHaveKey('5')      // seated until 21:00, past the 180-min buffer
        ->not->toHaveKey('6')            // marked as left
        ->not->toHaveKey('7')            // no timeEnd: old 180-min rule (16:00 vs 20:00 = 240)
        ->toHaveKey('8');                // starts 20:00, overnight timeEnd
});
