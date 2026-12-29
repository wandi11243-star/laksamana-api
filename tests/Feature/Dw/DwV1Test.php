<?php

require_once __DIR__.'/helpers.php';

use App\Modules\Dw\Services\DwService;
use App\Support\Modules;
use Illuminate\Support\Facades\Cache;

/*
 * /api/v1/dw — cluster (1): overview & schedule reads, workers, head
 * requests incl. assigning, assignments incl. decisions.
 *
 * ONE login per test: the Sanctum guard memoizes its user for the whole
 * test, so a second login would silently run as the first user.
 * Cross-identity setup goes through DwService directly.
 */

function dwSvc1(): DwService
{
    return app(DwService::class);
}

it('requires login', function () {
    $this->getJson('/api/v1/dw/overview?from=2026-09-01&to=2026-09-30')->assertStatus(401);
});

it('requires the dw module', function () {
    $this->withToken(loginAs(officeUser('u-yuzaalfarel')))->getJson('/api/v1/dw/overview?from=2026-09-01&to=2026-09-30')
        ->assertStatus(403)->assertJsonPath('error.code', 'module_not_granted');
});

it('serves the overview with roles for HRD', function () {
    $r = $this->withToken(loginAs(officeUser('u-rizkiarfan')))
        ->getJson('/api/v1/dw/overview?from=2026-09-01&to=2026-09-30')->assertOk()->json();
    expect($r['data'])->toHaveKeys(['setting', 'pekerja', 'ajuan', 'permintaan', 'peran'])
        ->and($r['data']['peran'])->toMatchArray(['hrd' => 1, 'admin' => 1])
        ->and(collect($r['data']['pekerja'])->firstWhere('id', 'DWmtxzw6fd369'))->toHaveKey('hp');
});

it('serves the overview with head roles', function () {
    $head = $this->withToken(loginAs(officeUser('u-arif')))
        ->getJson('/api/v1/dw/overview?from=2026-09-01&to=2026-09-30')->assertOk()->json();
    expect($head['data']['peran'])->toMatchArray(['hrd' => 0, 'head' => 1, 'divisi' => ['bar']]);
});

it('serves the schedule and validates its dates', function () {
    $token = loginAs(officeUser('u-rizkiarfan'));
    $this->withToken($token)->getJson('/api/v1/dw/schedule?from=2026-09-01&to=2026-09-30')->assertOk()
        ->assertJsonStructure(['data' => ['rows', 'dari', 'sampai']]);
    $this->withToken($token)->getJson('/api/v1/dw/schedule?from=2026-13-01&to=2026-09-30')->assertStatus(422);
});

it('refuses worker writes to non-HRD', function () {
    $this->withToken(loginAs(officeUser('u-arif')))->postJson('/api/v1/dw/workers', ['nama' => 'X', 'hp' => '080000000031'])
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
});

it('runs the worker lifecycle as HRD with filters', function () {
    $hrd = loginAs(officeUser('u-rizkiarfan'));

    $r = $this->withToken($hrd)->postJson('/api/v1/dw/workers', [
        'nama' => 'V Satu', 'hp' => '080000000031', 'divisi' => 'bar', 'posisi' => 'Bar Helper',
    ])->assertCreated()->json();
    $id = $r['data']['id'];
    expect($r['data'])->toMatchArray(['saved' => true, 'baru' => true]);

    $this->withToken($hrd)->getJson('/api/v1/dw/workers/'.$id)->assertOk()->assertJsonPath('data.nama', 'V Satu');
    $this->withToken($hrd)->getJson('/api/v1/dw/workers/DWtidakada')->assertStatus(404);
    expect($this->withToken($hrd)->getJson('/api/v1/dw/workers?q=v satu')->assertOk()->json('data'))->toHaveCount(1);
    expect($this->withToken($hrd)->getJson('/api/v1/dw/workers?divisi=kitchen')->assertOk()->json('data'))
        ->not->toContain($id);

    $this->withToken($hrd)->putJson('/api/v1/dw/workers/'.$id, ['nama' => 'V Satu', 'hp' => '080000000031', 'area' => 'Sleman'])
        ->assertOk()->assertJsonPath('data.baru', false);
    expect(Modules::db('dw')->selectOne(dwSql('SELECT area FROM dw_pekerja WHERE id=?'), [$id])->area)->toBe('Sleman');
    $this->withToken($hrd)->putJson('/api/v1/dw/workers/DWtidakada', ['nama' => 'X', 'hp' => '080000000032'])->assertStatus(404);

    $this->withToken($hrd)->deleteJson('/api/v1/dw/workers/'.$id)->assertOk()->assertJsonPath('data.deleted', true);
});

