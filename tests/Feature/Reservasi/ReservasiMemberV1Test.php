<?php

use App\Modules\Reservasi\Services\ReservasiMembers;

/* Members: reservation guests registered by the crew, numbered by the server. */

it('gives each phone one number and never reuses it', function () {
    config(['laksamana.modules.reservasi.connection' => 'core']);
    $members = app(ReservasiMembers::class);

    [$satu, $baru] = $members->register('0812-9999-0001', 'Budi', 'Uji');
    expect($baru)->toBeTrue()->and($satu['kode'])->toStartWith('MB-');
    // the same number however it is written keeps its code
    [$lagi, $baru] = $members->register('+62 812 9999 0001', 'B', 'Uji');
    expect([$baru, $lagi['kode'], $lagi['nama']])->toEqual([false, $satu['kode'], 'Budi']);
    expect(collect($members->all())->firstWhere('kode', $satu['kode'])['phone'])->toBe('6281299990001');

    expect($members->codes()['k6281299990001'])->toBe($satu['kode']);

    expect($members->remove('081299990001'))->toBeTrue()->and($members->remove('081299990001'))->toBeFalse();
    [$ulang] = $members->register('081299990001', 'Budi', 'Uji');
    expect($ulang['kode'])->not->toBe($satu['kode']);

    expect($members->register('12', 'X', 'Uji')[0])->toBe([]);
});
