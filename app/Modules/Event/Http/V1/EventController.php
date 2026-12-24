<?php

namespace App\Modules\Event\Http\V1;

use App\Modules\Event\Services\EventConflict;
use App\Modules\Event\Services\EventFiles;
use App\Modules\Event\Services\EventJadwal;
use App\Modules\Event\Services\EventRecords;
use App\Modules\Event\Services\EventSchema;
use App\Modules\Event\Services\EventState;
use App\Modules\Event\Services\JadwalError;
use App\Support\Api\ApiResponse;
use App\Support\RowSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * /api/v1/event — Event Planner / EMS (see docs/api/event.md).
 *
 * Every Panel screen (Dashboard, Pipeline, Approval, Calendar, Talents,
 * Schedule, Fee & Pembayaran, Planning, Events, Ticketing, Check-In, Idea
 * Bank, History, Report, Performa) reads the state or one collection and
 * writes one record below; unlike legacy saveAll a write touches only the
 * record it names.
 *
 * Concurrency: records carry `version` = their updated_at (ms); settings
 * documents a content hash. Writes send it as If-Match (or ?version=);
 * stale => 409 with the current value. Bodies are decoded from the raw JSON
 * (no empty-string-to-null or trimming), exactly as the app stores them.
 */
class EventController
{
    public function __construct(
        private readonly EventState $state,
        private readonly EventRecords $records,
        private readonly EventFiles $files,
        private readonly EventJadwal $jadwal,
    ) {}

    public function state(): JsonResponse
    {
        return ApiResponse::ok($this->state->read());
    }

    public function stats(): JsonResponse
    {
        return ApiResponse::ok($this->state->stats());
    }

    /** eventsHari: the events of one date that actually happen (Finance > Omset). */
    public function eventsOn(string $date): JsonResponse
    {
        if (RowSync::tanggal($date) === null || $date !== trim($date)) {
            return ApiResponse::error('validation_failed', 'The date must be YYYY-MM-DD.', 422);
        }

        return ApiResponse::ok($this->state->eventsHari($date)['events']);
    }

    /** agendaRentang: the events of a date range, calendar fields only (BD calendar). */
    public function eventsRange(Request $r): JsonResponse
    {
        $d = $r->validate(['dari' => ['required', 'date_format:Y-m-d'], 'sampai' => ['required', 'date_format:Y-m-d']]);
        try {
            return ApiResponse::ok($this->state->eventsRentang($d['dari'], $d['sampai']));
        } catch (RuntimeException $e) {
            return ApiResponse::error('invalid_request', $e->getMessage(), 422);
        }
    }

    // ─────────────────────────── records ──

    public function index(Request $r, string $resource): JsonResponse
    {
        $rows = $this->records->list($resource, $r->query());

        return ApiResponse::ok(array_column($rows, 'record'), [
            'total' => count($rows),
            'versions' => (object) array_combine(
                array_map(fn ($x) => (string) ($x['record']['id'] ?? ''), $rows),
                array_column($rows, 'version'),
            ),
        ]);
    }

    public function show(string $resource, string $id): JsonResponse
    {
        $row = $this->records->find($resource, $id);

        return $row ? self::withVersion($row['record'], $row['version']) : self::notFound();
    }

    public function store(Request $r, string $resource): JsonResponse
    {
        $body = self::body($r);
        if ($body === null) {
            return self::badBody();
        }
        if (isset($body['id']) && (! is_string($body['id']) || strlen($body['id']) > 64)) {
            return ApiResponse::error('validation_failed', 'id must be a string of at most 64 characters.', 422);
        }
        $user = $r->user();
        try {
            $row = $this->records->create($resource, $body, ['id' => (string) $user->getKey(), 'name' => (string) $user->name]);
        } catch (EventConflict $e) {
            return self::conflictFor($e);
        }

        return self::withVersion($row['record'], $row['version'], 201);
    }

    public function update(Request $r, string $resource, string $id): JsonResponse
    {
        return $this->write($r, $resource, $id, false);
    }

    public function patch(Request $r, string $resource, string $id): JsonResponse
    {
        return $this->write($r, $resource, $id, true);
    }