it('refuses worker deletes to non-HRD', function () {
    $id = dwSvc1()->savePekerja(['nama' => 'V Dua', 'hp' => '080000000033'], officeUser('u-rizkiarfan')['name'])['id'];
    $this->withToken(loginAs(officeUser('u-arif')))->deleteJson('/api/v1/dw/workers/'.$id)->assertStatus(403);
});

it('refuses head requests for other divisions', function () {
    $this->withToken(loginAs(officeUser('u-arif')))->postJson('/api/v1/dw/requests', [
        'divisi' => 'kitchen', 'tgl' => '2031-01-05', 'm' => '18:00', 's' => '23:00', 'jumlah' => 1,
    ])->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
});

it('runs the head request flow: create, read, cancel', function () {
    $bar = loginAs(officeUser('u-arif'));

    $id = $this->withToken($bar)->postJson('/api/v1/dw/requests', [
        'divisi' => 'bar', 'tgl' => '2031-01-05', 'm' => '18:00', 's' => '23:00', 'jumlah' => 2,
    ])->assertCreated()->json('data.row.id');
    expect($id)->toStartWith('PM');

    $this->withToken($bar)->getJson('/api/v1/dw/requests/'.$id)->assertOk()->assertJsonPath('data.divisi', 'bar');
    $this->withToken($bar)->getJson('/api/v1/dw/requests?divisi=bar&status=MENUNGGU')->assertOk()
        ->assertJsonFragment(['id' => $id]);

    // head approving their own request is refused; cancelling is allowed
    $this->withToken($bar)->postJson('/api/v1/dw/requests/'.$id.'/decision', ['status' => 'DISETUJUI'])->assertStatus(403);
    $this->withToken($bar)->postJson('/api/v1/dw/requests/'.$id.'/decision', ['status' => 'BATAL'])->assertOk()
        ->assertJsonPath('data.status', 'BATAL');
});

it('runs the HRD request flow: edit, approve, assign, delete', function () {
    $hrd = loginAs(officeUser('u-rizkiarfan'));
    $id = dwSvc1()->savePermintaan(['divisi' => 'bar', 'tgl' => '2031-01-06', 'm' => '18:00', 's' => '23:00', 'jumlah' => 2],
        officeUser('u-arif')['name'])['row']['id'];

    // HRD re-opens by editing, approves, assigns through v1
    $this->withToken($hrd)->putJson('/api/v1/dw/requests/'.$id, [
        'divisi' => 'bar', 'tgl' => '2031-01-06', 'm' => '18:00', 's' => '23:00', 'jumlah' => 1,
    ])->assertOk()->assertJsonPath('data.row.status', 'MENUNGGU');
    $this->withToken($hrd)->postJson('/api/v1/dw/requests/'.$id.'/decision', ['status' => 'DISETUJUI'])->assertOk();
    $a = $this->withToken($hrd)->postJson('/api/v1/dw/requests/'.$id.'/assign', ['dwIds' => ['DWmtxzw6fd369']])->assertOk()->json();
    expect($a['data'])->toMatchArray(['masuk' => 1, 'tertahan' => [], 'terpenuhi' => 1, 'jumlah' => 1]);

    $this->withToken($hrd)->deleteJson('/api/v1/dw/requests/'.$id)->assertOk()->assertJsonPath('data.deleted', true);
});

it('runs the head assignment flow with overlap as 409', function () {
    $bar = loginAs(officeUser('u-arif'));

    $id = $this->withToken($bar)->postJson('/api/v1/dw/assignments', [
        'dwId' => 'DWmtxzw6fd369', 'tgl' => '2031-02-02', 'm' => '18:00', 's' => '23:00', 'divisi' => 'bar',
    ])->assertCreated()->json('data.row.id');

    // overlapping without timpa is a 409 with the conflict attached
    $this->withToken($bar)->postJson('/api/v1/dw/assignments', [
        'dwId' => 'DWmtxzw6fd369', 'tgl' => '2031-02-02', 'm' => '19:00', 's' => '21:00',
    ])->assertStatus(409)->assertJsonPath('error.code', 'overlap');
});

