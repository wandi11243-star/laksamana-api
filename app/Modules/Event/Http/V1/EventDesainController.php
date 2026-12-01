<?php

namespace App\Modules\Event\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Marketing\Services\DesignRefs;
use App\Modules\Marketing\Services\MarketingQueries;
use App\Modules\Marketing\Services\MarketingRecords;
use App\Modules\Marketing\Services\RecordConflict;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Event › Request Design & Content (owner request, Dec 2026): the Event team
 * asks Konten for designs and videos the way Marketing does. The requests are
 * written to the SAME Marketing design-request store with `asal: "event"`, so
 * Konten's Design Queue / Editing Queue (which reads that store) shows them
 * without any change on its side; progress (done / PIC) comes back the same way.
 *
 * Event users only ever see and touch rows with `asal = event`; Marketing's own
 * requests stay out of reach. Versions, conflicts and the reference-photo
 * guard (DesignRefs) are Marketing's.
 */
class EventDesainController
{
    private const RES = 'design-requests';

    public function __construct(
        private readonly MarketingRecords $records,
        private readonly MarketingQueries $queries,
        private readonly OfficeAccess $access,
    ) {}

    private function actor(Request $r): array
    {
        $id = (string) $r->user()->getKey();

        return ['id' => $id, 'name' => (string) ($this->access->userById($id)['name'] ?? $id)];
    }

    private static function milikEvent(?array $row): bool
    {
        return is_array($row) && ($row['asal'] ?? '') === 'event';
    }

    private static function baseVersion(Request $r): ?string
    {
        $h = $r->header('If-Match');
        if (is_string($h) && $h !== '') {
            return trim($h, ' "W/');
        }
        $v = $r->input('version');

        return $v === null ? null : (string) $v;
    }

    private static function withVersion(array $row): JsonResponse
    {
        $v = MarketingRecords::versionOf($row);

        return ApiResponse::ok($row, ['version' => $v], 200, ['ETag' => '"'.$v.'"']);
    }

    private static function conflict(RecordConflict $e): JsonResponse
    {
        if ($e->getMessage() === 'exists') {
            return ApiResponse::error('already_exists', 'A record with this id already exists.', 409);
        }

        return ApiResponse::error('version_conflict', 'The record was changed by someone else. Reload it and apply your change again.', 409,
            ['current' => $e->current]);
    }

    /** GET event/design-requests — Event's requests (photos as stubs) + Konten progress per id. */
    public function index(): JsonResponse
    {
        $rows = array_values(array_filter(
            $this->records->list(self::RES, [], 1, 1000)['rows'],
            fn ($x) => self::milikEvent($x),
        ));
        $prog = [];
        foreach ($this->queries->designRequests(false)['reqs'] as $q) {
            if (($q['status'] ?? '') === 'done') {
                $prog[$q['id']] = ['status' => 'done', 'picNama' => $q['pic'] ?? '', 'at' => $q['doneAt'] ?? ''];
            }
        }

        return ApiResponse::ok(DesignRefs::trimRows($rows), ['prog' => (object) $prog]);
    }

    /** GET event/design-requests/{id} — one request WITH its photos. */
    public function show(string $id): JsonResponse
    {
        $row = $this->records->find(self::RES, $id);
        if (! self::milikEvent($row)) {
            return ApiResponse::error('not_found', 'Record not found.', 404);
        }

        return self::withVersion($row);
    }

    /** POST event/design-requests — the requester comes from the session, `asal` is always "event". */
    public function store(Request $r): JsonResponse
    {
        $data = $r->json()->all();
        if (! is_array($data) || (array_is_list($data) && $data !== [])) {
            return ApiResponse::error('invalid_request', 'Body must be a JSON object (the record).', 422);
        }
        unset($data['version'], $data['updatedAt']);
        $me = $this->actor($r);
        $data['id'] = is_string($data['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{4,40}$/', $data['id']) ? $data['id'] : 'dre'.base_convert((string) (int) (microtime(true) * 1000), 10, 36);
        $data['asal'] = 'event';
        $data['by'] = $me['id'];
        $data['byNama'] = $me['name'];
        $data['at'] = gmdate('Y-m-d\TH:i');
        $data['batalAt'] = '';
        try {
            $row = $this->records->create(self::RES, $data, $me['name'])['row'];

            return ApiResponse::created($row, ['version' => MarketingRecords::versionOf($row)]);
        } catch (RecordConflict $e) {
            return self::conflict($e);
        }
    }

    /** PATCH event/design-requests/{id} — edit or cancel (`batalAt`) one of Event's own requests. */
    public function patch(Request $r, string $id): JsonResponse
    {
        if (! self::milikEvent($this->records->find(self::RES, $id))) {
            return ApiResponse::error('not_found', 'Record not found.', 404);
        }
        $base = self::baseVersion($r);
        if ($base === null || ! ctype_digit($base)) {
            return ApiResponse::error('version_required', 'Send the version you last read (If-Match header or "version").', 428);
        }
        $data = $r->json()->all();
        unset($data['version'], $data['updatedAt'], $data['asal'], $data['by'], $data['byNama'], $data['at'], $data['id']);
        try {
            return self::withVersion($this->records->update(self::RES, $id, $data, (int) $base, $this->actor($r)['name'], true)['row']);
        } catch (RecordConflict $e) {
            return self::conflict($e);
        } catch (RuntimeException $e) {
            return $e->getMessage() === 'not_found' ? ApiResponse::error('not_found', 'Record not found.', 404) : throw $e;
        }
    }

    /** DELETE event/design-requests/{id} — gone from this list and from Konten's queue. */
    public function destroy(Request $r, string $id): JsonResponse
    {
        if (! self::milikEvent($this->records->find(self::RES, $id))) {
            return ApiResponse::error('not_found', 'Record not found.', 404);
        }
        $base = self::baseVersion($r);
        if ($base === null || ! ctype_digit($base)) {
            return ApiResponse::error('version_required', 'Send the version you last read (If-Match header or "version").', 428);
        }
        try {
            $this->records->delete(self::RES, $id, (int) $base, $this->actor($r)['name']);

            return ApiResponse::ok(['deleted' => true, 'id' => $id]);
        } catch (RecordConflict $e) {
            return self::conflict($e);
        } catch (RuntimeException $e) {
            return $e->getMessage() === 'not_found' ? ApiResponse::error('not_found', 'Record not found.', 404) : throw $e;
        }
    }
}