    private function write(Request $r, string $resource, string $id, bool $merge): JsonResponse
    {
        $body = self::body($r);
        if ($body === null) {
            return self::badBody();
        }
        if (isset($body['id']) && (string) $body['id'] !== $id) {
            return ApiResponse::error('validation_failed', 'The id in the body does not match the URL.', 422);
        }
        if (($v = self::intVersion($r)) === null) {
            return self::versionRequired();
        }
        if ($resource === 'ticket-classes' && ($why = $this->planDecides($id, $body, $merge)) !== null) {
            return ApiResponse::error('quota_from_plan', $why, 422);
        }
        try {
            $row = $this->records->update($resource, $id, $body, $v, $merge);
        } catch (EventConflict $e) {
            return self::conflictFor($e);
        }

        return $row ? self::withVersion($row['record'], $row['version']) : self::notFound();
    }

    /** A seated class with seats drawn for it sells exactly those: the plan sets its quota. */
    private function planDecides(string $id, array $body, bool $merge): ?string
    {
        $cur = $this->records->find('ticket-classes', $id)['record'] ?? null;
        if (! $cur || empty($cur['is_seated'])) {
            return null;
        }
        $next = $merge ? array_replace($cur, $body) : $body;
        if (! empty($next['is_seated']) && (int) ($next['quota'] ?? 0) === (int) ($cur['quota'] ?? 0)) {
            return null;
        }
        foreach ($this->state->emsRows('seats', ['event_id' => $cur['event_id'] ?? '']) as $s) {
            if (($s['kind'] ?? 'seat') === 'seat' && (string) ($s['ticket_class_id'] ?? '') === $id) {
                return 'Kuota kelas berkursi mengikuti jumlah kursi di denah. Ubah kursinya di denah.';
            }
        }

        return null;
    }

    public function destroy(Request $r, string $resource, string $id): JsonResponse
    {
        if (($v = self::intVersion($r)) === null) {
            return self::versionRequired();
        }
        try {
            $ok = $this->records->delete($resource, $id, $v);
        } catch (EventConflict $e) {
            return self::conflictFor($e);
        }

        return $ok ? ApiResponse::ok(['deleted' => true]) : self::notFound();
    }

    // ─────────────────────────── event details ──

    public function details(): JsonResponse
    {
        $all = $this->records->details();

        return ApiResponse::ok(
            (object) array_map(fn ($d) => $d['record'], $all),
            ['versions' => (object) array_map(fn ($d) => $d['version'], $all)],
        );
    }

    public function detail(string $eventId): JsonResponse
    {
        $d = $this->records->detail($eventId);

        return $d ? self::withVersion($d['record'], $d['version']) : self::notFound();
    }

    /** PUT creates the detail when there is none (no version) or replaces it (If-Match required). */
    public function putDetail(Request $r, string $eventId): JsonResponse
    {
        $body = self::body($r);
        if ($body === null) {
            return self::badBody();
        }
        try {
            $d = $this->records->putDetail($eventId, $body, self::intVersion($r));
        } catch (EventConflict $e) {
            return self::conflictFor($e);
        }

        return self::withVersion($d['record'], $d['version'], $d['created'] ? 201 : 200);
    }

    public function deleteDetail(Request $r, string $eventId): JsonResponse
    {
        if (($v = self::intVersion($r)) === null) {
            return self::versionRequired();
        }
        try {
            $ok = $this->records->deleteDetail($eventId, $v);
        } catch (EventConflict $e) {
            return self::conflictFor($e);
        }

        return $ok ? ApiResponse::ok(['deleted' => true]) : self::notFound();
    }

    // ─────────────────────────── check-ins ──

    public function checkins(Request $r): JsonResponse
    {
        $limit = ctype_digit((string) $r->query('limit', '')) ? (int) $r->query('limit') : EventState::CHECKIN_LIMIT;
        $rows = $this->records->checkins($r->query(), $limit);

        return ApiResponse::ok($rows, ['total' => count($rows)]);
    }

