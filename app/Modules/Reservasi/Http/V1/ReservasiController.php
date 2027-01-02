<?php

namespace App\Modules\Reservasi\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Reservasi\Services\DanaMasukGate;
use App\Modules\Reservasi\Services\HapusReservasiGate;
use App\Modules\Reservasi\Services\ReservasiAnalytics;
use App\Modules\Reservasi\Services\ReservasiAturan;
use App\Modules\Reservasi\Services\ReservasiBrowse;
use App\Modules\Reservasi\Services\ReservasiConflict;
use App\Modules\Reservasi\Services\ReservasiDanaMasuk;
use App\Modules\Reservasi\Services\ReservasiGuests;
use App\Modules\Reservasi\Services\ReservasiRecords;
use App\Modules\Reservasi\Services\ReservasiState;
use App\Modules\Ticketing\Services\EventNight;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * /api/v1/reservasi — reservations (per-row version = updatedAt), the master
 * blob shared with Service Excellent (content-hash version), photo files and
 * the audit trail. See docs/api/reservasi.md. Every write bumps the global
 * `_ver` so legacy tabs reload instead of reconciling around it.
 */
class ReservasiController
{
    public function __construct(
        private readonly ReservasiState $state,
        private readonly ReservasiRecords $records,
        private readonly ReservasiGuests $guests,
        private readonly ReservasiBrowse $browse,
        private readonly ReservasiAnalytics $ringkas,
        private readonly OfficeAccess $access,
    ) {}

    /**
     * Per-day totals for the Event calendar: `{tanggal, jumlah, pax}` per day, no
     * guest name, phone, table or note. Cancelled / no-show rows are left out, the
     * way the calendar always drew them. Open to module event, which has no other
     * way into Reservasi.
     */
    public function calendarRange(Request $r): JsonResponse
    {
        $d = $r->validate(['dari' => ['required', 'date_format:Y-m-d'], 'sampai' => ['required', 'date_format:Y-m-d']]);
        [$dari, $sampai] = $d['dari'] <= $d['sampai'] ? [$d['dari'], $d['sampai']] : [$d['sampai'], $d['dari']];
        $hari = [];
        foreach ($this->records->list($dari, $sampai) as $x) {
            $st = strtolower(trim((string) ($x['status'] ?? '')));
            if (in_array($st, ['cancelled', 'no-show', 'noshow', 'batal'], true)) {
                continue;
            }
            $tgl = substr((string) ($x['date'] ?? $x['tanggal'] ?? ''), 0, 10);
            if ($tgl === '') {
                continue;
            }
            $hari[$tgl] ??= ['tanggal' => $tgl, 'jumlah' => 0, 'pax' => 0];
            $hari[$tgl]['jumlah']++;
            $hari[$tgl]['pax'] += (int) ($x['pax'] ?? 0);
        }
        ksort($hari);

        return ApiResponse::ok(array_values($hari), ['dari' => $dari, 'sampai' => $sampai]);
    }

