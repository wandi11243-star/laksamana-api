<?php

declare(strict_types=1);

namespace App\Modules\Automation\Http\V1;

use App\Modules\Automation\Feeds\EventPublik;
use App\Modules\Automation\Feeds\InfoPagi;
use App\Modules\Automation\Feeds\ReservasiHarian;
use App\Modules\Automation\Maps\DenahLink;
use App\Modules\Automation\Maps\DenahMap;
use App\Modules\Automation\Maps\VenueMaster;
use App\Support\Api\ApiResponse;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * /api/v1/automation/* — the read-only n8n feeds (#234).
 *
 * One envelope for every feed:
 *   data = the feed's own payload
 *   meta = {feed, date, generatedAt (ISO8601 Asia/Jakarta), errors}
 *
 * A failed section is reported in meta.errors with a 200, never a 500: the
 * automation must be able to tell "no events" from "the source failed".
 * There is no ?source= — the server's AUTOMATION_DB_* decides where it reads.
 */
class FeedController
{
    /** Most tables one guest may pick on the denah in one go. */
    private const PILIH_MAX = 8;

    /** Shown when a seat-picker link was already used to send a choice. */
    private const PESAN_TERPAKAI = 'Pilihan meja dari link ini sudah terkirim. Kalau mau ganti meja, balas *ganti meja* di WhatsApp ya Kak, nanti dikirim link denah baru.';

    public function __construct(
        private readonly ReservasiHarian $reservasi,
        private readonly InfoPagi $info,
        private readonly EventPublik $eventPublik,
        private readonly DenahMap $denah,
    ) {}

