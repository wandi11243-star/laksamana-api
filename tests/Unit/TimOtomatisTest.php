<?php

use App\Support\TimOtomatis;

/*
 * TimOtomatis: Tim proposed from Divisi + Jabatan labels, and what a Tim
 * change takes away. No DB — runs in CI.
 */

it('uses the shift Divisi name for crew and Office for every kantor Divisi', function () {
    expect(TimOtomatis::susun('Bar', 'shift', null))->toBe('Bar')
        ->and(TimOtomatis::susun('Cleaning Staff', 'shift', ''))->toBe('Cleaning Staff')
        ->and(TimOtomatis::susun('Office', 'kantor', 'CEO'))->toBe('Office, CEO')
        ->and(TimOtomatis::susun('Finance', 'kantor', 'Finance'))->toBe('Office, Finance');
});

it('never copies a kantor Divisi name, so HR / GA / Legal grants no admin', function () {
    $tim = TimOtomatis::susun('HR / GA / Legal', 'kantor', null);

    expect($tim)->toBe('Office')
        ->and(TimOtomatis::hak('u', $tim)['akses'])->toBe([]);
});

it('proposes nothing without a Divisi', function () {
    expect(TimOtomatis::susun(null, null, 'CEO'))->toBeNull()
        ->and(TimOtomatis::susun('  ', 'kantor', 'CEO'))->toBeNull();
});

it('cleans labels: trims, drops empties and case-insensitive repeats', function () {
    expect(TimOtomatis::bersihkanLabel(' CEO ,, ceo,  Business   Development '))->toBe('CEO, Business Development')
        ->and(TimOtomatis::bersihkanLabel('  , '))->toBeNull()
        ->and(TimOtomatis::bersihkanLabel(null))->toBeNull()
        ->and(TimOtomatis::susun('Bar', 'shift', 'bar, Head'))->toBe('Bar, Head');
});

it('refuses a label that is too long or not text', function () {
    expect(fn () => TimOtomatis::bersihkanLabel(str_repeat('a', TimOtomatis::MAKS_LABEL + 1)))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => TimOtomatis::bersihkanLabel(['CEO']))->toThrow(InvalidArgumentException::class);
});

it('reads every rule that uses Tim words', function () {
    $hak = TimOtomatis::hak('u1', 'Office, HRD');

    expect($hak['akses'])->toBe(['Modul Jadwal', 'Modul DW', 'Admin Jadwal & DW'])
        ->and($hak['tim'])->toBe(['HR'])
        ->and($hak['stock'])->toBe([])
        ->and($hak['jadwal'])->toBe('nonshift')
        ->and(TimOtomatis::hak('u2', 'Bar')['jadwal'])->toBe('bar')
        ->and(TimOtomatis::hak('u2', 'Bar')['stock'])->toBe(['Bar']);
});

it('lists what a change takes away: the Barista case', function () {
    // "Barista" is a Beranda team word but not a Jadwal access word.
    $d = TimOtomatis::dampak('u', 'Bar', 'Barista');

    expect($d['akses_hilang'])->toBe(['Modul Jadwal'])
        ->and($d['jadwal'])->toBe(['dari' => 'bar', 'ke' => 'nonshift'])
        ->and($d['ada_yang_hilang'])->toBeTrue();
});

it('lists the CEO and Kasir losses of a Tim built from Jabatan names', function () {
    $ceo = TimOtomatis::dampak('u', 'Office, CEO', 'Office, Director');
    $kasir = TimOtomatis::dampak('u', 'Kasir, Office, Finance', 'Office, Finance');

    expect($ceo['akses_hilang'])->toBe(['Modul Jadwal', 'Modul DW'])
        ->and($ceo['tim_hilang'])->toBe(['Manajemen'])
        ->and($kasir['akses_hilang'])->toBe(['Modul Jadwal'])
        ->and($kasir['tim_hilang'])->toBe(['Cashier'])
        ->and($kasir['jadwal'])->toBeNull();
});

it('keeps the Jadwal Divisi when Penempatan Divisi holds it', function () {
    $d = TimOtomatis::dampak('u', 'Bar', 'Office', ['u' => 'bar']);

    expect($d['jadwal'])->toBeNull()
        ->and($d['akses_hilang'])->toBe(['Modul Jadwal']);
});

it('flags nothing lost when only access is added', function () {
    $d = TimOtomatis::dampak('u', 'Office', 'Office, HRD');

    expect($d['akses_baru'])->toBe(['Modul Jadwal', 'Modul DW', 'Admin Jadwal & DW'])
        ->and($d['ada_yang_hilang'])->toBeFalse();
});

it('compares Tim ignoring case, spaces and comma layout', function () {
    expect(TimOtomatis::sama('Office,CEO', ' office ,  ceo '))->toBeTrue()
        ->and(TimOtomatis::sama('Office, CEO', 'Office'))->toBeFalse()
        ->and(TimOtomatis::sama('', null))->toBeTrue();
});
