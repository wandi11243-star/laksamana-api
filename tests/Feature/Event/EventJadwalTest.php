<?php

use App\Modules\Event\Services\EventJadwal;
use App\Modules\Event\Services\EventSchema;
use App\Support\Modules;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/helpers.php';

/* u-andry holds module `event`; u-lusi does not. */

beforeEach(function () {
    config(['laksamana.modules.event.data_dir' => storage_path('framework/testing/event-db')]);
});

const JDW_BATCH = '/api/v1/event/schedules/batch';
const JDW_SETTING = '/api/v1/event/settings/jamTalent';

/** A schedule record; `$t` keeps rows of different tests apart. */
function jdwRow(string $talent, string $start, string $end, array $extra = []): array
{
    return array_merge(['talent_id' => $talent, 'date' => '2031-08-02', 'start_time' => $start, 'end_time' => $end,
        'status' => 'Scheduled', 'source' => 'roster', 'performance_type' => 'Band'], $extra);
}

function jdwUniq(): string
{
    return 'tl_'.substr(bin2hex(random_bytes(4)), 0, 8);
}

/** Send a RAW JSON body (so `{}` stays an object) with the event user's token and an optional If-Match. */
function jdwRaw(string $method, string $uri, string $json, ?string $ifMatch = null): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.loginAs(officeUser('u-andry'))];
    if ($ifMatch !== null) {
        $server['HTTP_IF_MATCH'] = $ifMatch;
    }

    return test()->call($method, $uri, [], [], [], $server, $json);
}

function jdwCount(string $talent): int
{
    return (int) Modules::db('event')->selectOne(evSql('SELECT COUNT(*) c FROM schedules WHERE talent_id = ?'), [$talent])->c;
}

function jdwBatch(array $body): TestResponse
{
    return test()->withToken(loginAs(officeUser('u-andry')))->postJson(JDW_BATCH, $body);
}

// ───────────────────────────── access ──

it('requires login and the event module on both endpoints', function () {
    $this->postJson(JDW_BATCH, ['create' => []])->assertStatus(401);
    $this->getJson(JDW_SETTING)->assertStatus(401);
    $token = loginAs(officeUser('u-lusi'));
    $this->withToken($token)->postJson(JDW_BATCH, ['create' => [jdwRow('x', '19:00', '20:00')]])
        ->assertStatus(403)->assertJsonPath('error.code', 'module_not_granted');
    $this->flushHeaders();
    $this->withToken($token)->getJson(JDW_SETTING)->assertStatus(403)->assertJsonPath('error.code', 'module_not_granted');
});

// ───────────────────────────── jamTalent ──

it('serves the jamTalent default as two JSON objects and keeps it out of /state, /settings and getAll', function () {
    $token = loginAs(officeUser('u-andry'));
    $res = $this->withToken($token)->getJson(JDW_SETTING)->assertOk();
    expect($res->getContent())->toContain('"data":{"kategori":{},"talent":{}}')
        ->and($res->json('meta.version'))->toBeString();

    $s = $this->withToken($token)->getJson('/api/v1/event/settings')->assertOk();
    expect(array_keys($s->json('data')))->toBe(array_keys(EventSchema::SETTINGS))
        ->and($s->json('meta.versions'))->not->toHaveKey('jamTalent');
    $this->withToken($token)->getJson('/api/v1/event/state')->assertOk();
    expect($this->withToken($token)->getJson('/api/v1/event/state')->json('data'))->not->toHaveKey('jamTalent');
    expect(array_keys($this->get('/event-api-mysql/api.php')->assertOk()->json('data')))->not->toContain('jamTalent');
});

