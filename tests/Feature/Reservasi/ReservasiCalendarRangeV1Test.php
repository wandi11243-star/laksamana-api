<?php

require_once __DIR__.'/helpers.php';

/*
 * GET /reservasi/calendar-range: the Reservasi band of Kalender Event. Per-day totals
 * only, so an account with module `event` never reads a guest name or phone.
 */

beforeEach(function () {
    config(['laksamana.modules.reservasi.data_dir' => storage_path('framework/testing/reservasi-db')]);
});

it('v1: calendar-range gives per-day totals without guest data and drops cancelled rows', function () {
    $token = loginAs(officeUser('u-andry'));
    foreach ([['Tamu Satu', 2, null], ['Tamu Dua', 3, null], ['Tamu Batal', 9, 'Cancelled']] as [$nama, $pax, $status]) {
        $id = $this->withToken($token)->postJson('/api/v1/reservasi/reservations', [
            'name' => $nama, 'phone' => '0812000000', 'date' => '2031-03-05', 'pax' => $pax,
        ])->assertCreated()->json('data.id');
        if ($status) {
            $this->withToken($token)->patchJson("/api/v1/reservasi/reservations/$id", ['status' => $status])->assertOk();
        }
    }

    $res = $this->withToken($token)->getJson('/api/v1/reservasi/calendar-range?dari=2031-03-01&sampai=2031-03-31')->assertOk();
    expect($res->json('data'))->toBe([['tanggal' => '2031-03-05', 'jumlah' => 2, 'pax' => 5]]);
    expect($res->getContent())->not->toContain('Tamu Satu')->not->toContain('0812000000');

    $this->withToken($token)->getJson('/api/v1/reservasi/calendar-range?dari=x&sampai=2031-03-31')->assertStatus(422);
});
