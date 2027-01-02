<?php

use App\Modules\Hris\Services\HrisKelompokCalon;

/** @param array<string,mixed> $over */
function nilaiSaring(int $skor, array $over = []): array
{
    return $over + ['skor' => $skor, 'maks' => 23, 'cukup' => true, 'relevan' => true, 'syarat' => []];
}

function bacaBot(string $kelompok, int $skor, string $posisi = 'Barista'): array
{
    return ['posisi' => $posisi, 'kelompok' => $kelompok, 'skor' => $skor];
}

it('groups an applicant with a vacancy by the quick score until the bot has read the CV', function (?array $s, array $bot, string $kelompok) {
    [$hasil, $alasan] = HrisKelompokCalon::tentukan(true, $s, $bot);
    expect($hasil)->toBe($kelompok)->and($alasan)->not->toBe('');
})->with([
    'high' => [nilaiSaring(16), [], 'COCOK'],
    'middle' => [nilaiSaring(12), [], 'BELUM_PASTI'],
    'low' => [nilaiSaring(9), [], 'BELUM_COCOK'],
    'below zero' => [nilaiSaring(-3), [], 'BELUM_COCOK'],
    'nothing to judge' => [nilaiSaring(4, ['cukup' => false]), [], 'BELUM_PASTI'],
    'high but fails a requirement' => [nilaiSaring(20, ['syarat' => [['syarat' => 'Berdomisili di Pekanbaru', 'status' => 'TIDAK']]]), [], 'BELUM_COCOK'],
    'unclear requirement does not count against' => [nilaiSaring(20, ['syarat' => [['syarat' => 'Pendidikan minimal D3', 'status' => 'BELUM_JELAS']]]), [], 'COCOK'],
    'bot wins over a low score' => [nilaiSaring(2), [bacaBot('POTENSIAL', 80)], 'COCOK'],
    'bot wins over a high score' => [nilaiSaring(23), [bacaBot('TIDAK_SYARAT', 60)], 'BELUM_COCOK'],
    'bot is not sure' => [nilaiSaring(23), [bacaBot('KURANG_COCOK', 20), bacaBot('PERLU_DICEK', 50, 'Kasir')], 'BELUM_PASTI'],
    'fits another vacancy' => [nilaiSaring(2), [bacaBot('TIDAK_SYARAT', 90), bacaBot('POTENSIAL', 75, 'Kasir')], 'COCOK'],
]);

it('keeps someone with relevant experience as potential while there is no vacancy', function (?array $s, array $bot, string $kelompok) {
    expect(HrisKelompokCalon::tentukan(false, $s, $bot)[0])->toBe($kelompok);
})->with([
    'relevant, any score' => [nilaiSaring(8), [], 'POTENSIAL'],
    'not relevant' => [nilaiSaring(8, ['relevan' => false]), [], 'BELUM_COCOK'],
    'unread CV' => [nilaiSaring(0, ['cukup' => false, 'relevan' => false]), [], 'BELUM_PASTI'],
    'bot sees a fit' => [nilaiSaring(0, ['relevan' => false]), [bacaBot('POTENSIAL', 90)], 'COCOK'],
    'did the work of a vacancy being filled' => [nilaiSaring(17, ['kena_posisi' => true, 'posisi' => 'Waiters']), [], 'COCOK'],
    'did the work, score in the middle' => [nilaiSaring(15, ['kena_posisi' => true, 'posisi' => 'Waiters']), [], 'POTENSIAL'],
    'did the work, fails a requirement' => [nilaiSaring(20, ['kena_posisi' => true, 'posisi' => 'Waiters', 'syarat' => [['syarat' => 'Pendidikan minimal D3', 'status' => 'TIDAK']]]), [], 'POTENSIAL'],
    'high score without the work itself' => [nilaiSaring(20, ['kena_posisi' => false, 'posisi' => 'Waiters']), [], 'POTENSIAL'],
    'did the work of a closed vacancy' => [nilaiSaring(20, ['kena_posisi' => true]), [], 'POTENSIAL'],
    'bot found no fit' => [nilaiSaring(20, ['kena_posisi' => true, 'posisi' => 'Waiters']), [bacaBot('KURANG_COCOK', 20)], 'POTENSIAL'],
]);