it('refuses assignment decisions to non-HRD', function () {
    $id = dwSvc1()->saveAjuan(['dwId' => 'DWmtxzw6fd369', 'tgl' => '2031-02-03', 'm' => '18:00', 's' => '23:00'],
        officeUser('u-arif')['name'])['row']['id'];
    $this->withToken(loginAs(officeUser('u-arif')))->postJson('/api/v1/dw/assignments/'.$id.'/decision', ['status' => 'DISETUJUI'])
        ->assertStatus(403);
});

it('runs the HRD assignment flow: decide, filter, bulk, delete', function () {
    $hrd = loginAs(officeUser('u-rizkiarfan'));
    $me = officeUser('u-arif')['name'];
    $id = dwSvc1()->saveAjuan(['dwId' => 'DWmtxzw6fd369', 'tgl' => '2031-02-04', 'm' => '18:00', 's' => '23:00'], $me)['row']['id'];
    $id2 = dwSvc1()->saveAjuan(['dwId' => 'DWmty9fok2781', 'tgl' => '2031-02-04', 'm' => '18:00', 's' => '23:00'], $me)['row']['id'];

    $this->withToken($hrd)->postJson('/api/v1/dw/assignments/'.$id.'/decision', ['status' => 'DISETUJUI', 'nota' => 'v1'])->assertOk();

    $this->withToken($hrd)->getJson('/api/v1/dw/assignments?dwId=DWmtxzw6fd369&from=2031-02-04&to=2031-02-04')->assertOk()
        ->assertJsonFragment(['id' => $id, 'status' => 'DISETUJUI']);

    $this->withToken($hrd)->postJson('/api/v1/dw/assignments/decisions', ['ids' => [$id, $id2], 'status' => 'DITOLAK'])
        ->assertOk()->assertJsonPath('data.jumlah', 2);

    $this->withToken($hrd)->deleteJson('/api/v1/dw/assignments/'.$id2)->assertOk();
    $this->withToken($hrd)->getJson('/api/v1/dw/assignments/'.$id2)->assertStatus(404);
});

it('refuses assignment deletes to non-HRD', function () {
    $id = dwSvc1()->saveAjuan(['dwId' => 'DWmtxzw6fd369', 'tgl' => '2031-02-05', 'm' => '18:00', 's' => '23:00'],
        officeUser('u-arif')['name'])['row']['id'];
    $this->withToken(loginAs(officeUser('u-arif')))->deleteJson('/api/v1/dw/assignments/'.$id)->assertStatus(403);
});

/*
 * Cluster (2): attendance, replacement, settings, payment ticks, admin wipe.
 * ONE login per test (the Sanctum guard memoizes its user for the whole
 * test); cross-identity setup goes through DwService directly.
 */

function dwSetuju1(string $dwId, string $tgl, string $divisi = 'bar'): string
{
    $r = dwSvc1()->saveAjuan(['dwId' => $dwId, 'tgl' => $tgl, 'm' => '18:00', 's' => '23:00', 'divisi' => $divisi],
        officeUser('u-rizkiarfan')['name']);
    dwSvc1()->decideAjuan($r['row']['id'], 'DISETUJUI', '', officeUser('u-rizkiarfan')['name']);

    return $r['row']['id'];
}

it('marks attendance as HRD and reads it back', function () {
    $hrd = loginAs(officeUser('u-rizkiarfan'));
    $id = dwSetuju1('DWmtxzw6fd369', '2031-05-01');

    $this->withToken($hrd)->postJson('/api/v1/dw/assignments/'.$id.'/attendance', ['hadir' => 'TELAT', 'nota' => 'macet'])
        ->assertOk()->assertJsonPath('data.saved', true);
    $this->withToken($hrd)->getJson('/api/v1/dw/assignments/'.$id)->assertOk()
        ->assertJsonPath('data.hadir', 'TELAT')->assertJsonPath('data.hadirNota', 'macet');

    // '' resets to unconfirmed
    $this->withToken($hrd)->postJson('/api/v1/dw/assignments/'.$id.'/attendance', ['hadir' => ''])
        ->assertOk();
    $this->withToken($hrd)->getJson('/api/v1/dw/assignments/'.$id)->assertOk()
        ->assertJsonPath('data.hadir', '');
});

