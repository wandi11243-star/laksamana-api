<?php

namespace App\Modules\Account\Services;

use App\Support\Gowa;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WhatsApp to the owner (services.pin_lemah.wa) when someone logs in with a
 * weak PIN (LM-SEC-006, Des 2026): at most once per account per day, sent after
 * the response so a slow WhatsApp never delays a login. The PIN itself is never
 * in the message. Off when the number or GOWA is not configured.
 */
class AlarmPinLemah
{
    public static function nomor(): string
    {
        return Gowa::nomor((string) config('services.pin_lemah.wa'));
    }

    /** @param array<string,mixed> $row the user row that just logged in */
    public function login(array $row, string $jalur, ?string $ip): void
    {
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '' || ! PinWajibGanti::lemah((string) ($row['pin'] ?? '')) || self::nomor() === '' || ! Gowa::aktif()) {
            return;
        }
        if (! Cache::add('alarm-pin-lemah:'.$id.':'.now('Asia/Jakarta')->toDateString(), 1, 86400)) {
            return;
        }
        $teks = "⚠️ Login dengan PIN lemah\n"
            .'Akun: '.trim((string) ($row['name'] ?? $id))." ({$id})\n"
            ."Lewat: {$jalur}\n"
            .'IP: '.($ip ?: '-')."\n"
            .'Waktu: '.now('Asia/Jakarta')->format('d M Y H:i')." WIB\n\n"
            .'Akun ini wajib ganti PIN; kalau tetap PIN lemah akan dikunci otomatis.';
        // once: a long-lived app (tests, a worker) runs every terminating callback again on each request
        $terkirim = false;
        app()->terminating(function () use ($teks, &$terkirim) {
            if (! $terkirim) {
                $terkirim = true;
                self::kirim($teks);
            }
        });
    }

    public static function kirim(string $teks): void
    {
        $ke = self::nomor();
        if ($ke === '' || ! Gowa::aktif()) {
            return;
        }
        try {
            Gowa::kirim($ke, $teks);
        } catch (Throwable $e) {
            Log::warning('Alarm PIN lemah tidak terkirim: '.$e->getMessage());
        }
    }
}