it('round-trips an empty jamTalent as objects and the GET version is the version a following PUT checks', function () {
    $v0 = $this->withToken(loginAs(officeUser('u-andry')))->getJson(JDW_SETTING)->json('meta.version');
    $this->flushHeaders();

    $put = jdwRaw('PUT', JDW_SETTING, '{"value":{"kategori":{},"talent":{}}}', $v0)->assertOk();
    expect($put->getContent())->toContain('"data":{"kategori":{},"talent":{}}');
    $raw = Modules::db('event')->selectOne(evSql("SELECT v FROM settings WHERE k = 'jamTalent'"))->v;
    expect($raw)->toBe('{"kategori":{},"talent":{}}');

    $get = jdwRaw('GET', JDW_SETTING, '')->assertOk();
    expect($get->json('meta.version'))->toBe($put->json('meta.version'))->and($get->json('meta.version'))->toBe($v0);
    $this->flushHeaders();
    // the version just read is accepted by the next PUT (no 409)
    jdwRaw('PUT', JDW_SETTING, '{"value":{"kategori":{},"talent":{}}}', $get->json('meta.version'))->assertOk();
});

it('stores a valid jamTalent, normalises hari and answers 409/428 like the other settings', function () {
    $v0 = $this->withToken(loginAs(officeUser('u-andry')))->getJson(JDW_SETTING)->json('meta.version');
    $this->flushHeaders();
    $doc = '{"value":{"kategori":{"Band":[{"id":"b1","nama":"Utama","mulai":"19:45","selesai":"22:30","hari":[4,2,4],"bawaan":true}],"DJ":[]},'
        .'"talent":{"7":{"mulai":"20:00","selesai":"22:00"}}}}';

    jdwRaw('PUT', JDW_SETTING, $doc)->assertStatus(428)->assertJsonPath('error.code', 'version_required');
    $this->flushHeaders();
    jdwRaw('PUT', JDW_SETTING, $doc, 'nope')->assertStatus(409)->assertJsonPath('error.code', 'version_conflict');
    $this->flushHeaders();
    $ok = jdwRaw('PUT', JDW_SETTING, $doc, $v0)->assertOk();
    expect($ok->json('data.kategori.Band.0.hari'))->toBe([2, 4])
        ->and($ok->json('data.kategori.DJ'))->toBe([])
        ->and($ok->json('data.talent.7.mulai'))->toBe('20:00')
        ->and($ok->json('meta.version'))->not->toBe($v0);
    // a numeric talent id must stay a JSON object key, not turn the map into a list
    expect($ok->getContent())->toContain('"talent":{"7":{');
    $this->flushHeaders();
    expect(jdwRaw('GET', JDW_SETTING, '')->json('meta.version'))->toBe($ok->json('meta.version'));
});

it('refuses a malformed jamTalent with 422 validation_failed', function (string $value) {
    $v0 = $this->withToken(loginAs(officeUser('u-andry')))->getJson(JDW_SETTING)->json('meta.version');
    $this->flushHeaders();
    jdwRaw('PUT', JDW_SETTING, '{"value":'.$value.'}', $v0)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
})->with([
    'bad time' => ['{"kategori":{"Band":[{"id":"b","nama":"A","mulai":"7pm","selesai":"22:30","hari":[],"bawaan":true}]},"talent":{}}'],
    'mulai after selesai' => ['{"kategori":{"Band":[{"id":"b","nama":"A","mulai":"22:30","selesai":"19:45","hari":[],"bawaan":true}]},"talent":{}}'],
    'mulai equals selesai' => ['{"kategori":{},"talent":{"t1":{"mulai":"20:00","selesai":"20:00"}}}'],
    '24:00' => ['{"kategori":{},"talent":{"t1":{"mulai":"20:00","selesai":"24:00"}}}'],
    'hari 7' => ['{"kategori":{"Band":[{"id":"b","nama":"A","mulai":"19:00","selesai":"20:00","hari":[7],"bawaan":false}]},"talent":{}}'],
    'hari string' => ['{"kategori":{"Band":[{"id":"b","nama":"A","mulai":"19:00","selesai":"20:00","hari":["1"],"bawaan":false}]},"talent":{}}'],
    'bawaan not bool' => ['{"kategori":{"Band":[{"id":"b","nama":"A","mulai":"19:00","selesai":"20:00","hari":[],"bawaan":1}]},"talent":{}}'],
    'duplicate slot id' => ['{"kategori":{"Band":[{"id":"b","nama":"A","mulai":"19:00","selesai":"20:00","hari":[],"bawaan":true},{"id":"b","nama":"B","mulai":"20:00","selesai":"21:00","hari":[],"bawaan":false}]},"talent":{}}'],
    'kategori is a list' => ['{"kategori":[1],"talent":{}}'],
    'slots not a list' => ['{"kategori":{"Band":{"id":"b"}},"talent":{}}'],
    'talent missing selesai' => ['{"kategori":{},"talent":{"t1":{"mulai":"20:00"}}}'],
    'value is a list' => ['[1,2]'],
]);

