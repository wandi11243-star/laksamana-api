<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The company WhatsApp through GOWA (go-whatsapp-web-multidevice on the VPS,
 * the same service n8n uses). Read the groups the number is in, with their
 * members' phone numbers, and send a message (optionally mentioning people).
 *
 * `services.gowa.uji` set = test mode: every message goes to that one number
 * instead, prefixed with where it would have gone. Nothing reaches a group.
 */
class Gowa
{
    public static function aktif(): bool
    {
        return (string) config('services.gowa.url') !== '' && (string) config('services.gowa.auth') !== '';
    }

    private static function http(?string $device = null, int $timeout = 30)
    {
        [$u, $p] = array_pad(explode(':', (string) config('services.gowa.auth'), 2), 2, '');
        $h = Http::baseUrl(rtrim((string) config('services.gowa.url'), '/'))->withBasicAuth($u, $p)->timeout($timeout)->acceptJson();
        $dev = $device ?? (string) config('services.gowa.device');

        return $dev !== '' ? $h->withHeaders(['X-Device-Id' => $dev]) : $h;
    }

    /** 08xx / +62 / 62 → 62xxxxxxxx, or '' when it is not a phone number. */
    public static function nomor(?string $v): string
    {
        $d = preg_replace('/\D/', '', (string) $v);
        if (str_starts_with($d, '0')) {
            $d = '62'.substr($d, 1);
        } elseif (str_starts_with($d, '8')) {
            $d = '62'.$d;
        }

        return strlen($d) >= 10 ? $d : '';
    }

    /**
     * The groups with their members' numbers, cached 10 minutes unless
     * $segar asks for a fresh read.
     *
     * @return list<array{jid:string,nama:string,anggota:list<string>}>
     */
    public static function grup(bool $segar = false): array
    {
        if (! self::aktif()) {
            throw new RuntimeException('WhatsApp (GOWA) belum disambungkan di server.');
        }
        if ($segar) {
            Cache::forget('gowa:grup');
        }

        return Cache::remember('gowa:grup', 600, function () {
            $r = self::http()->get('/user/my/groups');
            if (! $r->successful()) {
                throw new RuntimeException('Daftar grup WhatsApp tidak bisa dibaca (HTTP '.$r->status().').');
            }
            $data = $r->json('results.data') ?? [];
            $out = [];
            foreach ((array) $data as $g) {
                $anggota = [];
                foreach ((array) ($g['Participants'] ?? []) as $p) {
                    $n = self::nomor((string) ($p['PhoneNumber'] ?? '') ?: explode('@', (string) ($p['JID'] ?? ''))[0]);
                    if ($n !== '') {
                        $anggota[] = $n;
                    }
                }
                $out[] = ['jid' => (string) ($g['JID'] ?? ''), 'nama' => (string) ($g['Name'] ?? ''), 'anggota' => array_values(array_unique($anggota))];
            }
            usort($out, fn ($a, $b) => strcasecmp($a['nama'], $b['nama']));

            return $out;
        });
    }

    /**
     * Send one message to a group JID or a phone number. `$mentions` are
     * phone numbers; the text must carry "@<number>" for each.
     */
    public static function kirim(string $ke, string $teks, array $mentions = []): void
    {
        $uji = self::nomor((string) config('services.gowa.uji'));
        if ($uji !== '') {
            $teks = "[UJI — seharusnya ke {$ke}]\n\n".$teks;
            $ke = $uji;
            $mentions = [];
        }
        $body = ['phone' => $ke, 'message' => $teks];
        if ($mentions) {
            $body['mentions'] = array_values($mentions);
        }
        $r = self::http()->post('/send/message', $body);
        if (! $r->successful()) {
            throw new RuntimeException('Kirim WhatsApp gagal (HTTP '.$r->status().').');
        }
    }

    /** Every message goes to one test number instead of its real destination. */
    public static function modeUji(): bool
    {
        return self::nomor((string) config('services.gowa.uji')) !== '';
    }

    /** Is this WhatsApp number (GOWA device) logged in and connected right now? */
    public static function tersambung(string $device): bool
    {
        if (! self::aktif()) {
            return false;
        }
        try {
            $r = self::http($device, 10)->get('/devices/'.rawurlencode($device).'/status');
        } catch (ConnectionException) {
            return false;
        }

        return $r->successful() && $r->json('results.is_connected') === true && $r->json('results.is_logged_in') === true;
    }

    /**
     * Send one message from a given number (GOWA device) and answer the
     * WhatsApp message id. Unlike kirim() it tells "certainly not sent" from
     * "maybe sent" (GowaGagal::$ragu), for messages that must not go twice.
     */
    public static function kirimDari(string $device, string $ke, string $teks): string
    {
        if (! self::aktif()) {
            throw new GowaGagal('WhatsApp (GOWA) belum disambungkan di server.');
        }
        if (self::modeUji()) {
            $teks = "[UJI — seharusnya ke {$ke}]\n\n".$teks;
            $ke = self::nomor((string) config('services.gowa.uji'));
        }
        try {
            $r = self::http($device)->post('/send/message', ['phone' => $ke, 'message' => $teks]);
        } catch (ConnectionException $e) {
            // cURL 6 / 7 = the server was never reached; anything else may have been sent.
            $sampai = ! preg_match('/cURL error (6|7)\b/', $e->getMessage());
            throw new GowaGagal($sampai ? 'WhatsApp tidak menjawab.' : 'Server WhatsApp tidak bisa dihubungi.', $sampai);
        }
        if ($r->successful() && $r->json('code') === 'SUCCESS') {
            return (string) $r->json('results.message_id');
        }
        if ($r->status() === 401) {
            throw new GowaGagal('Sandi WhatsApp di server sudah tidak cocok. Hubungi admin sistem.');
        }
        // GOWA's own error answer (JSON with a code) = not sent; a bare proxy error = unknown.
        throw new GowaGagal('Kirim WhatsApp gagal (HTTP '.$r->status().').', $r->serverError() && ! is_string($r->json('code')) || $r->successful());
    }
}