it('refuses attendance for unknown shifts, other divisions and bad values', function () {
    $bar = loginAs(officeUser('u-arif'));
    $this->withToken($bar)->postJson('/api/v1/dw/assignments/AJtidakada/attendance', ['hadir' => 'HADIR'])
        ->assertStatus(404);

    $kitchen = dwSetuju1('DWmtxzw6fd369', '2031-05-02', 'kitchen');
    $this->withToken($bar)->postJson('/api/v1/dw/assignments/'.$kitchen.'/attendance', ['hadir' => 'HADIR'])
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');

    $own = dwSetuju1('DWmtxzw6fd369', '2031-05-03', 'bar');
    // the head of the row division may confirm
    $this->withToken($bar)->postJson('/api/v1/dw/assignments/'.$own.'/attendance', ['hadir' => 'HADIR'])
        ->assertOk();
    $this->withToken($bar)->postJson('/api/v1/dw/assignments/'.$own.'/attendance', ['hadir' => 'HILANG'])
        ->assertStatus(422)->assertJsonPath('error.code', 'rejected');
});

it('refuses attendance on rows that were never approved', function () {
    $hrd = loginAs(officeUser('u-rizkiarfan'));
    $id = dwSvc1()->saveAjuan(['dwId' => 'DWmtxzw6fd369', 'tgl' => '2031-05-04', 'm' => '18:00', 's' => '23:00'],
        officeUser('u-arif')['name'])['row']['id'];
    $this->withToken($hrd)->postJson('/api/v1/dw/assignments/'.$id.'/attendance', ['hadir' => 'HADIR'])
        ->assertStatus(422)->assertJsonPath('error.code', 'rejected');
});

it('replaces the worker through v1, keeping history and the request link', function () {
    $hrd = loginAs(officeUser('u-rizkiarfan'));
    $pm = dwSvc1()->savePermintaan(['divisi' => 'bar', 'tgl' => '2031-05-05', 'm' => '18:00', 's' => '23:00', 'jumlah' => 1],
        officeUser('u-arif')['name'])['row']['id'];
    $aj = dwSvc1()->assignDw($pm, ['DWmtxzw6fd369'], officeUser('u-rizkiarfan')['name'])['ditugaskan'][0]['id'];

    $r = $this->withToken($hrd)->postJson('/api/v1/dw/assignments/'.$aj.'/replace', ['dwBaru' => 'DWmty9fok2781', 'nota' => 'sakit'])
        ->assertOk()->json();
    expect($r['data']['lama'])->toMatchArray(['id' => $aj, 'hadir' => 'ALFA'])
        ->and($r['data']['baru'])->toMatchArray(['dwId' => 'DWmty9fok2781', 'hadir' => 'HADIR', 'status' => 'DISETUJUI', 'permintaanId' => $pm]);
});

it('refuses replacement for unknown shifts, other divisions and clashes', function () {
    $bar = loginAs(officeUser('u-arif'));
    $this->withToken($bar)->postJson('/api/v1/dw/assignments/AJtidakada/replace', ['dwBaru' => 'DWmty9fok2781'])
        ->assertStatus(404);

    $kitchen = dwSetuju1('DWmtxzw6fd369', '2031-05-06', 'kitchen');
    $this->withToken($bar)->postJson('/api/v1/dw/assignments/'.$kitchen.'/replace', ['dwBaru' => 'DWmty9fok2781'])
        ->assertStatus(403);

    $own = dwSetuju1('DWmtxzw6fd369', '2031-05-07', 'bar');
    // same person and overlapping stand-ins stay 422 with the legacy message
    $this->withToken($bar)->postJson('/api/v1/dw/assignments/'.$own.'/replace', ['dwBaru' => 'DWmtxzw6fd369'])
        ->assertStatus(422)->assertJsonPath('error.code', 'rejected');
    dwSetuju1('DWmty9fok2781', '2031-05-07', 'kitchen');
    $this->withToken($bar)->postJson('/api/v1/dw/assignments/'.$own.'/replace', ['dwBaru' => 'DWmty9fok2781'])
        ->assertStatus(422);
});

