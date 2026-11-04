<?php

require_once __DIR__.'/helpers.php';

use App\Modules\Kompas\Services\KompasState;

/*
| Close-day (kas tutup) idempotency + version conflicts, v1 API.
|
| Surface map — there is NO separate Finance close-day endpoint; the close
| flow lives in Kompas and has three write surfaces:
|
|   PUT /api/v1/kompas/reports/{date}   KompasController::putPart (kind=report)
|       Writes one Daily Report, including pay.cash.actual = that day's cash.
|       Its version is the part's CONTENT HASH (If-Match / ?version=):
|       428 without a version, 409 version_conflict on a stale one. Writing
|       identical content twice returns the SAME version, so a repeated close
|       is a no-op, never a double post.
|
|   PUT /api/v1/kompas/rekap           KompasController::putRekap ->
|       KompasState::saveRekap — deposits. Version = the WHOLE blob's
|       updated_at, and it is OPTIONAL: omitted means unchecked (see the
|       last test). Every deposit is capped at that day's remaining cash
|       (cashDay - depositedDay), and a deposit that would move 0 rupiah is
|       refused with 422 "Setoran bernilai nol — tidak ada uang yang
|       berpindah". That refusal is the double-deposit tripwire.
|       reports[day].setor is then RECOMPUTED as (cash - deposited) < 1, so
|       closed/reopened is derived state, not a stored switch.
|
|   PUT /api/v1/kompas/state           KompasController::putState — whole
|       blob, version REQUIRED (428/409); that pair is already covered by
|       KompasTest, so it is not repeated here.
|
| Assertions below pin CURRENT behavior (characterization), not wishes. Dates
| are synthetic so the seeded blob can never decide the outcome.
*/

it('v1: closing the same day twice with its fresh part version changes nothing', function () {
    $token = loginAs(officeUser('u-novi'));
    $day = '2027-02-10';

    $part = $this->withToken($token)->getJson('/api/v1/kompas/reports/'.$day)->assertOk();
    expect($part->json('data'))->toBeNull();
    $closed = ['pay' => ['cash' => ['actual' => 750000]], 'setor' => false];

    $first = $this->withToken($token)
        ->putJson('/api/v1/kompas/reports/'.$day.'?version='.$part->json('meta.version'), ['value' => $closed])
        ->assertOk()->assertJsonPath('data.pay.cash.actual', 750000);
    $firstVersion = (string) $first->json('meta.version');
    expect($firstVersion)->not->toBe((string) $part->json('meta.version'));

    // Same content, fresh version: accepted, same part version back, cash unchanged.
    $second = $this->withToken($token)
        ->putJson('/api/v1/kompas/reports/'.$day.'?version='.$firstVersion, ['value' => $closed])
        ->assertOk();
    expect((string) $second->json('meta.version'))->toBe($firstVersion)
        ->and(KompasState::cashDay(kpBlob(), $day))->toBe(750000);

    // A stale version is refused and never overwrites the closed day.
    $this->withToken($token)
        ->putJson('/api/v1/kompas/reports/'.$day.'?version='.(string) $part->json('meta.version'),
            ['value' => ['pay' => ['cash' => ['actual' => 1]]]])
        ->assertStatus(409)->assertJsonPath('error.code', 'version_conflict');
    expect(KompasState::cashDay(kpBlob(), $day))->toBe(750000);
});

