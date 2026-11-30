<?php

namespace App\Support;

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

    private static function http()
    {
        [$u, $p] = array_pad(explode(':', (string) config('services.gowa.auth'), 2), 2, '');
        $h = Http::baseUrl(rtrim((string) config('services.gowa.url'), '/'))->withBasicAuth($u, $p)->timeout(30)->acceptJson();
        $dev = (string) config('services.gowa.device');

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
}
