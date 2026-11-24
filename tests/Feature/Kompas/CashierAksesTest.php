<?php

require_once __DIR__.'/helpers.php';

use App\Modules\Kompas\Services\CashierAkses;
use App\Modules\Kompas\Services\CashierAksesConflict;

/* u-wandi is superadmin (admin of cashier); u-adit holds neither cashier nor finance. */

it('cleans the document: known keys only, canonical order, nobody with nothing closed, always an object', function () {
    $svc = app(CashierAkses::class);
    $d = $svc->document();
    expect($d['value'])->toBeObject()->and((array) $d['value'])->toBe([]);

    $saved = $svc->put(['u-1' => ['kasir', 'bogus', 'report', 'akses'], 'u-2' => [], 'u-3' => 'report'], $d['version']);

    expect($saved['value'])->toEqual((object) ['u-1' => ['report', 'kasir']])
        ->and($saved['version'])->not->toBe($d['version']);
});

it('refuses a stale version', function () {
    $svc = app(CashierAkses::class);
    $v = $svc->document()['version'];
    $svc->put(['u-1' => ['report']], $v);

    $svc->put(['u-1' => ['kasir']], $v);
})->throws(CashierAksesConflict::class);

it('v1: a cashier holder reads, the admin writes with If-Match, a stale or missing version is refused', function () {
    $token = loginAs(officeUser('u-wandi'));
    $v = $this->withToken($token)->getJson('/api/v1/kompas/cashier/access')->assertOk()->json('meta.version');

    $this->withToken($token)->putJson('/api/v1/kompas/cashier/access', ['value' => ['u-1' => ['voidb']]])->assertStatus(428);
    $this->withToken($token)->putJson('/api/v1/kompas/cashier/access?version=zzz', ['value' => ['u-1' => ['voidb']]])->assertStatus(409);
    $this->withToken($token)->putJson('/api/v1/kompas/cashier/access', ['nilai' => []], ['If-Match' => '"'.$v.'"'])->assertStatus(422);

    $this->withToken($token)->putJson('/api/v1/kompas/cashier/access', ['value' => ['u-1' => ['voidb', 'report']]], ['If-Match' => '"'.$v.'"'])
        ->assertOk()->assertJsonPath('data.u-1', ['report', 'voidb']);
    $this->withToken($token)->getJson('/api/v1/kompas/cashier/access')->assertOk()->assertJsonPath('data.u-1', ['report', 'voidb']);
});

it('v1: a user without the cashier module can neither read nor write', function () {
    $token = loginAs(officeUser('u-adit'));
    $this->withToken($token)->getJson('/api/v1/kompas/cashier/access')->assertStatus(403);
    $this->withToken($token)->putJson('/api/v1/kompas/cashier/access?version=x', ['value' => []])->assertStatus(403);
});