it('keeps jamTalent when the old app saves its state through saveAll', function () {
    $v0 = $this->withToken(loginAs(officeUser('u-andry')))->getJson(JDW_SETTING)->json('meta.version');
    $this->flushHeaders();
    $doc = '{"value":{"kategori":{"Band":[]},"talent":{}}}';
    $v1 = jdwRaw('PUT', JDW_SETTING, $doc, $v0)->assertOk()->json('meta.version');
    $this->call('POST', '/event-api-mysql/api.php', [], [], [], ['CONTENT_TYPE' => 'text/plain'],
        json_encode(['action' => 'saveAll', 'data' => ['role' => 'Director', 'entertainmentRules' => [], 'layoutTemplates' => []]]))->assertOk();
    $this->flushHeaders();
    expect(jdwRaw('GET', JDW_SETTING, '')->json('meta.version'))->toBe($v1);
});

// ───────────────────────────── batch: success ──

it('creates, updates and deletes in one request and reports records, deleted ids and versions', function () {
    $t = jdwUniq();
    $seed = $this->withToken(loginAs(officeUser('u-andry')))->postJson('/api/v1/event/schedules', jdwRow($t, '19:00', '20:00', ['id' => 'jdw_upd_'.$t]))->assertCreated();
    $seed2 = $this->withToken(loginAs(officeUser('u-andry')))->postJson('/api/v1/event/schedules', jdwRow($t, '21:00', '22:00', ['id' => 'jdw_del_'.$t]))->assertCreated();

    $res = jdwBatch([
        'create' => [jdwRow($t, '23:00', '23:59', ['notes' => '', 'id' => 'jdw_new_'.$t]), jdwRow($t, '08:00', '09:00', ['date' => '2031-08-03'])],
        'update' => [['id' => 'jdw_upd_'.$t, 'version' => $seed->json('meta.version'), 'fields' => ['fee' => 150000, 'performance_type' => 'DJ']]],
        'delete' => [['id' => 'jdw_del_'.$t, 'version' => $seed2->json('meta.version')]],
    ])->assertOk();

    expect($res->json('data.created'))->toHaveCount(2)
        ->and($res->json('data.created.0.id'))->toBe('jdw_new_'.$t)
        ->and($res->json('data.created.0.notes'))->toBe('')                 // no empty-string-to-null
        ->and($res->json('data.created.1.id'))->toMatch('/^id[0-9a-z]{7}$/')
        ->and($res->json('data.created.0.createdAt'))->toBeInt()
        ->and($res->json('data.updated.0.fee'))->toBe(150000)
        ->and($res->json('data.updated.0.start_time'))->toBe('19:00')        // merged like PATCH
        ->and($res->json('data.updated.0.createdAt'))->toBe($seed->json('data.createdAt'))
        ->and($res->json('data.deleted'))->toBe(['jdw_del_'.$t])
        ->and($res->json('meta.versions.jdw_upd_'.$t))->toBeGreaterThan($seed->json('meta.version'))
        ->and($res->json('meta.versions.jdw_new_'.$t))->toBe($res->json('data.created.0.updatedAt'));
    expect(jdwCount($t))->toBe(3);

    $this->flushHeaders();
    // the version in meta.versions is the one the next write checks
    jdwBatch(['delete' => [['id' => 'jdw_new_'.$t, 'version' => $res->json('meta.versions.jdw_new_'.$t)]]])->assertOk()
        ->assertJsonPath('data.deleted', ['jdw_new_'.$t]);
});