    public function addCheckin(Request $r): JsonResponse
    {
        $body = self::body($r);
        if ($body === null) {
            return self::badBody();
        }
        // A cancellation names the row it corrects; its ticket_id may be
        // omitted (taken from that row). Anything else needs its own ticket.
        $cancel = $body['batalDari'] ?? null;
        $isCancel = is_string($cancel) && $cancel !== '';
        if (array_key_exists('batalDari', $body) && ! $isCancel) {
            return ApiResponse::error('validation_failed', 'batalDari must be the id of the check-in to cancel.', 422);
        }
        if (! $isCancel && (! isset($body['ticket_id']) || ! is_string($body['ticket_id']) || $body['ticket_id'] === '')) {
            return ApiResponse::error('validation_failed', 'ticket_id is required.', 422);
        }
        try {
            $ci = $this->records->addCheckin($body, (string) $r->user()->name);
        } catch (EventConflict $e) {
            return self::conflictFor($e);
        }

        return ApiResponse::ok($ci, [], 201);
    }

    // ─────────────────────────── settings documents ──

    public function settings(): JsonResponse
    {
        $out = $versions = [];
        foreach (array_keys(EventSchema::SETTINGS) as $k) {
            $s = $this->records->setting($k);
            $out[$k] = $s['value'];
            $versions[$k] = $s['version'];
        }

        return ApiResponse::ok($out, ['versions' => $versions]);
    }

    public function setting(string $key): JsonResponse
    {
        $s = $this->records->setting($key);

        return self::withVersion($s['value'], $s['version']);
    }

    /** Body: {"value": <any JSON>}. */
    public function putSetting(Request $r, string $key): JsonResponse
    {
        $body = self::body($r);
        if ($body === null || ! array_key_exists('value', $body) || $body['value'] === null) {
            return ApiResponse::error('validation_failed', 'Send {"value": …} (not null).', 422);
        }
        $v = self::rawVersion($r);
        if ($v === null) {
            return self::versionRequired();
        }
        try {
            $s = $this->records->putSetting($key, $body['value'], $v);
        } catch (EventConflict $e) {
            return self::conflictFor($e);
        }

        return self::withVersion($s['value'], $s['version']);
    }

    /**
     * PUT settings/jamTalent: same {"value": …} + If-Match contract as the other
     * settings, but the value is validated and stored in canonical form
     * (both maps are JSON objects, also when empty).
     */
    public function putJamTalent(Request $r): JsonResponse
    {
        $body = self::body($r);
        if ($body === null || ! array_key_exists('value', $body) || $body['value'] === null) {
            return ApiResponse::error('validation_failed', 'Send {"value": …} (not null).', 422);
        }
        $checked = EventJadwal::validateJamTalent($body['value']);
        if ($checked['errors']) {
            return ApiResponse::error('validation_failed', 'jamTalent is invalid: '.$checked['errors'][0], 422,
                ['errors' => array_slice($checked['errors'], 0, 50)]);
        }
        $v = self::rawVersion($r);
        if ($v === null) {
            return self::versionRequired();
        }
        try {
            $s = $this->records->putSetting('jamTalent', $checked['value'], $v);
        } catch (EventConflict $e) {
            return self::conflictFor($e);
        }

        return self::withVersion($s['value'], $s['version']);
    }

    /**
     * PUT settings/jadwalOff: talent days off per date (whole category or one
     * jamTalent slot). Same {"value": …} + If-Match contract as jamTalent.
     */
    public function putJadwalOff(Request $r): JsonResponse
    {
        $body = self::body($r);
        if ($body === null || ! array_key_exists('value', $body) || $body['value'] === null) {
            return ApiResponse::error('validation_failed', 'Send {"value": …} (not null).', 422);
        }
        $checked = EventJadwal::validateJadwalOff($body['value']);
        if ($checked['errors']) {
            return ApiResponse::error('validation_failed', 'jadwalOff is invalid: '.$checked['errors'][0], 422,
                ['errors' => array_slice($checked['errors'], 0, 50)]);
        }
        $v = self::rawVersion($r);
        if ($v === null) {
            return self::versionRequired();
        }
        try {
            $s = $this->records->putSetting('jadwalOff', $checked['value'], $v);
        } catch (EventConflict $e) {
            return self::conflictFor($e);
        }

        return self::withVersion($s['value'], $s['version']);
    }

