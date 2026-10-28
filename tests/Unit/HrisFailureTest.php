<?php

use App\Modules\Hris\Http\V1\HrisBaseController;
use App\Modules\Hris\Services\HrisError;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\JsonResponse;

/*
 * The HRIS v1 error boundary: plain RuntimeExceptions must never leak
 * identifiers or internals to the client. Only the explicit allowlist
 * passes through byte-identical; everything else becomes the generic
 * Indonesian rejected message. HrisError and PDO paths stay as they were.
 *
 * Boots the app (no DB touched) so the real JsonResponse envelope is
 * asserted, not just the selector.
 */

final class HrisBatasProbe extends HrisBaseController
{
    public function gagal(Throwable $e): JsonResponse
    {
        return $this->failure($e);
    }
}

// Suite fixture, not a test: booting reads the absent .env once (a
// suppressed phpdotenv warning) and must not be attributed to any test.
beforeAll(function () {
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
});

function batasProbe(): HrisBatasProbe
{
    return (new ReflectionClass(HrisBatasProbe::class))->newInstanceWithoutConstructor();
}

/** @return array<string,mixed> */
function batasIsi(JsonResponse $r): array
{
    return $r->getData(true);
}

it('passes every allowlisted message through byte-identical', function (string $pesan) {
    $r = batasProbe()->gagal(new RuntimeException($pesan));
    expect($r->getStatusCode())->toBe(422)
        ->and(batasIsi($r))->toBe(['error' => ['code' => 'rejected', 'message' => $pesan]]);
})->with([
    'shiftHari butuh dari & sampai (YYYY-MM-DD)',
    'Sel jadwal tidak valid.',
    'Payload setting kosong/invalid',
    'Pengajuan butuh kru dan tanggal',
    'Persetujuan akhir hanya oleh HRD. Yang bisa dilakukan head: meneruskan pengajuan ini ke HRD.',
    'Pengajuan ini belum disetujui head divisinya, jadi belum bisa disahkan HRD.',
    'Hanya pengajuan yang masih menunggu head yang bisa diteruskan ke HRD.',
    'Langkah pertama milik head divisi kru itu. HRD baru bisa mengesahkan sesudah head meneruskannya.',
    'Pengajuan ini sudah diputus. Muat ulang dulu.',
]);

it('replaces identifier-carrying messages with the generic answer', function (string $pesan, string $rahasia) {
    $r = batasProbe()->gagal(new RuntimeException($pesan));
    $isi = batasIsi($r);
    expect($r->getStatusCode())->toBe(422)
        ->and($isi['error']['code'])->toBe('rejected')
        ->and($isi['error']['message'])->toBe(HrisBaseController::PESAN_GAGAL)
        ->and($isi['error']['message'])->not->toContain($rahasia);
})->with([
    ['Pengguna tidak dikenal: U7', 'U7'],
    ['Pengguna tidak dikenal: 9f3c2a', '9f3c2a'],
    ['Pengajuan tidak ditemukan: abc123', 'abc123'],
    ['Status putusan tidak dikenal: DISETUJUI', 'DISETUJUI'],
    ['rosterSaveUserCore: name_taken', 'rosterSaveUserCore'],
    // near-miss: the allowlist is an exact match, suffixes do not pass
    ['Sel jadwal tidak valid. (db jadwal_kosong)', 'jadwal_kosong'],
    [' PENGANTAR spasi di tepi tidak lolos', 'spasi'],
]);

it('answers the generic message for an empty RuntimeException text', function () {
    $r = batasProbe()->gagal(new RuntimeException(''));
    expect($r->getStatusCode())->toBe(422)
        ->and(batasIsi($r))->toBe(['error' => ['code' => 'rejected', 'message' => HrisBaseController::PESAN_GAGAL]]);
});

it('keeps HrisError answers untouched', function () {
    $r = batasProbe()->gagal(new HrisError('saldo_kurang', 'Saldo CUTI kurang: sisa 1, butuh 2.', 422, ['saldo' => 1]));
    expect($r->getStatusCode())->toBe(422)
        ->and(batasIsi($r))->toBe(['error' => ['code' => 'saldo_kurang',
            'message' => 'Saldo CUTI kurang: sisa 1, butuh 2.', 'details' => ['saldo' => 1]]]);
});

it('keeps database and unexpected errors off the client', function () {
    $pdo = batasProbe()->gagal(new PDOException('SQLSTATE[HY000]: host db-rumahweb internal'));
    expect($pdo->getStatusCode())->toBe(500)
        ->and(batasIsi($pdo))->toBe(['error' => ['code' => 'server_error', 'message' => 'Internal server error.']]);

    $lain = batasProbe()->gagal(new Error('boom'));
    expect($lain->getStatusCode())->toBe(500)
        ->and(batasIsi($lain))->toBe(['error' => ['code' => 'server_error', 'message' => 'Internal server error.']]);
});