it('does not touch an old odd row on update unless the time keys change', function () {
    $t = jdwUniq();
    // legacy rows may hold anything: no validation on the single-record create
    $odd = $this->withToken(loginAs(officeUser('u-andry')))->postJson('/api/v1/event/schedules',
        ['id' => 'jdw_odd_'.$t, 'talent_id' => $t, 'date' => '2031-08-02', 'start_time' => '22:00', 'end_time' => '21:00', 'status' => 'Scheduled'])->assertCreated();

    jdwBatch(['update' => [['id' => 'jdw_odd_'.$t, 'version' => $odd->json('meta.version'), 'fields' => ['fee' => 5, 'notes' => 'x']]]])
        ->assertOk()->assertJsonPath('data.updated.0.notes', 'x');
});

// ───────────────────────────── batch: validation ──

it('refuses an empty request and more than 300 operations', function () {
    jdwBatch([])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    $this->flushHeaders();
    jdwBatch(['create' => []])->assertStatus(422);
    $this->flushHeaders();
    $rows = array_fill(0, 301, jdwRow('x', '19:00', '20:00'));
    jdwBatch(['create' => $rows])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
});

it('accepts exactly 300 operations', function () {
    $t = jdwUniq();
    $rows = [];
    for ($i = 0; $i < 300; $i++) {
        $rows[] = jdwRow($t, '10:00', '11:00', ['date' => gmdate('Y-m-d', strtotime('2032-01-01 +'.$i.' days'))]);
    }
    jdwBatch(['create' => $rows])->assertOk();
    expect(jdwCount($t))->toBe(300);
});

it('lists every invalid row with its index, operation and reason, and saves nothing', function () {
    $t = jdwUniq();
    $res = jdwBatch(['create' => [
        jdwRow($t, '19:00', '20:00'),
        jdwRow($t, '20:00', '19:00'),            // start >= end
        jdwRow($t, '7pm', '20:00'),              // not HH:MM
        jdwRow($t, '19:00', '24:00'),            // 24:00 is not a time
        array_merge(jdwRow($t, '19:00', '20:00'), ['date' => '2031-02-30']),
        array_merge(jdwRow($t, '19:00', '20:00'), ['date' => '2031-8-2']),
        array_merge(jdwRow('', '19:00', '20:00')),
        array_merge(jdwRow($t, '19:00', '20:00'), ['talent_id' => 5]),
    ]])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    $baris = $res->json('error.details.baris');
    expect(collect($baris)->pluck('index')->all())->toBe([1, 2, 3, 4, 5, 6, 7])
        ->and(collect($baris)->pluck('operation')->unique()->all())->toBe(['create'])
        ->and($baris[0]['reason'])->toBeString();
    expect(jdwCount($t))->toBe(0);
});

it('rejects a bad update row but lets the same key stay on the stored row when it is not sent', function () {
    $t = jdwUniq();
    $a = $this->withToken(loginAs(officeUser('u-andry')))->postJson('/api/v1/event/schedules', jdwRow($t, '19:00', '20:00', ['id' => 'jdw_a_'.$t]))->assertCreated();
    $v = $a->json('meta.version');
    $this->flushHeaders();

    jdwBatch(['update' => [['id' => 'jdw_a_'.$t, 'version' => $v, 'fields' => ['end_time' => '18:00']]]])
        ->assertStatus(422)->assertJsonPath('error.details.baris.0.index', 0)->assertJsonPath('error.details.baris.0.operation', 'update');
    $this->flushHeaders();
    jdwBatch(['update' => [['id' => 'jdw_a_'.$t, 'version' => $v, 'fields' => ['date' => '31-08-2031']]]])->assertStatus(422);
    $this->flushHeaders();
    jdwBatch(['update' => [['id' => 'jdw_a_'.$t, 'version' => $v, 'fields' => ['id' => 'other']]]])->assertStatus(422);
    $this->flushHeaders();
    jdwBatch(['update' => [['id' => 'jdw_a_'.$t, 'fields' => ['fee' => 1]]]])->assertStatus(422);
    $this->flushHeaders();
    // nothing above was written: the version did not move
    expect($this->withToken(loginAs(officeUser('u-andry')))->getJson('/api/v1/event/schedules/jdw_a_'.$t)->json('meta.version'))->toBe($v);
});

