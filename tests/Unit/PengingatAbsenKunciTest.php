<?php

use App\Modules\Hris\Http\V1\HrisPengingatAbsenController as PA;

/*
 * The reminder endpoint is open to the push service only: the shared key must
 * match. No DB.
 */

it('accepts only the exact shared key', function () {
    expect(PA::kunciCocok('rahasia', 'rahasia'))->toBeTrue()
        ->and(PA::kunciCocok('salah', 'rahasia'))->toBeFalse()
        ->and(PA::kunciCocok('', 'rahasia'))->toBeFalse();
});

it('refuses everyone while the server has no key configured', function () {
    expect(PA::kunciCocok('', ''))->toBeFalse()
        ->and(PA::kunciCocok('apa-saja', ''))->toBeFalse();
});