it('serves settings and lets HRD write them', function () {
    $hrd = loginAs(officeUser('u-rizkiarfan'));
    $v = $this->withToken($hrd)->getJson('/api/v1/dw/settings')->assertOk()
        ->assertJsonStructure(['data' => ['tarif'], 'meta' => ['version']])->json('meta.version');

    $this->withToken($hrd)->putJson("/api/v1/dw/settings?version=$v", ['tarif' => ['Bar Helper' => 7], 'hr' => ['u-rizkiarfan']])
        ->assertOk()->assertJsonPath('data.saved', true);
    $this->withToken($hrd)->getJson('/api/v1/dw/settings')->assertOk()
        ->assertJsonPath('data.tarif.Bar Helper', 7);
});

it('refuses settings writes to non-HRD', function () {
    $this->withToken(loginAs(officeUser('u-arif')))->putJson('/api/v1/dw/settings?version='.dwSvc1()->settingVersion(), ['tarif' => []])
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
});

it('requires the settings version, refuses a stale one and never drops bayarLunas (#303)', function () {
    $hrd = loginAs(officeUser('u-rizkiarfan'));
    $this->withToken($hrd)->putJson('/api/v1/dw/settings', ['tarif' => ['Bar Helper' => 3]])
        ->assertStatus(428)->assertJsonPath('error.code', 'version_required');

    $old = dwSvc1()->settingVersion();
    dwSvc1()->tandaiBayar('2031-05-11', 'BANK::9', true, 'Kasir');   // a tick lands after the tab loaded
    $this->withToken($hrd)->putJson("/api/v1/dw/settings?version=$old", ['tarif' => ['Bar Helper' => 3]])
        ->assertStatus(409)->assertJsonPath('error.code', 'version_conflict');

    // a fresh tab that sends no bayarLunas (or an old copy) keeps the stored ticks
    $this->withToken($hrd)->putJson('/api/v1/dw/settings?version='.dwSvc1()->settingVersion(), ['tarif' => ['Bar Helper' => 3], 'bayarLunas' => []])
        ->assertOk();
    $raw = dwSvc1()->setting(); // decoded keeping objects, as stored
    expect($raw->bayarLunas)->toBeObject()
        ->and(property_exists($raw->bayarLunas, '2031-05-11|BANK::9'))->toBeTrue();

    // unticking the last mark leaves an empty OBJECT, never []
    dwSvc1()->tandaiBayar('2031-05-11', 'BANK::9', false, 'Kasir');
    expect(dwSvc1()->setting()->bayarLunas)->toBeObject();
});

it('keeps hr and akses from the stored value for non-admin HRD over v1', function () {
    // u-arif becomes HRD through the list (still not a module admin)
    dwSvc1()->saveSetting(['tarif' => ['Bar Helper' => 1], 'hr' => ['u-arif'], 'akses' => ['menu' => 'x']],
        officeUser('u-admin')['name'], true);

    $this->withToken(loginAs(officeUser('u-arif')))->putJson('/api/v1/dw/settings?version='.dwSvc1()->settingVersion(), [
        'tarif' => ['Bar Helper' => 2], 'hr' => ['u-nobody'], 'akses' => ['menu' => 'y'],
    ])->assertOk();

    $st = dwSvc1()->setting();
    expect((array) $st->hr)->toBe(['u-arif'])
        ->and((array) $st->akses)->toBe(['menu' => 'x'])
        ->and((array) $st->tarif)->toBe(['Bar Helper' => 2]);
});

it('ticks payment marks as HRD only', function () {
    $hrd = loginAs(officeUser('u-rizkiarfan'));
    $this->withToken($hrd)->postJson('/api/v1/dw/payments/marks', ['senin' => '2031-05-11', 'kunci' => 'BANK::1', 'nyala' => true])
        ->assertOk()->assertJsonPath('data.nyala', 1);
    $this->withToken($hrd)->getJson('/api/v1/dw/settings')->assertOk()
        ->assertJsonPath('data.bayarLunas.2031-05-11|BANK::1.oleh', officeUser('u-rizkiarfan')['name']);
    $this->withToken($hrd)->postJson('/api/v1/dw/payments/marks', ['senin' => '2031-05-11', 'kunci' => 'BANK::1', 'nyala' => false])
        ->assertOk()->assertJsonPath('data.nyala', 0);
});