it('rejects a duplicate id inside one request', function () {
    $t = jdwUniq();
    $a = $this->withToken(loginAs(officeUser('u-andry')))->postJson('/api/v1/event/schedules', jdwRow($t, '19:00', '20:00', ['id' => 'jdw_d_'.$t]))->assertCreated();
    $v = $a->json('meta.version');
    $this->flushHeaders();

    jdwBatch(['update' => [['id' => 'jdw_d_'.$t, 'version' => $v, 'fields' => ['fee' => 1]]],
        'delete' => [['id' => 'jdw_d_'.$t, 'version' => $v]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    $this->flushHeaders();
    jdwBatch(['create' => [jdwRow($t, '08:00', '09:00', ['id' => 'jdw_same']), jdwRow($t, '10:00', '11:00', ['id' => 'jdw_same'])]])
        ->assertStatus(422);
    expect(jdwCount($t))->toBe(1);
});

// ───────────────────────────── batch: 404, versions, atomicity ──

it('answers 404 not_found for an unknown id in update or delete and rolls back the creates', function () {
    $t = jdwUniq();
    jdwBatch(['create' => [jdwRow($t, '19:00', '20:00')], 'update' => [['id' => 'jdw_nope', 'version' => 1, 'fields' => ['fee' => 1]]]])
        ->assertStatus(404)->assertJsonPath('error.code', 'not_found')->assertJsonPath('error.details.id', 'jdw_nope');
    $this->flushHeaders();
    jdwBatch(['create' => [jdwRow($t, '19:00', '20:00')], 'delete' => [['id' => 'jdw_nope', 'version' => 1]]])
        ->assertStatus(404)->assertJsonPath('error.code', 'not_found');
    expect(jdwCount($t))->toBe(0);
});

it('answers 409 version_conflict with the live record and id, and nothing is saved', function () {
    $t = jdwUniq();
    $a = $this->withToken(loginAs(officeUser('u-andry')))->postJson('/api/v1/event/schedules', jdwRow($t, '19:00', '20:00', ['id' => 'jdw_s_'.$t]))->assertCreated();
    $b = $this->withToken(loginAs(officeUser('u-andry')))->postJson('/api/v1/event/schedules', jdwRow($t, '21:00', '22:00', ['id' => 'jdw_s2_'.$t]))->assertCreated();
    $this->flushHeaders();

    $res = jdwBatch([
        'create' => [jdwRow($t, '23:00', '23:59')],
        'update' => [['id' => 'jdw_s_'.$t, 'version' => $a->json('meta.version'), 'fields' => ['fee' => 9]]],
        'delete' => [['id' => 'jdw_s2_'.$t, 'version' => $b->json('meta.version') - 1]],
    ])->assertStatus(409)->assertJsonPath('error.code', 'version_conflict');
    expect($res->json('error.details.id'))->toBe('jdw_s2_'.$t)
        ->and($res->json('error.details.current.id'))->toBe('jdw_s2_'.$t)
        ->and(jdwCount($t))->toBe(2);
    // the update before the failing delete was rolled back too
    $this->flushHeaders();
    $cur = $this->withToken(loginAs(officeUser('u-andry')))->getJson('/api/v1/event/schedules/jdw_s_'.$t);
    expect($cur->json('meta.version'))->toBe($a->json('meta.version'))->and($cur->json('data.fee'))->toBeNull();
});

it('answers 409 already_exists when a created id is taken', function () {
    $t = jdwUniq();
    $this->withToken(loginAs(officeUser('u-andry')))->postJson('/api/v1/event/schedules', jdwRow($t, '19:00', '20:00', ['id' => 'jdw_x_'.$t]))->assertCreated();
    $this->flushHeaders();
    jdwBatch(['create' => [jdwRow($t, '21:00', '22:00'), jdwRow($t, '23:00', '23:59', ['id' => 'jdw_x_'.$t])]])
        ->assertStatus(409)->assertJsonPath('error.code', 'already_exists');
    expect(jdwCount($t))->toBe(1);
});

// ───────────────────────────── batch: double booking ──

it('refuses a created row that overlaps a stored row, naming both, and rolls everything back', function () {
    $t = jdwUniq();
    $this->withToken(loginAs(officeUser('u-andry')))->postJson('/api/v1/event/schedules', jdwRow($t, '19:45', '22:30', ['id' => 'jdw_db_'.$t]))->assertCreated();
    // the column may hold HH:MM:SS: only the first 5 characters count
    Modules::db('event')->update(evSql("UPDATE schedules SET start_time = '19:45:00', end_time = '22:30:00' WHERE id = ?"), ['jdw_db_'.$t]);
    $this->flushHeaders();

    $res = jdwBatch(['create' => [
        jdwRow($t, '10:00', '11:00', ['date' => '2031-08-09']),                 // fine, other date
        jdwRow($t, '22:00', '23:00', ['id' => 'jdw_clash_'.$t]),                // 22:00 < 22:30
    ]])->assertStatus(409)->assertJsonPath('error.code', 'jadwal_bentrok');

    expect($res->json('error.details.bentrok'))->toBe([[
        'id' => 'jdw_clash_'.$t, 'talent_id' => $t, 'date' => '2031-08-02', 'start_time' => '22:00', 'end_time' => '23:00',
        'dengan' => ['id' => 'jdw_db_'.$t, 'start_time' => '19:45', 'end_time' => '22:30'],
    ]]);
    expect(jdwCount($t))->toBe(1);
});

it('refuses two rows of the same request that overlap each other (reported once)', function () {
    $t = jdwUniq();
    $res = jdwBatch(['create' => [jdwRow($t, '19:00', '21:00', ['id' => 'jdw_p_'.$t]), jdwRow($t, '20:59', '23:00', ['id' => 'jdw_q_'.$t])]])
        ->assertStatus(409)->assertJsonPath('error.code', 'jadwal_bentrok');
    expect($res->json('error.details.bentrok'))->toHaveCount(1)
        ->and($res->json('error.details.bentrok.0.dengan.id'))->not->toBeNull()
        ->and(jdwCount($t))->toBe(0);
});

it('lets back-to-back rows, other dates, other talents and Cancelled rows coexist', function () {
    $t = jdwUniq();
    $this->withToken(loginAs(officeUser('u-andry')))->postJson('/api/v1/event/schedules',
        jdwRow($t, '19:00', '21:00', ['id' => 'jdw_c_'.$t, 'status' => 'Cancelled']))->assertCreated();
    $this->flushHeaders();

    jdwBatch(['create' => [
        jdwRow($t, '19:00', '20:00'),                                   // same slot as the Cancelled row
        jdwRow($t, '20:00', '21:00'),                                   // starts when the previous ends
        jdwRow($t, '19:00', '20:00', ['date' => '2031-08-03']),
        jdwRow(jdwUniq(), '19:00', '20:00'),
        jdwRow($t, '19:30', '20:30', ['status' => 'Cancelled']),        // a new Cancelled row is not checked
    ]])->assertOk();
    expect(jdwCount($t))->toBe(5);
});

it('checks an update only when talent, date, time or status changes, and frees a slot deleted in the same request', function () {
    $t = jdwUniq();
    $mk = fn (string $id, string $s, string $e, array $x = []) => $this->withToken(loginAs(officeUser('u-andry')))
        ->postJson('/api/v1/event/schedules', jdwRow($t, $s, $e, ['id' => $id.$t] + $x))->assertCreated()->json('meta.version');
    $va = $mk('jdw_a_', '19:00', '20:00');
    $vb = $mk('jdw_b_', '19:30', '20:30', ['status' => 'Cancelled']);   // overlaps A but is Cancelled
    $this->flushHeaders();

    // an unrelated field on A is fine
    jdwBatch(['update' => [['id' => 'jdw_a_'.$t, 'version' => $va, 'fields' => ['fee' => 7]]]])->assertOk();
    $this->flushHeaders();
    // un-cancelling B makes it clash with A
    $res = jdwBatch(['update' => [['id' => 'jdw_b_'.$t, 'version' => $vb, 'fields' => ['status' => 'Scheduled']]]])
        ->assertStatus(409)->assertJsonPath('error.code', 'jadwal_bentrok');
    expect($res->json('error.details.bentrok.0.id'))->toBe('jdw_b_'.$t)->and($res->json('error.details.bentrok.0.dengan.id'))->toBe('jdw_a_'.$t);
    $this->flushHeaders();

    // ... unless A is deleted by the same request
    $va2 = $this->withToken(loginAs(officeUser('u-andry')))->getJson('/api/v1/event/schedules/jdw_a_'.$t)->json('meta.version');
    $this->flushHeaders();
    jdwBatch([
        'update' => [['id' => 'jdw_b_'.$t, 'version' => $vb, 'fields' => ['status' => 'Scheduled']]],
        'delete' => [['id' => 'jdw_a_'.$t, 'version' => $va2]],
    ])->assertOk()->assertJsonPath('data.updated.0.status', 'Scheduled');
});

it('detects a clash when an update moves a row onto another date or time', function () {
    $t = jdwUniq();
    $mk = fn (string $id, string $s, string $e, string $d) => $this->withToken(loginAs(officeUser('u-andry')))
        ->postJson('/api/v1/event/schedules', jdwRow($t, $s, $e, ['id' => $id.$t, 'date' => $d]))->assertCreated()->json('meta.version');
    $mk('jdw_a_', '19:00', '20:00', '2031-08-02');
    $vb = $mk('jdw_b_', '19:00', '20:00', '2031-08-03');
    $this->flushHeaders();

    jdwBatch(['update' => [['id' => 'jdw_b_'.$t, 'version' => $vb, 'fields' => ['date' => '2031-08-02']]]])
        ->assertStatus(409)->assertJsonPath('error.code', 'jadwal_bentrok');
    $this->flushHeaders();
    jdwBatch(['update' => [['id' => 'jdw_b_'.$t, 'version' => $vb, 'fields' => ['start_time' => '20:00', 'end_time' => '21:00']]]])->assertOk();
});

// ───────────────────────────── jadwalOff ──

it('stores jadwalOff per date, drops empty days, keeps the last duplicate and checks the version', function () {
    $url = '/api/v1/event/settings/jadwalOff';
    $v0 = $this->withToken(loginAs(officeUser('u-andry')))->getJson($url)->assertOk()->json('meta.version');
    $this->flushHeaders();
    $doc = '{"value":{"2031-08-03":[{"kategori":"DJ","slot":"","alasan":"a"},{"kategori":"DJ","slot":"","alasan":"b"}],'
        .'"2031-08-02":[{"kategori":"Band","slot":"b1"}],"2031-08-04":[]}}';
    $put = jdwRaw('PUT', $url, $doc, $v0)->assertOk();
    expect($put->json('data'))->toBe([
        '2031-08-02' => [['kategori' => 'Band', 'slot' => 'b1', 'alasan' => '']],
        '2031-08-03' => [['kategori' => 'DJ', 'slot' => '', 'alasan' => 'b']],
    ]);
    $this->flushHeaders();
    jdwRaw('PUT', $url, $doc, $v0)->assertStatus(409);
    $this->flushHeaders();
    jdwRaw('PUT', $url, $doc)->assertStatus(428);
    $this->flushHeaders();
    jdwRaw('PUT', $url, '{"value":{"2031-02-30":[{"kategori":"DJ","slot":""}]}}', $put->json('meta.version'))
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
});

test('validateMitra keeps known string fields and requires id + nama', function () {
    $ok = EventJadwal::validateMitra([
        ['id' => 'm1', 'nama' => ' Riau Barber ', 'pic' => 'Andi', 'x' => 'drop'],
    ]);
    expect($ok['errors'])->toBe([])
        ->and($ok['value'][0]['nama'])->toBe('Riau Barber')
        ->and($ok['value'][0])->not->toHaveKey('x');

    $bad = EventJadwal::validateMitra([['id' => 'm1', 'nama' => ''], ['id' => 'm1', 'nama' => 'B']]);
    expect($bad['errors'])->toHaveCount(2);
    expect(EventJadwal::validateMitra(['a' => 1])['errors'])->not->toBe([]);
});