it('v1: a deposit is capped at the remaining cash and a closed day refuses another one', function () {
    $token = loginAs(officeUser('u-novi'));
    $day = '2027-02-11';

    $part = $this->withToken($token)->getJson('/api/v1/kompas/reports/'.$day)->assertOk();
    $this->withToken($token)
        ->putJson('/api/v1/kompas/reports/'.$day.'?version='.$part->json('meta.version'),
            ['value' => ['pay' => ['cash' => ['actual' => 500000]], 'setor' => false]])
        ->assertOk();

    $deposit = fn (int $amount) => $this->withToken($token)
        ->putJson('/api/v1/kompas/rekap?version='.kpTs(), [
            'hari' => [],
            'setoran' => ['tambah' => [[
                'tgl' => '2027-02-12',
                'tujuan' => 'Bank BRI',
                'catatan' => 'setoran pagi',
                'hari' => [$day],
                'jumlah' => [$day => $amount],
            ]]],
        ]);

    // Partial deposit: accepted as asked, the day stays open.
    $deposit(200000)->assertOk()->assertJsonPath('data.saved', true);
    $blob = kpBlob();
    expect(KompasState::depositedDay($blob, $day))->toBe(200000)
        ->and($blob['reports'][$day]['setor'])->toBeFalse();

    // Over-asking is CLAMPED to the 300k still in the drawer, never over-posted.
    $capped = $deposit(999999)->assertOk()->json('data.setoran');
    $last = collect($capped)->last();
    expect($last['jumlah'][$day])->toBe(300000)->and($last['nominal'])->toBe(300000);
    $blob = kpBlob();
    expect(KompasState::depositedDay($blob, $day))->toBe(500000)
        ->and($blob['reports'][$day]['setor'])->toBeTrue();
    $rows = count($blob['rekap_setoran']);

    // The day is closed: another deposit would move 0 rupiah, so it is refused
    // and nothing is written — this is the double-close tripwire.
    $deposit(200000)->assertStatus(422)->assertJsonPath('error.code', 'invalid_request')
        ->assertJsonPath('error.message', 'Setoran bernilai nol — tidak ada uang yang berpindah');
    $blob = kpBlob();
    expect(KompasState::cashDay($blob, $day))->toBe(500000)
        ->and(KompasState::depositedDay($blob, $day))->toBe(500000)
        ->and($blob['reports'][$day]['setor'])->toBeTrue()
        ->and(count($blob['rekap_setoran']))->toBe($rows);
});

it('v1: reopening a closed day and closing it again stays balanced', function () {
    $token = loginAs(officeUser('u-novi'));
    $day = '2027-02-14';

    $part = $this->withToken($token)->getJson('/api/v1/kompas/reports/'.$day)->assertOk();
    $this->withToken($token)
        ->putJson('/api/v1/kompas/reports/'.$day.'?version='.$part->json('meta.version'),
            ['value' => ['pay' => ['cash' => ['actual' => 400000]], 'setor' => false]])
        ->assertOk();

    $deposit = fn (int $amount) => $this->withToken($token)
        ->putJson('/api/v1/kompas/rekap?version='.kpTs(), [
            'hari' => [],
            'setoran' => ['tambah' => [[
                'tgl' => '2027-02-15',
                'tujuan' => 'Bank BRI',
                'catatan' => 'setoran pagi',
                'hari' => [$day],
                'jumlah' => [$day => $amount],
            ]]],
        ]);

    // Close: deposit exactly the day's cash.
    $deposit(400000)->assertOk();
    $blob = kpBlob();
    $rowId = (string) collect($blob['rekap_setoran'])->last()['id'];
    expect($blob['reports'][$day]['setor'])->toBeTrue()
        ->and(KompasState::depositedDay($blob, $day))->toBe(400000);

    // Reopen: delete the deposit row — the day becomes unpaid again, cash untouched.
    $this->withToken($token)
        ->putJson('/api/v1/kompas/rekap?version='.kpTs(), ['hari' => [], 'setoran' => ['hapus' => [$rowId]]])
        ->assertOk()->assertJsonPath('data.saved', true);
    $blob = kpBlob();
    expect($blob['reports'][$day]['setor'])->toBeFalse()
        ->and(KompasState::depositedDay($blob, $day))->toBe(0)
        ->and(KompasState::cashDay($blob, $day))->toBe(400000);

    // Close again: one fresh deposit, no expired rows left behind.
    $deposit(400000)->assertOk();
    $blob = kpBlob();
    $rowsForDay = array_filter($blob['rekap_setoran'], fn ($r) => in_array($day, $r['hari'] ?? [], true));
    expect($blob['reports'][$day]['setor'])->toBeTrue()
        ->and(KompasState::depositedDay($blob, $day))->toBe(400000)
        ->and(count($rowsForDay))->toBe(1);
});

it('v1: rekap without any version is still accepted (documented last-writer-wins)', function () {
    $token = loginAs(officeUser('u-novi'));

    $res = $this->withToken($token)
        ->putJson('/api/v1/kompas/rekap', ['hari' => ['2027-02-16' => ['setor' => true]]])
        ->assertOk()->assertJsonPath('data.saved', true);

    // TODO(plan 009-followup): narrow writes (rekap/targets) make the whole-blob
    // version OPTIONAL, so a caller that never sends ?version= wins over a
    // concurrent edit without noticing. Pinned as today's contract; tightening
    // it is an API-owner decision, not a test change.
    expect($res->json('meta.version'))->toBe(kpTs());
});
