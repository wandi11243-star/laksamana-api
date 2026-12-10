<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Modules\Hris\Services\HrisPengingatAbsen;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/v1/hris/pengingat-absen/jalankan — runs one round of attendance
 * reminders. Called every minute by the laksamana-push service (the same way
 * its Office reminders tick), so no cPanel cron is needed. Guarded by the
 * shared PUSH_SEND_KEY in the X-Push-Key header; each reminder still goes out
 * only once, so extra calls are harmless.
 */
final class HrisPengingatAbsenController
{
    public function jalankan(Request $r, HrisPengingatAbsen $pengingat): JsonResponse
    {
        if (! self::kunciCocok((string) $r->header('X-Push-Key', ''), (string) config('services.push.key'))) {
            return response()->json(['error' => ['code' => 'unauthenticated', 'message' => 'Kunci tidak valid.']], 401);
        }

        return response()->json(['data' => ['terkirim' => $pengingat->jalankan()]]);
    }

    /** Both keys non-empty and equal; a server without a key refuses everyone. */
    public static function kunciCocok(string $dikirim, string $server): bool
    {
        return $server !== '' && $dikirim !== '' && hash_equals($server, $dikirim);
    }
}