    /** GET /api/v1/automation/reservasi-harian?date=&days=0..7 */
    public function reservasiHarian(Request $request): JsonResponse
    {
        $v = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'days' => ['nullable', 'integer', 'min:0', 'max:7'],
        ]);

        $date = (string) ($v['date'] ?? ReservasiHarian::plusDays(0));
        $out = $this->reservasi->forDates($date, (int) ($v['days'] ?? 0));

        return ApiResponse::ok($out['data'], $this->meta('reservasi-harian', $date, $out['errors']));
    }

    /** GET /api/v1/automation/info-pagi?date= */
    public function infoPagi(Request $request): JsonResponse
    {
        $v = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $date = (string) ($v['date'] ?? InfoPagi::today());
        $out = $this->info->briefing($date);

        return ApiResponse::ok($out['data'], $this->meta('info-pagi', $date, $out['errors']));
    }

    /**
     * GET /api/v1/automation/event-publik?from=&to=
     * Public events in a date range (event DB only, no marketing).
     */
    public function eventPublik(Request $request): JsonResponse
    {
        $v = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $from = (string) ($v['from'] ?? EventPublik::today());
        $to = (string) ($v['to'] ?? EventPublik::plusDays(6));
        if ($to < $from) {
            return ApiResponse::error('invalid_range', 'to must be on or after from.', 422);
        }
        if ((strtotime($to) - strtotime($from)) > 31 * 86400) {
            return ApiResponse::error('range_too_wide', 'The range may span at most 31 days.', 422);
        }
        $out = $this->eventPublik->mingguan($from, $to);

        return ApiResponse::ok($out['data'], $this->meta('event-publik', $from, $out['errors']));
    }

    /** GET /api/v1/automation/talent-hari-ini?date= */
    public function talentHariIni(Request $request): JsonResponse
    {
        $v = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $date = (string) ($v['date'] ?? EventPublik::today());
        $out = $this->eventPublik->talentHarian($date);

        return ApiResponse::ok($out['data'], $this->meta('talent-hari-ini', $date, $out['errors']));
    }

    /**
     * GET /api/v1/automation/talent-jadwal?nama=&from=&days=
     * Dates one talent plays inside a range (event DB only, no marketing).
     */
    public function talentJadwal(Request $request): JsonResponse
    {
        $v = $request->validate([
            'nama' => ['required', 'string', 'max:80'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'days' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $from = (string) ($v['from'] ?? EventPublik::today());
        $days = (int) ($v['days'] ?? 30);
        $out = $this->eventPublik->talentJadwal(trim((string) $v['nama']), $from, $days);

        return ApiResponse::ok($out['data'], $this->meta('talent-jadwal', $from, $out['errors']));
    }

    /**
     * POST /api/v1/automation/denah-link — mint a temporary public denah URL
     * for one date + time (n8n attaches it to the draft/confirm message).
     *
     * With `conversation` (the Chatwoot conversation id) the token also
     * unlocks the guest seat picker in Office (office-vue /d/<token>): it
     * reads GET denah-data and sends the confirmed tables to POST denah-pilih,
     * which relays them back into that chat.
     */
    public function denahLink(Request $request): JsonResponse
    {
        $v = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'current' => ['nullable', 'string', 'max:24'],
            'pax' => ['nullable', 'integer', 'min:0', 'max:999'],
            'conversation' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
        ]);

        $minted = DenahLink::mint((string) $v['date'], (string) $v['time'], time(), (string) ($v['current'] ?? ''), (int) ($v['pax'] ?? 0), (int) ($v['conversation'] ?? 0));
        if ($minted === null) {
            return ApiResponse::error('invalid_request', 'date must be YYYY-MM-DD and time HH:MM.', 422);
        }

        return ApiResponse::ok(
            ['url' => rtrim((string) config('denah.public_base', config('app.url')), '/').'/d/'.$minted['token']],
            $this->meta('denah-link', (string) $v['date'], [])
        );
    }

    /**
     * GET /api/v1/automation/denah?t= — PUBLIC (no login): the temporary map
     * the guest opens. The token is the only credential; it carries no PII
     * and dies after DenahLink::TTL_SECONDS. Nothing is stored server-side.
     */
    public function denah(Request $request): Response
    {
        $token = (string) ($request->query('t') ?: $request->route('token') ?: '');
        $checked = DenahLink::verify($token, time());
        if (! $checked['ok']) {
            $code = $checked['error'] === 'expired' ? 410 : 403;
            $msg = $checked['error'] === 'expired' ? 'Link denah sudah kedaluwarsa.' : 'Link denah tidak valid.';

            return response(
                '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
                .'<title>Denah</title></head><body style="font-family:system-ui,sans-serif;padding:24px"><p>'.e($msg).' Minta link baru ke asisten reservasi.</p></body></html>',
                $code
            )->header('Content-Type', 'text/html; charset=utf-8');
        }

        try {
            $html = $this->denah->render($checked['date'], $checked['time'], $checked['exp'], $checked['current'] ?? '', (int) ($checked['pax'] ?? 0));
        } catch (\Throwable $e) {
            report($e);

            return response(
                '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
                .'<title>Denah</title></head><body style="font-family:system-ui,sans-serif;padding:24px"><p>Data reservasi tidak bisa dibaca saat ini. Coba lagi sebentar.</p></body></html>',
                503
            )->header('Content-Type', 'text/html; charset=utf-8');
        }

        return response($html)
            ->header('Content-Type', 'text/html; charset=utf-8')
            ->header('Cache-Control', 'no-store');
    }

    /**
     * GET /api/v1/automation/denah-data?t= — PUBLIC (no login): what the
     * Office guest seat picker (office-vue /d/<token>) draws. The plan
     * sections of the reservasi master and the bookings a day either side
     * (a 01:00 booking holds its table from the night before), stripped of
     * every guest detail. `pick` is true only for links minted for a chat.
     */
    public function denahData(Request $request): JsonResponse
    {
        $checked = DenahLink::verify((string) $request->query('t', ''), time());
        if (! $checked['ok']) {
            return $checked['error'] === 'expired'
                ? ApiResponse::error('expired', 'Link denah sudah kedaluwarsa. Minta link baru ke asisten reservasi ya Kak.', 410)
                : ApiResponse::error('invalid', 'Link denah tidak valid.', 403);
        }
        if (self::sudahDipakai((string) $request->query('t', ''))) {
            return ApiResponse::error('used', self::PESAN_TERPAKAI, 410, ['wa' => self::nomorWa()]);
        }
        $date = $checked['date'];
        $day = new DateTimeImmutable($date.'T00:00:00');

        try {
            $rows = $this->reservasi->publicRows($day->modify('-1 day')->format('Y-m-d'), $day->modify('+1 day')->format('Y-m-d'));
        } catch (\Throwable $e) {
            report($e);

            return ApiResponse::error('unavailable', 'Data reservasi tidak bisa dibaca saat ini. Coba lagi sebentar ya Kak.', 503);
        }

        return ApiResponse::ok([
            'date' => $date,
            'time' => $checked['time'],
            'expiresAt' => $checked['exp'],
            'pax' => (int) ($checked['pax'] ?? 0),
            'pick' => (int) ($checked['conv'] ?? 0) > 0,
            'maxTables' => self::PILIH_MAX,
            'wa' => self::nomorWa(),
            'master' => (object) VenueMaster::publicSections(),
            'reservations' => $rows,
        ], $this->meta('denah-data', $date, []));
    }

    /**
     * POST /api/v1/automation/denah-pilih — PUBLIC (no login): the guest's
     * confirmed table choice from the Office seat picker.
     * Body: {"t": "<token>", "tables": ["U1", "U2"]}.
     *
     * Only links minted for a chat (`conv` in the token) accept a choice. The
     * tables must exist on that date's plan and still be free; the choice is
     * then relayed to the n8n webhook (DENAH_PILIH_WEBHOOK, shared secret in
     * X-Denah-Secret), which posts it into the chat and lets the bot continue.
     * Nothing is stored here; the reservation itself is still made by the bot
     * after the guest agrees to the summary.
     */
    public function denahPilih(Request $request): JsonResponse
    {
        $checked = DenahLink::verify((string) $request->input('t', ''), time());
        if (! $checked['ok']) {
            return $checked['error'] === 'expired'
                ? ApiResponse::error('expired', 'Link denah sudah kedaluwarsa. Minta link baru ke asisten reservasi ya Kak.', 410)
                : ApiResponse::error('invalid', 'Link denah tidak valid.', 403);
        }
        $conv = (int) ($checked['conv'] ?? 0);
        if ($conv <= 0) {
            return ApiResponse::error('not_pickable', 'Link denah ini hanya untuk dilihat. Balas kode mejanya di chat ya Kak.', 403);
        }
        $token = (string) $request->input('t', '');
        if (self::sudahDipakai($token)) {
            return ApiResponse::error('used', self::PESAN_TERPAKAI, 410, ['wa' => self::nomorWa()]);
        }

        $raw = $request->input('tables');
        $raw = is_array($raw) ? $raw : [];
        $tables = [];
        foreach ($raw as $t) {
            $t = is_scalar($t) ? trim((string) $t) : '';
            if ($t !== '' && strlen($t) <= 24 && ! in_array($t, $tables, true)) {
                $tables[] = $t;
            }
        }
        if ($tables === [] || count($tables) > self::PILIH_MAX) {
            return ApiResponse::error('invalid_tables', 'Pilih 1 sampai '.self::PILIH_MAX.' meja ya Kak.', 422);
        }

        $ids = array_flip(VenueMaster::tableIds($checked['date']));
        $unknown = array_values(array_filter($tables, fn (string $t): bool => ! isset($ids[$t])));
        if ($unknown !== []) {
            return ApiResponse::error('invalid_tables', 'Meja tidak dikenal: '.implode(', ', $unknown).'.', 422);
        }

        try {
            $booked = $this->denah->bookedFor($checked['date'], $checked['time']);
        } catch (\Throwable $e) {
            report($e);

            return ApiResponse::error('unavailable', 'Data reservasi tidak bisa dibaca saat ini. Coba lagi sebentar ya Kak.', 503);
        }
        $current = (string) ($checked['current'] ?? '');
        $taken = array_values(array_filter($tables, fn (string $t): bool => isset($booked[$t]) && $t !== $current));
        if ($taken !== []) {
            return ApiResponse::error('taken', 'Meja '.implode(', ', $taken).' baru saja terisi. Silakan pilih meja lain ya Kak.', 409, ['tables' => $taken]);
        }

        $url = (string) config('denah.pilih_webhook', '');
        $secret = (string) config('denah.pilih_secret', '');
        if ($url === '' || $secret === '') {
            return ApiResponse::error('not_configured', 'Pilih meja online belum aktif. Balas kode mejanya di chat ya Kak.', 503);
        }

        try {
            $res = Http::acceptJson()->connectTimeout(5)->timeout(20)
                ->withHeaders(['X-Denah-Secret' => $secret])
                ->post($url, [
                    'conversation_id' => $conv,
                    'date' => $checked['date'],
                    'time' => $checked['time'],
                    'pax' => (int) ($checked['pax'] ?? 0),
                    'tables' => $tables,
                ]);
            $ok = $res->successful();
        } catch (\Throwable $e) {
            report($e);
            $ok = false;
        }
        if (! $ok) {
            return ApiResponse::error('relay_failed', 'Pilihan meja belum terkirim. Coba lagi, atau balas kode mejanya di chat ya Kak.', 502);
        }

        // One choice per link: a wrong pick is fixed with a new link from the bot ("ganti meja").
        Cache::put(self::kunciDipakai($token), time(), max(60, (int) $checked['exp'] - time() + 60));

        return ApiResponse::ok(['tables' => $tables, 'wa' => self::nomorWa()], ['feed' => 'denah-pilih']);
    }

    private static function kunciDipakai(string $token): string
    {
        return 'denah-dipakai:'.hash('sha256', $token);
    }

    private static function sudahDipakai(string $token): bool
    {
        return $token !== '' && Cache::has(self::kunciDipakai($token));
    }

    /** The bot's WhatsApp number (digits only) for the "back to WhatsApp" button. */
    private static function nomorWa(): string
    {
        return preg_replace('/\D/', '', (string) config('denah.wa_number', '')) ?? '';
    }

    private function meta(string $feed, string $date, array $errors): array
    {
        return [
            'feed' => $feed,
            'date' => $date,
            'generatedAt' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format(DateTimeInterface::ATOM),
            'errors' => (object) $errors,
        ];
    }
}