    /** PUT settings/mitra: the partner database, validated (validateMitra) and versioned like the other settings. */
    public function putMitra(Request $r): JsonResponse
    {
        $body = self::body($r);
        if ($body === null || ! array_key_exists('value', $body) || $body['value'] === null) {
            return ApiResponse::error('validation_failed', 'Send {"value": …} (not null).', 422);
        }
        $checked = EventJadwal::validateMitra($body['value']);
        if ($checked['errors']) {
            return ApiResponse::error('validation_failed', 'mitra is invalid: '.$checked['errors'][0], 422,
                ['errors' => array_slice($checked['errors'], 0, 50)]);
        }
        $v = self::rawVersion($r);
        if ($v === null) {
            return self::versionRequired();
        }
        try {
            $s = $this->records->putSetting('mitra', $checked['value'], $v);
        } catch (EventConflict $e) {
            return self::conflictFor($e);
        }

        return self::withVersion($s['value'], $s['version']);
    }

    // ─────────────────────────── schedule batch ──

    /** POST schedules/batch: {create:[…], update:[{id,version,fields}], delete:[{id,version}]}, all or nothing. */
    public function scheduleBatch(Request $r): JsonResponse
    {
        $body = self::body($r);
        if ($body === null) {
            return self::badBody();
        }
        $user = $r->user();
        try {
            $res = $this->jadwal->batch($body, ['id' => (string) $user->getKey(), 'name' => (string) $user->name]);
        } catch (JadwalError $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }

        return ApiResponse::ok($res['data'], ['versions' => (object) $res['versions']]);
    }

    // ─────────────────────────── files ──

    /** Body: {dataBase64, fileName, mimeType} -> {key, name, size, at}. */
    public function upload(Request $r): JsonResponse
    {
        $body = self::body($r);
        if ($body === null) {
            return self::badBody();
        }
        try {
            return ApiResponse::ok($this->files->save($body), [], 201);
        } catch (RuntimeException $e) {
            return ApiResponse::error('invalid_file', $e->getMessage(), 422);
        }
    }

    public function file(string $key): Response
    {
        $res = $this->files->stream($key);

        return $res->getStatusCode() === 200 ? $res : self::notFound();
    }

    // ─────────────────────────── helpers ──

    private static function body(Request $r): ?array
    {
        $b = json_decode((string) $r->getContent(), true);

        return is_array($b) && ! array_is_list($b) || $b === [] ? $b : null;
    }

    private static function rawVersion(Request $r): ?string
    {
        $h = $r->header('If-Match');
        if (is_string($h) && $h !== '') {
            return trim($h, ' "W/');
        }
        $q = $r->query('version');

        return is_string($q) && $q !== '' ? $q : null;
    }

    private static function intVersion(Request $r): ?int
    {
        $v = self::rawVersion($r);

        return $v !== null && ctype_digit($v) ? (int) $v : null;
    }

    private static function withVersion(mixed $data, int|string $version, int $status = 200): JsonResponse
    {
        return ApiResponse::ok($data, ['version' => $version], $status, ['ETag' => '"'.$version.'"']);
    }

    private static function conflictFor(EventConflict $e): JsonResponse
    {
        return match ($e->getMessage()) {
            'exists' => ApiResponse::error('already_exists', 'A record with this id already exists.', 409),
            'duplicate' => ApiResponse::error('duplicate', 'A unique field (e.g. the ticket QR token) is already used by another record.', 409),
            'version_required' => self::versionRequired(),
            'cancel_missing' => ApiResponse::error('not_found', 'The check-in to cancel was not found.', 404),
            'cancel_invalid' => ApiResponse::error('validation_failed',
                is_string($e->current) && $e->current !== '' ? $e->current : 'This check-in cannot be cancelled.', 422),
            default => ApiResponse::error('version_conflict', 'The record was changed elsewhere. Reload it and apply your change again.', 409,
                ['current' => $e->current]),
        };
    }

    private static function versionRequired(): JsonResponse
    {
        return ApiResponse::error('version_required', 'Send the version you edited as If-Match (or ?version=).', 428);
    }

    private static function notFound(): JsonResponse
    {
        return ApiResponse::error('not_found', 'Record not found.', 404);
    }

    private static function badBody(): JsonResponse
    {
        return ApiResponse::error('validation_failed', 'The body must be a JSON object.', 422);
    }
}