    /**
     * Reservations in range, in `created_at` order. `q` (name/phone/table)
     * and `status` (normalised; Cancelled rows drop out unless asked for)
     * narrow it; `vip=1` keeps only VIP rows and `idPrefix=` only ids
     * starting with it (the Marketing VIP orphan sweep); `page`/`perPage`
     * cut it in Recap display order (date+time, stable) with `meta.total`
     * counting every match. Without the new params the answer is exactly
     * what it always was: every row.
     */
    public function index(Request $r): JsonResponse
    {
        $f = $r->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'], 'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
            'q' => ['nullable', 'string', 'max:200'], 'status' => ['nullable', 'string', 'max:32'],
            'vip' => ['nullable', 'boolean'], 'idPrefix' => ['nullable', 'string', 'max:64'],
            'arsip' => ['nullable', 'boolean'], 'urut' => ['nullable', 'in:asc,desc'],
        ]);
        $sempit = ($f['vip'] ?? null) !== null || ($f['idPrefix'] ?? null) !== null
            || ($f['arsip'] ?? null) !== null || ($f['urut'] ?? null) !== null;
        if (($f['page'] ?? null) === null && ($f['perPage'] ?? null) === null
            && ($f['q'] ?? null) === null && ($f['status'] ?? null) === null && ! $sempit) {
            $rows = $this->records->list($f['from'] ?? null, $f['to'] ?? null);

            return ApiResponse::ok($rows, ['total' => count($rows), 'ver' => $this->state->ver()]);
        }
        $found = $this->browse->filterReservations($f['from'] ?? null, $f['to'] ?? null, $f['q'] ?? null, $f['status'] ?? null);
        $rows = $found['rows'];
        if (($f['vip'] ?? null) !== null) {
            $rows = array_values(array_filter($rows,
                fn ($x) => is_array($x) && ! empty($x['vip'])));
        }
        if (($f['idPrefix'] ?? null) !== null && $f['idPrefix'] !== '') {
            $rows = array_values(array_filter($rows,
                fn ($x) => is_array($x) && str_starts_with((string) ($x['id'] ?? ''), (string) $f['idPrefix'])));
        }
        if (filter_var($f['arsip'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $rows = $this->browse->archiveRows($rows, ReservasiBrowse::today());
        }
        $meta = ['total' => count($rows), 'ver' => $this->state->ver()];
        if (($f['status'] ?? null) !== null) {
            $meta['batal'] = $found['batal'];
        }
        if (($f['page'] ?? null) !== null || ($f['perPage'] ?? null) !== null) {
            $ordered = $this->browse->sortDisplay($rows);
            if (($f['urut'] ?? null) === 'desc') {
                $ordered = array_reverse($ordered);
            }
            $cut = $this->browse->page($ordered, $f['page'] ?? null, $f['perPage'] ?? null);
            $meta['total'] = $cut['total'];
            $meta['page'] = $cut['page'];
            $meta['perPage'] = $cut['perPage'];

            return ApiResponse::ok($cut['rows'], $meta);
        }

        return ApiResponse::ok($rows, $meta);
    }

    /**
     * The Recap CSV (exportCSV()): same columns in the same order, BOM'd for
     * Excel. Same filters as the list; paging is ignored — the export always
     * covers every matching row, in display order. READ-ONLY.
     */
    public function export(Request $r): Response
    {
        $f = $r->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:200'], 'status' => ['nullable', 'string', 'max:32'],
        ]);
        $found = $this->browse->filterReservations($f['from'] ?? null, $f['to'] ?? null, $f['q'] ?? null, $f['status'] ?? null);
        $csv = $this->browse->exportCsv(
            $this->browse->sortDisplay($found['rows']),
            ReservasiBrowse::tableFloors($this->records->master()['value'] ?? []));

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="reservasi_laksamana_'.ReservasiBrowse::today().'.csv"',
        ]);
    }

    /**
     * Cheap poll guard for the dashboard map tab: the global `_ver`
     * counter, one indexed settings read, never a blob scan. The client
     * GETs this every tick and skips its window pull while `ver` is
     * unchanged; any failure falls back to the full pull. The window
     * params are validated (422 on bad dates, like the list) so the
     * client can pass its current filter straight through — but the
     * counter is GLOBAL: a write outside the window costs one redundant
     * fetch, never a stale screen (no window-scoped counter exists;
     * reservations only index `tanggal`, `status`, `phone`, `updated_at`
     * separately). READ-ONLY.
     */
    public function ver(Request $r): JsonResponse
    {
        $r->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:200'], 'status' => ['nullable', 'string', 'max:32'],
        ]);

        return ApiResponse::ok(['ver' => $this->state->ver()]);
    }

    public function show(string $id): JsonResponse
    {
        $row = $this->records->find($id);

        return $row ? self::withVersion($row) : self::notFound();
    }

    /** Body = the reservation (app fields); `id` optional. Inline `data:` photos are moved to files. */
    /** Ticketed events that close floors on a date (the form warns before saving). */
    public function eventClosures(Request $r, EventNight $nights): JsonResponse
    {
        $date = $r->validate(['date' => ['required', 'date_format:Y-m-d']])['date'];

        return ApiResponse::ok($nights->on($date));
    }

    public function store(Request $r): JsonResponse
    {
        $row = $r->json()->all();
        unset($row['_audit']);
        if ($row === [] || array_is_list($row)) {
            return ApiResponse::error('validation_failed', 'The body must be a JSON object.', 422);
        }
        $row = self::scrubRow($row);
        if ($bad = self::rowError($row)) {
            return $bad;
        }
        $row['id'] = isset($row['id']) && is_string($row['id']) && $row['id'] !== '' ? substr($row['id'], 0, 64) : 'r'.base_convert((string) (int) (microtime(true) * 1000), 10, 36).bin2hex(random_bytes(3));

        if (! empty($row['vip']) && ! $this->maySetVip($r, $row)) {
            return self::vipForbidden();
        }

        return $this->write(fn () => $this->records->put($row, null, false, $this->reservationAudit($r, $row['id']), $this->pengatur($r)), 201);
    }

    public function update(Request $r, string $id): JsonResponse
    {
        return $this->replace($r, $id, false);
    }

    public function patch(Request $r, string $id): JsonResponse
    {
        return $this->replace($r, $id, true);
    }

    private function replace(Request $r, string $id, bool $merge): JsonResponse
    {
        $body = $r->json()->all();
        unset($body['_audit']);
        if (isset($body['id']) && (string) $body['id'] !== $id) {
            return ApiResponse::error('validation_failed', 'The id in the body does not match the URL.', 422);
        }
        if (($v = self::version($r)) === null) {
            return self::versionRequired();
        }
        $cur = $this->records->find($id);
        if (! $cur) {
            return self::notFound();
        }
        $body = self::scrubRow($body);
        if ($bad = self::rowError($body)) {
            return $bad;
        }
        if ($merge && $this->danaMasukOnly($r) && ($bad = DanaMasukGate::rejectedFields($body, $cur['row'])) !== []) {
            return ApiResponse::error('forbidden',
                'Through Cashier / Finance only the DP and transfer fields of a reservation can be changed.',
                403, ['fields' => $bad]);
        }
        $row = ['id' => $id] + ($merge ? array_replace($cur['row'], $body) : $body);

        if (! array_key_exists('vip', $row) && isset($cur['row']['vip'])) {
            $row['vip'] = $cur['row']['vip'];
        }
        if (empty($row['vip']) !== empty($cur['row']['vip']) && ! $this->maySetVip($r, $row)) {
            return self::vipForbidden();
        }

        return $this->write(fn () => $this->records->put($row, (int) $v, true, $this->reservationAudit($r, $id), $this->pengatur($r)));
    }

    public function destroy(Request $r, string $id): JsonResponse
    {
        if (! $this->mayDelete($r)) {
            return ApiResponse::error('forbidden', 'Deleting a reservation needs the Hapus Reservasi permission (master.perms.inputDelete).', 403);
        }
        if (($v = self::version($r)) === null) {
            return self::versionRequired();
        }

        return $this->write(fn () => $this->records->delete($id, (int) $v, $this->reservationAudit($r, $id)) ? ['deleted' => true] : null);
    }

    public function master(): JsonResponse
    {
        $m = $this->records->master();

        return ApiResponse::ok($m['value'], ['version' => $m['version']], 200, ['ETag' => '"'.$m['version'].'"']);
    }

    /** Body {value: {...}} — the whole master blob (tables, reviews, feedbacks, …). If-Match = its version. */
    public function putMaster(Request $r): JsonResponse
    {
        $v = self::version($r);
        if ($v === null) {
            return self::versionRequired();
        }

        return $this->write(function () use ($r, $v) {
            $m = $this->records->putMaster($r->json('value'), $v);

            return ['__version' => $m['version'], 'value' => $m['value']];
        });
    }

    /** One master section, versioned by its own content so two screens never contend. */
    public function section(Request $r, string $section): JsonResponse
    {
        if ($bad = self::badSection($section)) {
            return $bad;
        }
        if ($this->danaMasukOnly($r) && ! in_array($section, DanaMasukGate::SECTIONS, true)) {
            return ApiResponse::error('module_not_granted', 'Your account has no access to module [reservasi|service_excellent].', 403);
        }
        $value = $this->records->section($section);
        $version = ReservasiRecords::version($value);

        return ApiResponse::ok($value, ['version' => $version, 'ver' => $this->state->ver()], 200, ['ETag' => '"'.$version.'"']);
    }

    /**
     * One request for several master sections, each with its own version so
     * writes keep using If-Match per section (#389).
     */
    public function sections(Request $r): JsonResponse
    {
        $raw = $r->query('names');
        $names = is_string($raw)
            ? array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), fn ($name) => $name !== ''))) : [];
        if ($names === [] || count($names) > 30) {
            return ApiResponse::error('validation_failed', 'Send names=a,b,c (1-30 master sections).', 422);
        }
        foreach ($names as $name) {
            if ($bad = self::badSection($name)) {
                return $bad;
            }
        }
        if ($this->danaMasukOnly($r) && array_diff($names, DanaMasukGate::SECTIONS) !== []) {
            return ApiResponse::error('module_not_granted', 'Your account has no access to module [reservasi|service_excellent].', 403);
        }
        $values = $this->records->sections($names);
        $out = [];
        foreach ($names as $name) {
            $value = $values[$name];
            $out[$name] = ['value' => $value, 'version' => ReservasiRecords::version($value)];
        }

        return ApiResponse::ok((object) $out, ['ver' => $this->state->ver()]);
    }

    /** Body {value: …}; `null` removes the section. If-Match = that section's version. */
    public function putSection(Request $r, string $section): JsonResponse
    {
        if ($bad = self::badSection($section)) {
            return $bad;
        }
        if (($v = self::version($r)) === null) {
            return self::versionRequired();
        }
        $body = $r->json()->all();
        if (! array_key_exists('value', $body)) {
            return ApiResponse::error('validation_failed', 'Send {"value": …}.', 422);
        }

        if ($section === ReservasiRecords::PUBLIC_CLOSURES) {
            // Any Reservasi user may set public closures (owner, Nov 2026), not only admins.
            $r->validate([
                'value' => ['present', 'array', 'list', 'max:100'],
                'value.*' => ['required', 'array:from,to'],
                'value.*.from' => ['required', 'date_format:Y-m-d\\TH:i'],
                'value.*.to' => ['required', 'date_format:Y-m-d\\TH:i', 'after:value.*.from'],
            ]);
        }

        if ($section !== ReservasiAturan::SECTION) {
            return $this->write(fn () => $this->records->putSection($section, $body['value'], $v));
        }
        if (! $this->pengatur($r)) {
            return ApiResponse::error('forbidden', 'Hanya admin Reservasi yang boleh mengubah aturan reservasi.', 403);
        }
        $r->validate(ReservasiAturan::validasi());

        return $this->write(function () use ($r, $section, $body, $v) {
            $out = $this->records->putSection($section, $body['value'], $v);
            $this->records->logAudit('Ubah Aturan Reservasi', json_encode($body['value']), $this->actor($r));

            return $out;
        });
    }

    /** Replace one review / feedback / waitlist item without touching its neighbours. */
    public function putItem(Request $r, string $section, string $id): JsonResponse
    {
        if ($bad = self::badItemSection($section) ?? self::badItemId($id)) {
            return $bad;
        }
        if (($v = self::version($r)) === null) {
            return self::versionRequired();
        }
        $value = $r->json('value');
        if (! is_array($value) || array_is_list($value) || ! isset($value['id']) || (string) $value['id'] !== $id) {
            return ApiResponse::error('validation_failed', 'Send {"value": {…}} with its id matching the URL.', 422);
        }

        return $this->write(fn () => $this->records->putItem($section, $id, $value, $v));
    }

    public function deleteItem(Request $r, string $section, string $id): JsonResponse
    {
        if ($bad = self::badItemSection($section) ?? self::badItemId($id)) {
            return $bad;
        }
        if (($v = self::version($r)) === null) {
            return self::versionRequired();
        }

        return $this->write(fn () => $this->records->deleteItem($section, $id, $v));
    }

    /**
     * The newest 500 audit entries, newest first. `q` narrows them the way
     * the Audit Log search box does (user, role, action, detail);
     * `page`/`perPage` cut them with `meta.total` counting every match.
     * Without the new params the answer is exactly what it always was.
     * Audit has no status dimension: auditCocok() searches text only.
     */
    public function audit(Request $r): JsonResponse
    {
        $f = $r->validate([
            'page' => ['nullable', 'integer', 'min:1'], 'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
            'q' => ['nullable', 'string', 'max:200'],
        ]);
        if (($f['page'] ?? null) === null && ($f['perPage'] ?? null) === null && ($f['q'] ?? null) === null) {
            return ApiResponse::ok($this->state->readAudit());
        }
        $list = $this->browse->filterAudit($f['q'] ?? null);
        $meta = ['total' => count($list)];
        if (($f['page'] ?? null) !== null || ($f['perPage'] ?? null) !== null) {
            $cut = $this->browse->page($list, $f['page'] ?? null, $f['perPage'] ?? null);
            $meta['total'] = $cut['total'];
            $meta['page'] = $cut['page'];
            $meta['perPage'] = $cut['perPage'];

            return ApiResponse::ok($cut['rows'], $meta);
        }

        return ApiResponse::ok($list, $meta);
    }

    /**
     * Guest summary over the whole history (G-07): the legacy `ringkasTamu`
     * shape ({sebelum, tamu}) inside the v1 envelope, so the windowed Vue
     * client can merge it with its own rows exactly like the old screen did
     * (profilGabung). `before` bounds the history (twin of legacy `sebelum`);
     * without it every dated row counts. `phone` narrows the map to that one
     * number (normalised the legacy way); an unparseable phone matches nothing.
     */
    public function guestSummary(Request $r): JsonResponse
    {
        $f = $r->validate([
            'before' => ['nullable', 'date_format:Y-m-d'],
            'phone' => ['nullable', 'string', 'max:64'],
        ]);
        $out = $this->guests->summary($f['before'] ?? null, $f['phone'] ?? null);

        return ApiResponse::ok(
            ['sebelum' => $out['sebelum'], 'tamu' => (object) $out['tamu']],
            ['ver' => $this->state->ver()]
        );
    }

    /**
     * Period performance + whole-range summary for the Analitik screen
     * (api#311): the numbers performaPeriode() + ringkasKeseluruhan()
     * compute in the browser, so the client no longer pulls the whole table.
     * harian needs date=YYYY-MM-DD, bulanan date=YYYY-MM. `label` echoes the
     * input (the client formats it); `meta.ver` is the global version.
     * READ-ONLY.
     */
    public function analytics(Request $r): JsonResponse
    {
        $f = $r->validate([
            'mode' => ['required', 'in:harian,bulanan'],
            'date' => ['required', 'string', 'max:10'],
        ]);
        $mode = $f['mode'];
        $date = trim($f['date']);
        $ok = $mode === 'bulanan'
            ? (bool) preg_match('/^\d{4}-\d{2}$/', $date) && checkdate((int) substr($date, 5, 2), 1, (int) substr($date, 0, 4))
            : (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) !== false;
        if (! $ok) {
            return ApiResponse::error('validation_failed',
                $mode === 'bulanan' ? 'Send date as YYYY-MM.' : 'Send date as YYYY-MM-DD.', 422);
        }
        $out = $this->ringkas->period($mode, $date);

        return ApiResponse::ok($out, ['ver' => $this->state->ver()]);
    }

    /**
     * One page of the Dana Masuk table (one row per transfer) with the numbers
     * its cards and tabs show. `from`/`to` pick the window on the BOOKING date
     * (what the screen always loaded); `basis`, `bank`, `status`, `q` and `tab`
     * work on the transfers inside it. READ-ONLY.
     */
    public function danaMasuk(Request $r): JsonResponse
    {
        $f = $r->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'basis' => ['nullable', 'in:reservasi,masuk'], 'tab' => ['nullable', 'in:perlu,sudah,tolak'],
            'status' => ['nullable', 'in:semua,belumScan,selisih'],
            'bank' => ['nullable', 'string', 'max:100'], 'q' => ['nullable', 'string', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'], 'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $out = ReservasiDanaMasuk::susun($this->records->list($f['from'] ?? null, $f['to'] ?? null), $f);
        $hal = $this->browse->page($out['rows'],
            isset($f['page']) ? (int) $f['page'] : null,
            isset($f['perPage']) ? (int) $f['perPage'] : null);
        unset($out['rows']);

        return ApiResponse::ok($hal['rows'], [
            'total' => $hal['total'], 'page' => $hal['page'], 'perPage' => $hal['perPage'],
            ...$out, 'ver' => $this->state->ver(),
        ]);
    }

    /**
     * Every DP instalment in range, flattened like the old muatDp (api#311):
     * KompasBri matches these against the BRI statement without pulling the
     * whole table. The range picks the transfer date OR the reservation date
     * and keeps instalments without a transfer date (twin of dpsBulan());
     * without bounds every instalment counts. READ-ONLY.
     */
    public function dps(Request $r): JsonResponse
    {
        $f = $r->validate([
            'tfFrom' => ['nullable', 'date_format:Y-m-d'],
            'tfTo' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $rows = $this->ringkas->dps($f['tfFrom'] ?? null, $f['tfTo'] ?? null);

        return ApiResponse::ok($rows, ['total' => count($rows), 'ver' => $this->state->ver()]);
    }

    /** An action that belongs to no reservation row (settings, roles, targets, …). */
    public function storeAudit(Request $r): JsonResponse
    {
        return $this->write(function () use ($r) {
            $action = $r->json('action');
            $detail = $r->json('detail', '');
            $res = $r->json('res');
            if (! is_string($action) || trim($action) === '' || ! is_string($detail) || (! is_null($res) && ! is_string($res))) {
                throw new RuntimeException('Send {action, detail?, res?} with a non-empty action.');
            }
            $row = $this->records->logAudit($action, $detail, $this->actor($r), $res === '' ? null : $res);

            return ['__value' => $row, 'ver' => $this->state->ver()];
        }, 201);
    }

    public function file(string $key): JsonResponse
    {
        return ApiResponse::ok($this->state->getFile($key));
    }

    /** Body {data: "data:…"} — empty deletes the file. */
    public function putFile(Request $r, string $key): JsonResponse
    {
        try {
            $out = $this->state->putFileV1(['key' => $key, 'data' => (string) $r->json('data', '')]);
        } catch (RuntimeException $e) {
            return ApiResponse::error('invalid_request', $e->getMessage(), 422);
        }

        return ApiResponse::ok($out, ['ver' => $this->state->ver()]);
    }

    // ───────────────────────────── row validation ──

    /**
     * Reservation row allowlist for V1 writes (store + PUT/PATCH).
     *
     * The complete legal key set, taken as the union of keys over all
     * 2.773 stored rows of lakk5493_db_reservasi.reservations on
     * 2026-11-04 (the `data` column is schemaless JSON, so this list IS
     * the schema): identity/schedule (id, name, phone, date, time),
     * seating (table, sharing, category, pax, actualPax), requests
     * (foodReq, drinkReq, docReqData, docReqName), money (dps[] plus the
     * flat dp* mirrors and the flat tf* transfer mirrors the Dana Masuk
     * screen writes), presence (arrivals[], checkinAt/leftAt),
     * followups[], the status flow (status, cancelReason, autoClosed,
     * datangDiasumsikan, izinTumpang, lunas), provenance (source,
     * picType, picName, member, memberNo, notes, vip, createdBy) and the
     * server-managed echo (createdAt, updatedAt, log — put() recomputes
     * the stamps and prepends the audit entry, so an echoed value never
     * sticks).
     *
     * Unknown top-level keys are STRIPPED, not 422: V1 writers echo back
     * the rows they read (the old Office round-trips the whole row,
     * including spoofable `user`/`role` that the token actor already
     * overrides — ReservasiScreensV1Test pins that 201), so a hard
     * error would turn every foreign key into a write outage while the
     * strip already guarantees only known keys persist. Wrong scalar
     * types and oversized inline photos ARE 422: they corrupt the shared
     * row every reader parses.
     */
    private const ROW_KEYS = [
        'id', 'name', 'phone', 'date', 'time', 'timeEnd', 'table', 'sharing', 'category',
        'pax', 'actualPax', 'foodReq', 'drinkReq', 'docReqData', 'docReqName',
        'dps', 'dpStatus', 'dpMethod', 'dpAmount', 'dpProofData', 'dpProofName',
        'tfAmount', 'tfAt', 'tfBank', 'tfBy', 'tfDate', 'tfName', 'tfNote',
        'tfOcrAt', 'tfOcrText', 'tfSource', 'tfStatus', 'tfTime',
        'arrivals', 'checkinAt', 'leftAt', 'followups', 'status', 'cancelReason',
        'autoClosed', 'datangDiasumsikan', 'izinTumpang', 'lunas', 'tanpaDpAlasan',
        'source', 'picType', 'picName', 'member', 'memberNo', 'notes', 'vip',
        'createdBy', 'createdAt', 'updatedAt', 'log',
    ];

    /** Must be int (legacy rows and tests also carry 0/1 ints for these). */
    private const ROW_INT_KEYS = [
        'pax', 'actualPax', 'checkinAt', 'leftAt', 'createdAt', 'updatedAt',
        'dpAmount', 'tfAmount', 'tfAt', 'tfOcrAt',
    ];

    /** bool, with the 0/1 ints the legacy rows and tests carry accepted. */
    private const ROW_BOOL_KEYS = [
        'sharing', 'member', 'vip', 'autoClosed', 'lunas',
        'datangDiasumsikan', 'izinTumpang',
    ];

    /** Must be JSON lists whose items are objects (rows, instalments, …). */
    private const ROW_LIST_KEYS = ['dps', 'arrivals', 'followups', 'log'];

    /** Inline `data:` photos live only in these fields (row + dps items). */
    private const ROW_PHOTO_KEYS = ['dpProofData', 'docReqData'];

    /**
     * Largest inline photo a V1 write may carry: 15 MiB of data-URL. No
     * stored row carries an inline photo (all are externalised to @f:
     * files — the longest photo-ish string in the fixtures is a 47-char
     *
     * @f: ref), so the 15 MB default stands; fixtures-max + 25% does
     * not apply.
     */
    private const MAX_PHOTO_BYTES = 15728640;

    /** Drop every key outside ROW_KEYS. */
    private static function scrubRow(array $row): array
    {
        return array_intersect_key($row, array_flip(self::ROW_KEYS));
    }

    /** 422 validation_failed for wrong types or oversized photos, else null. */
    private static function rowError(array $row): ?JsonResponse
    {
        foreach ($row as $key => $value) {
            if ($value === null) {
                continue; // legacy rows carry null tf*/checkinAt/izinTumpang/…
            }
            if (in_array($key, self::ROW_INT_KEYS, true)) {
                if (! is_int($value)) {
                    return self::rowTypeError($key, 'an integer');
                }

                continue;
            }
            if (in_array($key, self::ROW_BOOL_KEYS, true)) {
                if (! is_bool($value) && ! is_int($value)) {
                    return self::rowTypeError($key, 'a boolean');
                }

                continue;
            }
            if (in_array($key, self::ROW_LIST_KEYS, true)) {
                if (! is_array($value) || ($value !== [] && ! array_is_list($value))) {
                    return self::rowTypeError($key, 'a list');
                }
                foreach ($value as $item) {
                    if (! is_array($item) || array_is_list($item)) {
                        return self::rowTypeError($key, 'a list of objects');
                    }
                }

                continue;
            }
            if (! is_string($value)) {
                return self::rowTypeError($key, 'a string');
            }
            if ($key === 'tanpaDpAlasan' && mb_strlen($value) > 200) {
                return self::rowTypeError($key, 'at most 200 characters');
            }
            // Seat-until time set in the booking form (owner, Dec 2026): "" or HH:MM.
            if ($key === 'timeEnd' && $value !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $value) !== 1) {
                return self::rowTypeError($key, 'a time HH:MM');
            }
        }
        foreach (self::ROW_PHOTO_KEYS as $key) {
            if (isset($row[$key]) && is_string($row[$key]) && strlen($row[$key]) > self::MAX_PHOTO_BYTES) {
                return self::rowTooLarge($key);
            }
        }
        foreach ($row['dps'] ?? [] as $item) {
            if (! is_array($item)) {
                continue; // reported as a list-of-objects error above
            }
            if (array_key_exists('proofData', $item) && ! is_string($item['proofData'])) {
                return self::rowTypeError('dps[].proofData', 'a string');
            }
            if (isset($item['proofData']) && is_string($item['proofData']) && strlen($item['proofData']) > self::MAX_PHOTO_BYTES) {
                return self::rowTooLarge('dps[].proofData');
            }
        }

        return null;
    }

    private static function rowTypeError(string $key, string $want): JsonResponse
    {
        return ApiResponse::error('validation_failed', "The field `$key` must be $want.", 422, ['field' => $key]);
    }

    private static function rowTooLarge(string $key): JsonResponse
    {
        return ApiResponse::error('validation_failed', "The photo in `$key` must be at most 15 MiB.", 422, ['field' => $key]);
    }

    // ─────────────────────────── helpers ──

    private function write(\Closure $fn, int $status = 200): JsonResponse
    {
        try {
            $out = $fn();
        } catch (ReservasiConflict $e) {
            return match ($e->getMessage()) {
                'exists' => ApiResponse::error('already_exists', 'A reservation with this id already exists.', 409),
                'missing' => self::notFound(),
                default => ApiResponse::error('version_conflict', 'Changed by someone else. Reload and apply your change again.', 409, ['current' => is_array($e->current) && isset($e->current['row']) ? $e->current['row'] : $e->current]),
            };
        } catch (RuntimeException $e) {
            return ApiResponse::error('invalid_request', $e->getMessage(), 422);
        }
        if ($out === null) {
            return self::notFound();
        }
        if (isset($out['__value'])) {
            return ApiResponse::ok($out['__value'], ['ver' => $out['ver']], $status);
        }
        if (isset($out['__version'])) {
            return ApiResponse::ok($out['value'], ['version' => $out['__version']], $status, ['ETag' => '"'.$out['__version'].'"']);
        }
        if (array_key_exists('value', $out) && isset($out['version'])) {
            return ApiResponse::ok($out['value'], ['version' => $out['version']], $status, ['ETag' => '"'.$out['version'].'"']);
        }
        if (isset($out['deleted'], $out['version'])) {
            return ApiResponse::ok(['deleted' => true], ['version' => $out['version']], $status, ['ETag' => '"'.$out['version'].'"']);
        }

        return isset($out['row']) ? self::withVersion($out, $status) : ApiResponse::ok($out, [], $status);
    }

    /** The acting User always comes from the token, never from the body. */
    /**
     * True when the caller came in through the Dana Masuk door only: it holds
     * cashier/finance but neither reservasi nor service_excellent (G-14).
     */
    /** Module admins of reservasi count as `admin`, as the old SSO did (deploy/reservasi:3683). */
    private function mayDelete(Request $r): bool
    {
        return $this->mayEdit($r, HapusReservasiGate::ROW);
    }

    /** The actor when they may set the booking rules and pass a DP-required day, else null. */
    private function pengatur(Request $r): ?array
    {
        return $this->mayEdit($r, ReservasiAturan::PERM_ROW) ? $this->actor($r) : null;
    }

    private static function vipForbidden(): JsonResponse
    {
        return ApiResponse::error('forbidden', 'Hanya Admin dan Manager Reservasi yang boleh mengubah status VIP.', 403);
    }

    private function maySetVip(Request $r, array $row): bool
    {
        if (in_array($this->reservationRole($r), ['admin', 'manager'], true)) {
            return true;
        }
        // Keep Marketing's existing table lock for a real VIP booking.
        $id = $row['id'];
        if (empty($row['vip']) || ! str_starts_with($id, 'vip-')
            || ! $this->access->hasModule((string) $r->user()->getKey(), 'marketing')) {
            return false;
        }
        $vip = app(\App\Modules\Marketing\Services\MarketingState::class)->vipById(substr($id, 4));

        return $vip !== null && ($vip['tanggal'] ?? null) === ($row['date'] ?? '');
    }

    private function mayEdit(Request $r, string $row): bool
    {
        return HapusReservasiGate::allowed($this->reservationRole($r), ($this->state->readMaster() ?? [])['perms'] ?? null, $row);
    }

    private function reservationRole(Request $r): string
    {
        $user = $r->user();
        $id = (string) $user->getKey();
        if ($this->access->isModuleAdmin($id, 'reservasi')) {
            $role = 'admin';
        } else {
            $role = $this->state->role($id, (string) ($user->name ?? ''));
            if ($role === '' && $this->access->hasModule($id, 'marketing')) {
                $role = 'marketing';
            }
        }

        return $role;
    }

    private function danaMasukOnly(Request $r): bool
    {
        $id = (string) $r->user()->getKey();

        return ! $this->access->hasModule($id, 'reservasi') && ! $this->access->hasModule($id, 'service_excellent');
    }

    private function actor(Request $r): array
    {
        $user = $r->user();

        return ['id' => (string) $user->getKey(), 'name' => (string) $user->name];
    }

    /** Optional `_audit: {action, detail?}` on a reservation write. */
    private function reservationAudit(Request $r, string $res): ?array
    {
        $raw = $r->json('_audit');
        if ($raw === null) {
            return null;
        }
        $action = is_array($raw) ? ($raw['action'] ?? null) : null;
        $detail = is_array($raw) ? ($raw['detail'] ?? '') : '';
        if (! is_string($action) || trim($action) === '' || ! is_string($detail)) {
            throw new RuntimeException('_audit must be {action, detail?} with a non-empty action.');
        }

        return $this->state->auditEntry($action, $detail, $this->actor($r), $res);
    }

    private static function badSection(string $section): ?JsonResponse
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9_]{0,40}$/', $section)
            ? null
            : ApiResponse::error('validation_failed', 'Unknown master section.', 422);
    }

    private static function badItemSection(string $section): ?JsonResponse
    {
        return in_array($section, ReservasiRecords::ITEM_SECTIONS, true)
            ? null
            : ApiResponse::error('not_found', 'Not found.', 404);
    }

    /** The id also becomes a photo filename, so keep it short and printable. */
    private static function badItemId(string $id): ?JsonResponse
    {
        return strlen($id) <= 64 && ! preg_match('/[\x00-\x1F\x7F]/', $id)
            ? null
            : ApiResponse::error('validation_failed', 'The item id must be at most 64 printable characters.', 422);
    }

    private static function withVersion(array $row, int $status = 200): JsonResponse
    {
        return ApiResponse::ok($row['row'], ['version' => $row['version']], $status, ['ETag' => '"'.$row['version'].'"']);
    }

    private static function version(Request $r): ?string
    {
        $h = $r->header('If-Match');
        $v = is_string($h) && $h !== '' ? trim($h, ' "W/') : $r->query('version');

        return is_string($v) && $v !== '' ? $v : null;
    }

    private static function versionRequired(): JsonResponse
    {
        return ApiResponse::error('version_required', 'Send the version you edited as If-Match (or ?version=).', 428);
    }

    private static function notFound(): JsonResponse
    {
        return ApiResponse::error('not_found', 'Not found.', 404);
    }
}