it('refuses payment ticks to non-HRD', function () {
    $this->withToken(loginAs(officeUser('u-arif')))->postJson('/api/v1/dw/payments/marks', ['senin' => '2031-05-11', 'kunci' => 'BANK::1', 'nyala' => true])
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
});

it('clears the module as admin with the keyword', function () {
    $admin = loginAs(officeUser('u-rizkiarfan'));
    $wid = dwSvc1()->savePekerja(['nama' => 'V Bersih', 'hp' => '080000000061'], officeUser('u-rizkiarfan')['name'])['id'];
    dwSetuju1($wid, '2031-05-12');

    $this->withToken($admin)->postJson('/api/v1/dw/admin/clear', ['konfirmasi' => 'salah'])
        ->assertStatus(422)->assertJsonPath('error.code', 'rejected');

    $this->withToken($admin)->postJson('/api/v1/dw/admin/clear', ['konfirmasi' => 'HAPUS SEMUA'])
        ->assertOk()->assertJsonPath('data.cleared', true)->assertJsonPath('data.ikutPekerja', false);
    $this->withToken($admin)->getJson('/api/v1/dw/workers/'.$wid)->assertOk();
});

it('refuses the admin wipe to non-admins', function () {
    $this->withToken(loginAs(officeUser('u-arif')))->postJson('/api/v1/dw/admin/clear', ['konfirmasi' => 'HAPUS SEMUA'])
        ->assertStatus(403);
});

it('sweeps expired rows at most once across back-to-back reads', function () {
    Cache::forget('dw:sapu');
    $db = Modules::db('dw');
    $sapu = fn (): int => count(array_filter($db->getQueryLog(),
        fn ($q) => str_contains(strtoupper((string) ($q['query'] ?? '')), 'KEDALUWARSA')));
    $db->flushQueryLog();
    $db->enableQueryLog();
    dwSvc1()->readAll('2026-09-01', '2026-09-30');
    expect($sapu())->toBe(2);
    dwSvc1()->readAll('2026-09-01', '2026-09-30');
    expect($sapu())->toBe(2);
    Cache::forget('dw:sapu');
});

it('defaults the overview range to the current month', function () {
    $r = $this->withToken(loginAs(officeUser('u-rizkiarfan')))
        ->getJson('/api/v1/dw/overview')->assertOk()->json();
    $hariIni = gmdate('Y-m-d', time() + 7 * 3600);
    expect($r['meta'])->toMatchArray(['from' => substr($hariIni, 0, 7).'-01', 'to' => $hariIni]);
});

it('pages workers, requests and assignments when asked', function () {
    $hrd = loginAs(officeUser('u-rizkiarfan'));
    foreach (['Halaman Satu', 'Halaman Dua', 'Halaman Tiga'] as $i => $nama) {
        $this->withToken($hrd)->postJson('/api/v1/dw/workers', ['nama' => $nama, 'hp' => '08000000004'.$i, 'divisi' => 'bar', 'posisi' => 'Bar Helper'])->assertCreated();
    }
    $r = $this->withToken($hrd)->getJson('/api/v1/dw/workers?q=halaman&per_page=2')->assertOk();
    expect($r->json('data'))->toHaveCount(2)->and($r->json('meta.total'))->toBe(3);
    $this->withToken($hrd)->getJson('/api/v1/dw/workers?q=halaman&per_page=2&page=2')->assertOk()->assertJsonCount(1, 'data');
    $this->withToken($hrd)->getJson('/api/v1/dw/requests?page=1')->assertOk()->assertJsonStructure(['data', 'meta' => ['total', 'page', 'per_page']]);
    $this->withToken($hrd)->getJson('/api/v1/dw/assignments?page=1&q=halaman')->assertOk()->assertJsonPath('meta.total', 0);
    $this->withToken($hrd)->getJson('/api/v1/dw/workers?per_page=101')->assertStatus(422);
});
