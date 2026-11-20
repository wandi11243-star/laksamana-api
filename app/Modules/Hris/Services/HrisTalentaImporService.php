<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisPeriode;
use App\Modules\Hris\Models\HrisRosterEvent;
use App\Modules\Hris\Models\HrisRosterSimpan;
use App\Modules\Jadwal\Services\JadwalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Import orchestration; parsing, policy, and durable saga state are separate seams. */
final class HrisTalentaImporService
{
    /** Request-scoped placement snapshot; reset for every public operation. */
    private array $placement = [];

    /** Request-scoped safety facts, freshly queried for each operation. */
    private array $blocked = [];

    public function __construct(private readonly JadwalService $jadwal, private readonly HrisTalentaXlsx $xlsx,
        private readonly HrisPenempatanTanggal $penempatan) {}

    public function preview(string $path, array $actor, HrisLingkup $scope): array
    {
        $this->placement = [];
        $this->blocked = [];
        $parsed = $this->xlsx->parse($path);
        $sourceCellCount = array_sum(array_map(fn ($person) => count(array_filter($person['cells'], fn ($cell) => empty($cell['kosong']))), $parsed['people']));
        if ($sourceCellCount > 5000) {
            throw new HrisError('validation_failed', 'Satu file impor dibatasi maksimum 5.000 sel sumber yang berisi shift.', 422);
        }
        $users = app(AccountRepository::class)->allUsers();
        $dates = [];
        foreach ($parsed['people'] as $person) {
            foreach ($person['cells'] as $cell) {
                if (empty($cell['kosong'])) {
                    $dates[] = $cell['tanggal'];
                }
            }
        }
        $this->primePlacement(array_column(array_filter($users, fn ($u) => (int) ($u['active'] ?? 0) === 1), 'id'), $dates);
        $byTalenta = [];
        $byName = [];
        foreach ($users as $user) {
            $id = trim((string) ($user['id'] ?? ''));
            if ($id === '' || (int) ($user['active'] ?? 0) !== 1) {
                continue;
            }
            $talenta = trim((string) ($user['talenta_id'] ?? ''));
            if ($talenta !== '') {
                $byTalenta[$talenta][] = $user;
            }
            $name = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) ($user['name'] ?? ''))));
            if ($name !== '') {
                $byName[$name][] = $user;
            }
        }
        $shiftDefs = array_map(fn ($def) => (array) $def, (array) ($this->jadwal->setting()->shifts ?? []));
        $sourceIds = array_column($parsed['people'], 'talenta_id');
        $sourceCodes = [];
        foreach ($parsed['people'] as $sourcePerson) {
            foreach ($sourcePerson['cells'] as $sourceCell) {
                if (empty($sourceCell['kosong'])) {
                    $sourceCodes[] = (string) $sourceCell['shift_sumber'];
                }
            }
        }
        $sourceCodes = array_values(array_unique($sourceCodes));
        $savedMappings = DB::connection('core')->table('hris_roster_impor_pemetaan')->get();
        $employeeMappings = [];
        $shiftMappings = [];
        foreach ($savedMappings as $mapping) {
            if ($mapping->jenis === 'KARYAWAN' && in_array($mapping->kunci_sumber, $sourceIds, true)) {
                $employeeMappings[$mapping->kunci_sumber] = $mapping->nilai_target;
            } elseif ($mapping->jenis === 'SHIFT' && in_array($mapping->kunci_sumber, $sourceCodes, true)) {
                $shiftMappings[$mapping->kunci_sumber] = $mapping->nilai_target;
            }
        }
        $rows = [];
        $issues = [];
        $isHr = $this->isImporterAdmin($actor);
        foreach ($parsed['people'] as $person) {
            $exact = $byTalenta[$person['talenta_id']] ?? [];
            $nameKey = mb_strtolower(preg_replace('/\s+/u', ' ', $person['nama']));
            $named = $byName[$nameKey] ?? [];
            $mappedUserId = $employeeMappings[$person['talenta_id']] ?? null;
            $mappedUser = $mappedUserId === null ? null : collect($users)->first(fn ($candidate) => (string) $candidate['id'] === (string) $mappedUserId
                && (int) ($candidate['active'] ?? 0) === 1);
            $user = $mappedUserId !== null ? $mappedUser : (count($exact) === 1 ? $exact[0] : (count($exact) === 0 && count($named) === 1 ? $named[0] : null));
            $identityConflict = $mappedUser === null && (count($exact) > 1 || ($exact !== [] && count($named) === 1 && $named[0]['id'] !== ($exact[0]['id'] ?? null)));
            if ($identityConflict) {
                $user = null;
            }
            $rawCells = array_values(array_filter($person['cells'], fn ($cell) => ! ($cell['kosong'] ?? false)));
            if ($user) {
                $inScope = false;
                foreach ($rawCells as $source) {
                    $division = $this->divisionOn((string) $user['id'], $source['tanggal']);
                    if ($division !== null && $this->allowed($actor, $scope, $division, $source['tanggal'])) {
                        $inScope = true;
                        break;
                    }
                }
                // Keep source rows for HR review. For heads the workbook itself is
                // their source of truth; no account identity is exposed until a
                // date-specific mapping has been authorised.
                if (! $inScope && ! $isHr) {
                    $user = null;
                }
            } elseif (! $isHr) {
                $issues[] = ['kode' => 'ADA_DATA_BELUM_DIPETAKAN'];
            }
            if ($identityConflict) {
                $issues[] = $isHr ? ['kode' => 'IDENTITAS_BERTENTANGAN', 'talenta_id' => $person['talenta_id']] : ['kode' => 'ADA_DATA_BELUM_DIPETAKAN'];
            } elseif (! $user) {
                $issues[] = $isHr ? ['kode' => 'KARYAWAN_BELUM_DIPETAKAN', 'talenta_id' => $person['talenta_id'], 'nama' => $person['nama']] : ['kode' => 'ADA_DATA_BELUM_DIPETAKAN'];
            }
            $cells = [];
            $noChangeDates = [];
            foreach ($person['cells'] as $cell) {
                if (! empty($cell['kosong'])) {
                    continue;
                }
                if (! ($cell['shift_sumber_valid'] ?? false)) {
                    if ($isHr) {
                        $issues[] = ['kode' => 'SHIFT_SUMBER_TIDAK_SESUAI', 'talenta_id' => $person['talenta_id'], 'tanggal' => $cell['tanggal'], 'shift_sumber' => $cell['shift_sumber']];
                    } else {
                        $issues[] = ['kode' => 'ADA_DATA_BELUM_DIPETAKAN'];
                    }

                    continue;
                }
                $kode = (string) ($shiftMappings[$cell['shift_sumber']] ?? '');
                $def = $shiftDefs[$kode] ?? null;
                if ($kode === '' || ! is_array($def)) {
                    if ($isHr) {
                        $issues[] = ['kode' => 'SHIFT_BELUM_DIPETAKAN', 'talenta_id' => $person['talenta_id'], 'tanggal' => $cell['tanggal'], 'shift_sumber' => $cell['shift_sumber']];
                    } else {
                        $issues[] = ['kode' => 'ADA_DATA_BELUM_DIPETAKAN'];
                    }

                    continue;
                }
                $start = $cell['mulai'];
                $end = $cell['selesai'];
                $nonwork = in_array($cell['shift_sumber'], ['d', 'NH'], true);
                if ($nonwork ? ! (bool) ($def['libur'] ?? false) : (($def['m'] ?? '') !== $start || ($def['s'] ?? '') !== $end)) {
                    $issues[] = ['kode' => 'JAM_SHIFT_BERBEDA', 'talenta_id' => $person['talenta_id'], 'tanggal' => $cell['tanggal'], 'shift' => $kode];

                    continue;
                }
                if (! $user) {
                    continue;
                }
                $date = $cell['tanggal'];
                $division = $this->divisionOn($user['id'], $date);
                if ($division === null) {
                    $issues[] = $isHr ? ['kode' => 'RIWAYAT_DIVISI_TIDAK_LENGKAP', 'talenta_id' => $person['talenta_id'], 'tanggal' => $date] : ['kode' => 'ADA_DATA_BELUM_DIPETAKAN'];

                    continue;
                }
                if (! $this->allowed($actor, $scope, $division, $date)) {
                    continue;
                }
                if ($this->divisionOn((string) $user['id'], $date) === null) {
                    $issues[] = $isHr ? ['kode' => 'RIWAYAT_DIVISI_TIDAK_LENGKAP', 'talenta_id' => $person['talenta_id'], 'tanggal' => $date]
                        : ['kode' => 'ADA_DATA_BELUM_DIPETAKAN'];

                    continue;
                }
                $reason = $this->blockedCell((string) $user['id'], $date);
                if ($reason !== '') {
                    $issues[] = ['kode' => $reason, 'talenta_id' => $person['talenta_id'], 'tanggal' => $date];

                    continue;
                }
                $current = $this->jadwal->readCell((string) $user['id'], $date);
                $targetStart = $nonwork ? '' : $start;
                $targetEnd = $nonwork ? '' : $end;
                $target = ['t' => $kode, 'm' => $targetStart, 's' => $targetEnd, 'n' => $current['n'] ?? 'Talenta'];
                if ($current && ($current['t'] !== $kode || ($current['m'] ?? '') !== $targetStart || ($current['s'] ?? '') !== $targetEnd)) {
                    $issues[] = ['kode' => 'JADWAL_BERBEDA', 'talenta_id' => $person['talenta_id'], 'tanggal' => $date,
                        'pilihan' => ['KEEP', 'REPLACE', 'EXCLUDE'], 'default' => 'KEEP', 'saat_ini' => $this->displayCell($current), 'target' => $target];

                    continue;
                }
                if ($current && $current['t'] === $kode && ($current['m'] ?? '') === $targetStart && ($current['s'] ?? '') === $targetEnd) {
                    $noChangeDates[] = $date;

                    continue;
                }
                $cells[] = ['u' => (string) $user['id'], 'd' => $date, 'nama' => $person['nama'], 'divisi' => $division,
                    'expected' => $this->jadwal->cellFingerprint($current), 'before' => $current, 'target' => $target, 'kode' => $kode];
            }
            $rows[] = ['talenta_id' => $person['talenta_id'], 'nama' => $person['nama'], 'user_id' => $user['id'] ?? null,
                'cells' => $cells, 'raw_cells' => $rawCells, 'no_change_dates' => $noChangeDates];
        }
        if (! $isHr) {
            $issues = $this->publicIssues($issues);
        }
        $id = strtolower((string) Str::ulid());
        $payloadHash = hash('sha256', json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $token = hash('sha256', $id.'|1|'.$payloadHash.'|'.Str::random(24));
        $initialVersions = [];
        foreach ($savedMappings as $mapping) {
            $matches = $mapping->jenis === 'KARYAWAN'
                ? in_array($mapping->kunci_sumber, $sourceIds, true)
                : ($mapping->jenis === 'SHIFT' && in_array($mapping->kunci_sumber, $sourceCodes, true));
            if ($matches) {
                $initialVersions[$mapping->jenis.'|'.$mapping->kunci_sumber] = (int) $mapping->version;
            }
        }
        foreach ($sourceIds as $sourceId) {
            $initialVersions['KARYAWAN|'.$sourceId] ??= 0;
        }
        foreach ($sourceCodes as $sourceCode) {
            $initialVersions['SHIFT|'.$sourceCode] ??= 0;
        }
        DB::connection('core')->table('hris_roster_impor')->insert([
            'id' => $id, 'operation_id' => $id, 'payload_hash' => $payloadHash, 'actor_id' => $actor['id'], 'actor_name' => $actor['name'],
            'tanggal_dari' => $parsed['tanggal_dari'], 'tanggal_sampai' => $parsed['tanggal_sampai'], 'status' => 'PREVIEW',
            'source_rows' => json_encode($rows), 'mappings' => json_encode(['karyawan' => $employeeMappings, 'shift' => $shiftMappings,
                'pilihan' => [], 'kecualikan' => [], '_versions' => $initialVersions]), 'issues' => json_encode($issues), 'preview_version' => 1,
            'preview_token' => $token, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $visibleRows = array_values(array_filter($rows, fn ($r) => $isHr || $r['user_id'] !== null || $r['raw_cells'] !== []));
        $visibleTalentaIds = array_column($visibleRows, 'talenta_id');
        $visibleShiftCodes = [];
        foreach ($rows as $r) {
            foreach ($r['raw_cells'] as $c) {
                $visibleShiftCodes[$c['shift_sumber']] = true;
            }
        }
        $stored = $savedMappings;
        $savedMap = ['karyawan' => [], 'shift' => []];
        foreach ($stored as $m) {
            if ($m->jenis === 'KARYAWAN' && in_array($m->kunci_sumber, $visibleTalentaIds, true)) {
                $savedMap['karyawan'][$m->kunci_sumber] = $m->nilai_target;
            }
            if ($m->jenis === 'SHIFT' && isset($visibleShiftCodes[$m->kunci_sumber])) {
                $savedMap['shift'][$m->kunci_sumber] = $m->nilai_target;
            }
        }
        $employeeOptions = [];
        $sampleDates = array_values(array_unique(array_column(array_merge([], ...array_map(fn ($p) => $p['cells'], $parsed['people'])), 'tanggal')));
        foreach ($users as $candidate) {
            $allowedDates = [];
            foreach ($sampleDates as $sampleDate) {
                if (($division = $this->divisionOn((string) $candidate['id'], $sampleDate)) !== null && $this->allowed($actor, $scope, $division, $sampleDate)) {
                    $allowedDates[] = ['tanggal' => $sampleDate, 'divisi' => $division];
                }
            }
            if ($isHr || $allowedDates !== []) {
                $employeeOptions[] = ['id' => (string) $candidate['id'], 'nama' => (string) $candidate['name'],
                    'talenta_id' => (string) ($candidate['talenta_id'] ?? ''), 'allowed_dates' => $allowedDates];
            }
        }

        return ['id' => $id, 'status' => 'PREVIEW', 'versi' => 1, 'token' => $token, 'tanggal_dari' => $parsed['tanggal_dari'], 'tanggal_sampai' => $parsed['tanggal_sampai'],
            'baris' => count($visibleRows), 'sel' => array_sum(array_map(fn ($r) => count($r['cells']), $visibleRows)), 'jumlah_isu' => count($issues), 'isu' => $issues,
            'rows' => $this->presentRows($visibleRows, $issues),
            'pemetaan_tersimpan' => $savedMap,
            'pemetaan' => ['karyawan' => $savedMap['karyawan'], 'shift' => $savedMap['shift'], 'pilihan' => [], 'kecualikan' => []],
            'versi_pemetaan' => $initialVersions,
            'opsi' => ['karyawan' => $employeeOptions, 'sumber_shift' => array_keys($visibleShiftCodes),
                'shift' => array_map(fn ($kode, $def) => ['kode' => $kode, 'nama' => $def['n'] ?? $kode, 'mulai' => $def['m'] ?? '', 'selesai' => $def['s'] ?? '', 'nonkerja' => (bool) ($def['libur'] ?? false)], array_keys($shiftDefs), array_values($shiftDefs))]];
    }

    /** Explicit mappings and choices rebuild an immutable preview version. */
    public function pemetaan(string $id, array $actor, array $input, HrisLingkup $scope): array
    {
        $this->placement = [];
        $this->blocked = [];
        $row = DB::connection('core')->table('hris_roster_impor')->where('id', $id)->first();
        if (! $row || $row->actor_id !== $actor['id'] || $row->status !== 'PREVIEW') {
            throw new HrisError('not_found', 'Preview impor tidak ditemukan.', 404);
        }
        $rows = json_decode($row->source_rows, true) ?: [];
        $sourceIds = array_column($rows, 'talenta_id');
        $sourceShifts = [];
        foreach ($rows as $sourceRow) {
            foreach ($sourceRow['raw_cells'] ?? [] as $sourceCell) {
                $sourceShifts[$sourceCell['shift_sumber']] = true;
            }
        }
        $saved = DB::connection('core')->table('hris_roster_impor_pemetaan')->get();
        $savedEmployees = [];
        $savedShifts = [];
        $versions = [];
        foreach ($saved as $mapping) {
            if ($mapping->jenis === 'KARYAWAN' && in_array($mapping->kunci_sumber, $sourceIds, true)) {
                $savedEmployees[$mapping->kunci_sumber] = $mapping->nilai_target;
            }
            if ($mapping->jenis === 'SHIFT' && isset($sourceShifts[$mapping->kunci_sumber])) {
                $savedShifts[$mapping->kunci_sumber] = $mapping->nilai_target;
            }
            if (($mapping->jenis === 'KARYAWAN' && in_array($mapping->kunci_sumber, $sourceIds, true))
                || ($mapping->jenis === 'SHIFT' && isset($sourceShifts[$mapping->kunci_sumber]))) {
                $versions[$mapping->jenis.'|'.$mapping->kunci_sumber] = (int) $mapping->version;
            }
        }
        foreach ($sourceIds as $sourceId) {
            $versions['KARYAWAN|'.$sourceId] ??= 0;
        }
        foreach (array_keys($sourceShifts) as $sourceCode) {
            $versions['SHIFT|'.$sourceCode] ??= 0;
        }
        $priorMaps = json_decode($row->mappings ?? '[]', true) ?: [];
        $expectedVersions = ($input['versi_pemetaan'] ?? []) + ($priorMaps['_versions'] ?? $versions);
        $maps = [
            'karyawan' => ($input['karyawan'] ?? []) + ($priorMaps['karyawan'] ?? []) + $savedEmployees,
            'shift' => ($input['shift'] ?? []) + ($priorMaps['shift'] ?? []) + $savedShifts,
            'pilihan' => ($input['pilihan'] ?? []) + ($priorMaps['pilihan'] ?? []),
            'kecualikan' => array_key_exists('kecualikan', $input) ? array_values(array_unique($input['kecualikan'])) : ($priorMaps['kecualikan'] ?? []),
        ];
        $allUsers = app(AccountRepository::class)->allUsers();
        $users = [];
        foreach ($allUsers as $u) {
            if ((int) ($u['active'] ?? 0) === 1) {
                $users[(string) $u['id']] = $u;
            }
        }
        $sourceDates = [];
        foreach ($rows as $sourceRow) {
            foreach ($sourceRow['raw_cells'] ?? [] as $sourceCell) {
                if (empty($sourceCell['kosong'])) {
                    $sourceDates[] = $sourceCell['tanggal'];
                }
            }
        }
        $this->primePlacement(array_keys($users), $sourceDates);
        foreach (($input['karyawan'] ?? []) as $targetUserId) {
            if (! isset($users[(string) $targetUserId])) {
                throw new HrisError('validation_failed', 'Pemetaan harus menunjuk User aktif.', 422);
            }
        }
        foreach (array_keys($input['karyawan'] ?? []) as $sourceId) {
            if (! in_array((string) $sourceId, $sourceIds, true)) {
                throw new HrisError('validation_failed', 'ID Talenta tidak ada di preview ini.', 422);
            }
        }
        foreach (array_keys($input['shift'] ?? []) as $sourceCode) {
            if (! isset($sourceShifts[$sourceCode])) {
                throw new HrisError('validation_failed', 'Kode shift sumber tidak ada di preview ini.', 422);
            }
        }
        foreach (array_keys($input['pilihan'] ?? []) as $choiceKey) {
            [$sourceId, $date] = array_pad(explode('|', (string) $choiceKey, 2), 2, '');
            $sourceRow = collect($rows)->first(fn ($candidate) => (string) $candidate['talenta_id'] === $sourceId);
            $hasDate = collect($sourceRow['raw_cells'] ?? [])->contains(fn ($cell) => $cell['tanggal'] === $date && empty($cell['kosong']));
            if (! $hasDate) {
                throw new HrisError('validation_failed', 'Pilihan harus menunjuk tanggal sumber pada preview ini.', 422);
            }
        }
        foreach ($maps['kecualikan'] as $sourceId) {
            if (! in_array((string) $sourceId, $sourceIds, true)) {
                throw new HrisError('validation_failed', 'Baris yang dikecualikan harus ada di preview ini.', 422);
            }
        }
        if (! $this->isImporterAdmin($actor)) {
            foreach (($input['karyawan'] ?? []) as $sourceId => $targetUserId) {
                $sourceRow = collect($rows)->first(fn ($candidate) => (string) $candidate['talenta_id'] === (string) $sourceId);
                $inScope = false;
                foreach ($sourceRow['raw_cells'] ?? [] as $sourceCell) {
                    if (! empty($sourceCell['kosong'])) {
                        continue;
                    }
                    $division = $this->divisionOn((string) $targetUserId, $sourceCell['tanggal']);
                    if ($division !== null && $this->allowed($actor, $scope, $division, $sourceCell['tanggal'])) {
                        $inScope = true;
                        break;
                    }
                }
                if (! $inScope) {
                    throw new HrisError('forbidden', 'Pemetaan hanya boleh menunjuk karyawan dalam Divisi dan tanggal yang menjadi kewenangan Anda.', 403);
                }
            }
        }
        $defs = array_map(fn ($def) => (array) $def, (array) ($this->jadwal->setting()->shifts ?? []));
        foreach (array_values($input['shift'] ?? []) as $targetCode) {
            if (! isset($defs[$targetCode])) {
                throw new HrisError('validation_failed', 'Pemetaan shift harus menunjuk shift Jadwal yang sudah ada.', 422);
            }
        }
        $blockCandidates = [];
        foreach ($rows as $person) {
            $userId = (string) ($maps['karyawan'][(string) $person['talenta_id']] ?? $person['user_id'] ?? '');
            foreach ($person['raw_cells'] ?? [] as $sourceCell) {
                if ($userId !== '' && empty($sourceCell['kosong'])) {
                    $blockCandidates[] = ['u' => $userId, 'd' => $sourceCell['tanggal']];
                }
            }
        }
        $this->primeBlocked($blockCandidates);
        $issues = [];
        $isHr = $this->isImporterAdmin($actor);
        foreach ($rows as &$person) {
            $person['no_change_dates'] = [];
            $tid = (string) $person['talenta_id'];
            if (in_array($tid, $maps['kecualikan'], true)) {
                $person['cells'] = [];

                continue;
            }
            $userId = (string) ($maps['karyawan'][$tid] ?? $person['user_id'] ?? '');
            $user = $users[$userId] ?? null;
            if (! $user) {
                $issues[] = $isHr ? ['kode' => 'KARYAWAN_BELUM_DIPETAKAN', 'talenta_id' => $tid, 'nama' => $person['nama']] : ['kode' => 'ADA_DATA_BELUM_DIPETAKAN'];
                $person['cells'] = [];

                continue;
            }
            $person['user_id'] = $userId;
            $mappedCells = [];
            foreach ($person['raw_cells'] as $source) {
                $date = $source['tanggal'];
                $choiceKey = $tid.'|'.$date;
                if (($maps['pilihan'][$choiceKey] ?? null) === 'EXCLUDE') {
                    continue;
                }
                if (! ($source['shift_sumber_valid'] ?? false)) {
                    if ($isHr) {
                        $issues[] = ['kode' => 'SHIFT_SUMBER_TIDAK_SESUAI', 'talenta_id' => $tid, 'tanggal' => $date, 'shift_sumber' => $source['shift_sumber']];
                    } else {
                        $issues[] = ['kode' => 'ADA_DATA_BELUM_DIPETAKAN'];
                    }

                    continue;
                }
                $code = (string) ($maps['shift'][$source['shift_sumber']] ?? '');
                if ($code === '' || ! isset($defs[$code])) {
                    if ($isHr) {
                        $issues[] = ['kode' => 'SHIFT_BELUM_DIPETAKAN', 'talenta_id' => $tid, 'tanggal' => $date, 'shift_sumber' => $source['shift_sumber']];
                    } else {
                        $issues[] = ['kode' => 'ADA_DATA_BELUM_DIPETAKAN'];
                    }

                    continue;
                }
                $nonwork = in_array($source['shift_sumber'], ['d', 'NH'], true);
                if ($nonwork ? ! (bool) ($defs[$code]['libur'] ?? false)
                    : (($defs[$code]['m'] ?? '') !== $source['mulai'] || ($defs[$code]['s'] ?? '') !== $source['selesai'])) {
                    $issues[] = ['kode' => 'JAM_SHIFT_BERBEDA', 'talenta_id' => $tid, 'tanggal' => $date, 'shift' => $code];

                    continue;
                }
                $division = $this->divisionOn($userId, $date);
                if ($division === null) {
                    $issues[] = $isHr ? ['kode' => 'RIWAYAT_DIVISI_TIDAK_LENGKAP', 'talenta_id' => $tid, 'tanggal' => $date] : ['kode' => 'ADA_DATA_BELUM_DIPETAKAN'];

                    continue;
                }
                if (! $this->allowed($actor, $scope, $division, $date)) {
                    continue;
                }
                $shiftDef = (array) $defs[$code];
                if (! (bool) ($shiftDef['aktif'] ?? true)) {
                    $issues[] = ['kode' => 'SHIFT_TIDAK_AKTIF', 'talenta_id' => $tid, 'tanggal' => $date, 'shift' => $code];

                    continue;
                }
                if (($shiftDef['divisi'] ?? []) !== [] && ! in_array($division, $shiftDef['divisi'], true)) {
                    $issues[] = ['kode' => 'SHIFT_BEDA_DIVISI', 'talenta_id' => $tid, 'tanggal' => $date, 'shift' => $code];

                    continue;
                }
                $reason = $this->blockedCell($userId, $date);
                if ($reason !== '') {
                    $issues[] = ['kode' => $reason, 'talenta_id' => $tid, 'tanggal' => $date];

                    continue;
                }
                $current = $this->jadwal->readCell($userId, $date);
                $start = $nonwork ? '' : $source['mulai'];
                $end = $nonwork ? '' : $source['selesai'];
                $target = ['t' => $code, 'm' => $start, 's' => $end, 'n' => $current['n'] ?? 'Talenta'];
                if ($current && ($current['t'] !== $code || ($current['m'] ?? '') !== $start || ($current['s'] ?? '') !== $end)) {
                    $choice = $maps['pilihan'][$choiceKey] ?? null;
                    if ($choice === null) {
                        $issues[] = ['kode' => 'JADWAL_BERBEDA', 'talenta_id' => $tid, 'tanggal' => $date, 'pilihan' => ['KEEP', 'REPLACE', 'EXCLUDE'], 'default' => 'KEEP', 'saat_ini' => $this->displayCell($current), 'target' => $target];

                        continue;
                    }
                    if ($choice === 'KEEP' || $choice === 'EXCLUDE') {
                        continue;
                    }
                    if ($choice !== 'REPLACE') {
                        $issues[] = ['kode' => 'JADWAL_BERBEDA', 'talenta_id' => $tid, 'tanggal' => $date, 'pilihan' => ['KEEP', 'REPLACE']];

                        continue;
                    }
                }
                if ($current && $current['t'] === $code && ($current['m'] ?? '') === $start && ($current['s'] ?? '') === $end) {
                    $person['no_change_dates'][] = $date;

                    continue;
                }
                $mappedCells[] = ['u' => $userId, 'd' => $date, 'nama' => $person['nama'], 'divisi' => $division,
                    'expected' => $this->jadwal->cellFingerprint($current), 'before' => $current, 'target' => $target, 'kode' => $code];
            }
            $person['cells'] = $mappedCells;
        }
        unset($person);
        if (! $isHr) {
            $issues = $this->publicIssues($issues);
        }
        $version = (int) $row->preview_version + 1;
        $token = hash('sha256', $id.'|'.$version.'|'.$row->payload_hash.'|'.Str::random(24));
        $db = DB::connection('core');
        $usedVersions = [];
        $db->transaction(function () use ($db, $maps, $rows, $issues, $id, $version, $token, $actor, $input, $row, $expectedVersions, $sourceIds, $sourceShifts, &$usedVersions): void {
            foreach ($expectedVersions as $mapKey => $knownVersion) {
                [$kind, $source] = explode('|', $mapKey, 2);
                $currentVersion = $db->table('hris_roster_impor_pemetaan')->where('jenis', $kind)->where('kunci_sumber', $source)->lockForUpdate()->value('version');
                if ((int) $currentVersion !== $knownVersion) {
                    throw new HrisError('mapping_conflict', 'Pemetaan bersama berubah; muat ulang preview.', 409);
                }
            }
            foreach (($input['karyawan'] ?? []) as $key => $value) {
                $this->saveMapping($db, 'KARYAWAN', (string) $key, (string) $value, (string) $actor['id'], (int) ($expectedVersions['KARYAWAN|'.$key] ?? 0));
            }
            foreach (($input['shift'] ?? []) as $key => $value) {
                $this->saveMapping($db, 'SHIFT', (string) $key, (string) $value, (string) $actor['id'], (int) ($expectedVersions['SHIFT|'.$key] ?? 0));
            }
            foreach (['KARYAWAN' => $sourceIds, 'SHIFT' => array_keys($sourceShifts)] as $kind => $keys) {
                foreach ($keys as $key) {
                    $currentVersion = $db->table('hris_roster_impor_pemetaan')->where('jenis', $kind)->where('kunci_sumber', $key)->value('version');
                    $usedVersions[$kind.'|'.$key] = (int) ($currentVersion ?? 0);
                }
            }
            $storedMaps = $maps + ['_versions' => $usedVersions];
            $updated = $db->table('hris_roster_impor')->where('id', $id)->where('preview_version', (int) $row->preview_version)
                ->where('status', 'PREVIEW')->update(['mappings' => json_encode($storedMaps), 'source_rows' => json_encode($rows),
                    'issues' => json_encode($issues), 'preview_version' => $version, 'preview_token' => $token, 'updated_at' => now()]);
            if ($updated !== 1) {
                throw new HrisError('preview_conflict', 'Preview berubah saat pemetaan disimpan; muat ulang.', 409);
            }
        });

        $visibleRows = array_values(array_filter($rows, fn ($r) => $isHr || $r['cells'] !== [] || ($r['raw_cells'] ?? []) !== []));

        return $this->resume($id, $actor, $scope);
    }

    private function saveMapping($db, string $kind, string $key, string $value, string $actor, int $expectedVersion): void
    {
        $existing = $db->table('hris_roster_impor_pemetaan')->where('jenis', $kind)->where('kunci_sumber', $key)->lockForUpdate()->first();
        if ($existing && $existing->nilai_target !== $value) {
            if ((int) $existing->version !== $expectedVersion) {
                throw new HrisError('mapping_conflict', 'Pemetaan diubah pengguna lain; muat ulang sebelum menyimpan.', 409);
            }
            $db->table('hris_roster_impor_pemetaan')->where('id', $existing->id)->update(['nilai_target' => $value, 'version' => $existing->version + 1, 'aktor_user_id' => $actor, 'updated_at' => now()]);
        } elseif (! $existing) {
            if ($expectedVersion !== 0) {
                throw new HrisError('mapping_conflict', 'Pemetaan berubah; muat ulang sebelum menyimpan.', 409);
            }
            $db->table('hris_roster_impor_pemetaan')->insert(['id' => strtolower((string) Str::ulid()), 'jenis' => $kind, 'kunci_sumber' => $key,
                'nilai_target' => $value, 'version' => 1, 'aktor_user_id' => $actor, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function commit(string $id, string $token, string $operationId, array $actor, HrisLingkup $scope): array
    {
        $this->placement = [];
        $this->blocked = [];
        $db = DB::connection('core');
        $batch = $db->table('hris_roster_impor')->where('id', $id)->first();
        if (! $batch || $batch->actor_id !== $actor['id']) {
            throw new HrisError('not_found', 'Preview impor tidak ditemukan.', 404);
        }
        if ($batch->operation_id !== $operationId || ! hash_equals((string) $batch->preview_token, $token)) {
            throw new HrisError('conflict', 'Token atau kunci impor tidak sesuai.', 409);
        }
        if ($batch->status === 'APPLIED') {
            return ['id' => $id, 'status' => 'APPLIED', 'jumlah_sel' => $db->table('hris_roster_impor_sel')->where('impor_id', $id)->count(),
                'simpan_id' => $batch->simpan_id, 'idempotent' => true];
        }
        if ($batch->status === 'NO_CHANGES') {
            return ['id' => $id, 'status' => 'NO_CHANGES', 'jumlah_sel' => 0, 'simpan_id' => null, 'idempotent' => true];
        }
        if ($batch->status === 'APPLYING') {
            return $this->recoverApply($batch);
        }
        if ($batch->status !== 'PREVIEW') {
            throw new HrisError('conflict', 'Impor tidak berada pada status PREVIEW.', 409);
        }
        $rows = json_decode($batch->source_rows, true) ?: [];
        $issues = json_decode($batch->issues, true) ?: [];
        if ($issues !== []) {
            throw new HrisError('impor_perlu_ditinjau', 'Selesaikan semua isu dan buat ulang preview sebelum impor.', 422, ['isu' => $issues]);
        }
        $cells = [];
        $placementUsers = [];
        $placementDates = [];
        $commitUsers = [];
        foreach (app(AccountRepository::class)->allUsers() as $user) {
            $commitUsers[(string) ($user['id'] ?? '')] = $user;
        }
        $mappingSnapshot = json_decode($batch->mappings ?? '[]', true)['_versions'] ?? [];
        foreach ($mappingSnapshot as $key => $expectedVersion) {
            [$kind, $source] = explode('|', $key, 2);
            $currentVersion = $db->table('hris_roster_impor_pemetaan')->where('jenis', $kind)->where('kunci_sumber', $source)->value('version');
            if ((int) $currentVersion !== (int) $expectedVersion) {
                throw new HrisError('preview_kedaluwarsa', 'Pemetaan bersama berubah sejak preview.', 409);
            }
        }
        $blockCells = [];
        foreach ($rows as $person) {
            foreach ($person['cells'] as $cell) {
                $placementUsers[] = $cell['u'];
                $placementDates[] = $cell['d'];
                $blockCells[] = ['u' => $cell['u'], 'd' => $cell['d']];
            }
        }
        $this->primePlacement($placementUsers, $placementDates);
        $this->primeBlocked($blockCells);
        foreach ($rows as $person) {
            foreach ($person['cells'] as $cell) {
                $currentDivision = $this->divisionOn($cell['u'], $cell['d']);
                if ($this->blockedCell($cell['u'], $cell['d']) !== '' || $currentDivision === null || $currentDivision !== $cell['divisi']
                    || ! $this->allowed($actor, $scope, $cell['divisi'], $cell['d'])) {
                    throw new HrisError('preview_kedaluwarsa', 'Hak akses atau kondisi jadwal berubah; buat ulang preview.', 409);
                }
                $current = $this->jadwal->readCell($cell['u'], $cell['d']);
                if (! hash_equals($cell['expected'], $this->jadwal->cellFingerprint($current))) {
                    throw new HrisError('preview_kedaluwarsa', 'Jadwal berubah sejak preview.', 409);
                }
                $cells[] = $cell;
            }
        }
        if ($cells === []) {
            $changed = $db->transaction(fn () => $db->table('hris_roster_impor')->where('id', $id)->where('status', 'PREVIEW')
                ->where('preview_token', $batch->preview_token)->update(['status' => 'NO_CHANGES', 'updated_at' => now()]));
            if ($changed !== 1) {
                throw new HrisError('preview_conflict', 'Preview berubah sebelum hasil tanpa perubahan dicatat.', 409);
            }

            return ['id' => $id, 'status' => 'NO_CHANGES', 'jumlah_sel' => 0, 'simpan_id' => null, 'idempotent' => false];
        }
        $persist = function () use ($db, $cells, $id, $batch, $mappingSnapshot): void {
            $db->transaction(function () use ($db, $cells, $id, $batch, $mappingSnapshot): void {
                foreach ($mappingSnapshot as $key => $expectedVersion) {
                    [$kind, $source] = explode('|', $key, 2);
                    $currentVersion = $db->table('hris_roster_impor_pemetaan')->where('jenis', $kind)->where('kunci_sumber', $source)->lockForUpdate()->value('version');
                    if ((int) $currentVersion !== (int) $expectedVersion) {
                        throw new HrisError('preview_kedaluwarsa', 'Pemetaan bersama berubah sejak preview.', 409);
                    }
                }
                $changed = $db->table('hris_roster_impor')->where('id', $id)->where('status', 'PREVIEW')->where('preview_token', $batch->preview_token)
                    ->update(['status' => 'APPLYING', 'updated_at' => now()]);
                if ($changed !== 1) {
                    throw new HrisError('preview_conflict', 'Preview sedang diproses atau sudah berubah.', 409);
                }
                foreach ($cells as $cell) {
                    $db->table('hris_roster_impor_sel')->insert([
                        'id' => strtolower((string) Str::ulid()), 'impor_id' => $id, 'user_id' => $cell['u'], 'tanggal' => $cell['d'],
                        'expected_hash' => $cell['expected'], 'before_cell' => $cell['before'] === null ? null : json_encode($cell['before']),
                        'target_cell' => json_encode($cell['target']), 'divisi' => $cell['divisi'], 'sumber_kode' => $cell['kode'],
                        'version' => 1, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            });
        };
        $items = array_map(fn ($c) => ['u' => $c['u'], 'd' => $c['d'], 'expected' => $c['expected'], 'target' => $c['target']], $cells);
        $defsForApply = array_map(fn ($def) => (array) $def, (array) ($this->jadwal->setting()->shifts ?? []));
        $apply = function () use ($persist, $db, $id, $items, $operationId, $actor, $cells, $scope, $commitUsers, $defsForApply): array {
            $persist();
            try {
                $result = $this->jadwal->applyCellBatchIfUnchanged($items, $operationId, $actor['name'], function (array $item) use ($cells, $actor, $scope, $commitUsers, $defsForApply): void {
                    $cell = collect($cells)->first(fn ($candidate) => $candidate['u'] === $item['u'] && $candidate['d'] === $item['d']);
                    $user = $commitUsers[$item['u']] ?? null;
                    $division = $this->divisionOn($item['u'], $item['d']);
                    $def = $defsForApply[$item['target']['t']] ?? [];
                    $compatible = $def !== [] && (bool) ($def['aktif'] ?? true)
                        && (($item['target']['m'] === '' && $item['target']['s'] === '' && (bool) ($def['libur'] ?? false))
                            || (($def['m'] ?? '') === $item['target']['m'] && ($def['s'] ?? '') === $item['target']['s'] && ! (bool) ($def['libur'] ?? false)))
                        && (($def['divisi'] ?? []) === [] || in_array($cell['divisi'] ?? '', $def['divisi'], true));
                    if (! $cell || ! $user || (int) ($user['active'] ?? 0) !== 1 || $division !== $cell['divisi']
                        || ! $this->allowed($actor, $scope, $cell['divisi'], $item['d']) || ! $compatible
                        || $this->blockedCell($item['u'], $item['d']) !== '') {
                        throw new HrisError('preview_kedaluwarsa', 'Identitas, cakupan, shift, atau perlindungan Jadwal berubah; buat ulang preview.', 409);
                    }
                });
            } catch (\Throwable $e) {
                if (! JadwalService::onCore()) {
                    $db->table('hris_roster_impor')->where('id', $id)->where('status', 'APPLYING')->update([
                        'status' => 'NEEDS_REVIEW', 'needs_review_reason' => 'Pemeriksaan saat apply gagal; periksa keadaan Jadwal sebelum mengulang.', 'updated_at' => now(),
                    ]);
                }
                throw $e;
            }
            if ($result['state'] !== 'written') {
                if (! JadwalService::onCore()) {
                    $db->table('hris_roster_impor')->where('id', $id)->where('status', 'APPLYING')
                        ->update(['status' => 'NEEDS_REVIEW', 'needs_review_reason' => 'Fingerprint berubah saat apply; tidak ada sel ditulis.', 'updated_at' => now()]);
                }
                throw new HrisError('preview_kedaluwarsa', 'Jadwal berubah; tidak ada sel yang diimpor.', 409);
            }
            $simpanId = (string) Str::ulid();
            $db->transaction(function () use ($db, $id, $result, $actor, $cells, $simpanId): void {
                $db->table('hris_roster_impor')->where('id', $id)->update(['status' => 'APPLIED', 'receipt' => json_encode($result['receipt']), 'simpan_id' => $simpanId, 'updated_at' => now()]);
                $this->recordBatch($simpanId, $actor, $cells, 'Impor Talenta', HrisRosterEvent::IMPOR_TALENTA);
            });

            return ['id' => $id, 'status' => 'APPLIED', 'jumlah_sel' => count($cells), 'simpan_id' => $simpanId, 'idempotent' => false];
        };

        // Jadwal core and its durable journal share one transaction. Legacy
        // Jadwal is a separate database and uses the APPLYING saga above.
        return JadwalService::onCore() ? $db->transaction($apply) : $apply();
    }

    /** Rehydrate an owned preview after navigation or a failed mapping request. */
    public function resume(string $id, array $actor, HrisLingkup $scope): array
    {
        $this->placement = [];
        $this->blocked = [];
        $batch = DB::connection('core')->table('hris_roster_impor')->where('id', $id)->where('actor_id', $actor['id'])->first();
        if (! $batch) {
            throw new HrisError('not_found', 'Preview impor tidak ditemukan.', 404);
        }
        $isHr = $this->isImporterAdmin($actor);
        $rows = json_decode($batch->source_rows, true) ?: [];
        $maps = json_decode($batch->mappings ?? '[]', true) ?: [];
        $dateSet = [];
        $shiftSet = [];
        foreach ($rows as $person) {
            foreach ($person['raw_cells'] ?? [] as $cell) {
                if (empty($cell['kosong'])) {
                    $dateSet[$cell['tanggal']] = true;
                    $shiftSet[$cell['shift_sumber']] = true;
                }
            }
        }
        $candidates = array_values(array_filter(app(AccountRepository::class)->allUsers(), fn ($u) => (int) ($u['active'] ?? 0) === 1));
        $this->primePlacement(array_column($candidates, 'id'), array_keys($dateSet));
        $employeeOptions = [];
        foreach ($candidates as $candidate) {
            $memberships = [];
            foreach (array_keys($dateSet) as $date) {
                $division = $this->divisionOn((string) $candidate['id'], $date);
                if ($division !== null && $this->allowed($actor, $scope, $division, $date)) {
                    $memberships[] = ['tanggal' => $date, 'divisi' => $division];
                }
            }
            if ($isHr || $memberships !== []) {
                $employeeOptions[] = ['id' => (string) $candidate['id'], 'nama' => (string) $candidate['name'],
                    'talenta_id' => (string) ($candidate['talenta_id'] ?? ''), 'allowed_dates' => $memberships];
            }
        }
        $visible = array_values(array_filter($rows, fn ($person) => $isHr || ($person['cells'] ?? []) !== [] || ($person['raw_cells'] ?? []) !== []));
        $issues = json_decode($batch->issues ?? '[]', true) ?: [];

        return ['id' => $id, 'status' => $batch->status, 'versi' => (int) $batch->preview_version, 'token' => $batch->preview_token,
            'tanggal_dari' => $batch->tanggal_dari, 'tanggal_sampai' => $batch->tanggal_sampai,
            'baris' => count($visible), 'sel' => array_sum(array_map(fn ($person) => count($person['cells'] ?? []), $visible)),
            'jumlah_isu' => count($issues), 'isu' => $issues, 'rows' => $this->presentRows($visible, $issues, $maps),
            'pemetaan' => ['karyawan' => $maps['karyawan'] ?? [], 'shift' => $maps['shift'] ?? [], 'pilihan' => $maps['pilihan'] ?? [],
                'kecualikan' => $maps['kecualikan'] ?? []], 'pemetaan_tersimpan' => ['karyawan' => $maps['karyawan'] ?? [], 'shift' => $maps['shift'] ?? []],
            'versi_pemetaan' => $maps['_versions'] ?? [],
            'opsi' => ['karyawan' => $employeeOptions, 'sumber_shift' => array_keys($shiftSet), 'shift' => $this->shiftOptions()]];
    }

    private function shiftOptions(): array
    {
        $defs = array_map(fn ($def) => (array) $def, (array) ($this->jadwal->setting()->shifts ?? []));

        return array_map(fn ($kode, $def) => ['kode' => $kode, 'nama' => $def['n'] ?? $kode, 'mulai' => $def['m'] ?? '',
            'selesai' => $def['s'] ?? '', 'nonkerja' => (bool) ($def['libur'] ?? false)], array_keys($defs), array_values($defs));
    }

    private function presentRows(array $rows, array $issues, array $maps = []): array
    {
        return array_map(function (array $person) use ($issues, $maps): array {
            $person['cells'] = array_map(fn ($cell) => ['u' => $cell['u'], 'd' => $cell['d'], 'nama' => $cell['nama'],
                'divisi' => $cell['divisi'], 'target' => $cell['target'], 'kode' => $cell['kode']], $person['cells'] ?? []);
            $mappedDates = array_fill_keys(array_column($person['cells'] ?? [], 'd'), true);
            $noChangeDates = array_fill_keys($person['no_change_dates'] ?? [], true);
            $sourceCells = [];
            foreach ($person['raw_cells'] ?? [] as $source) {
                $date = (string) $source['tanggal'];
                $code = null;
                foreach ($issues as $issue) {
                    if (($issue['talenta_id'] ?? null) === $person['talenta_id']
                        && (($issue['tanggal'] ?? null) === $date || ! isset($issue['tanggal']))) {
                        $code = $issue['kode'] ?? null;
                        if (isset($issue['tanggal'])) {
                            break;
                        }
                    }
                }
                $choiceKey = $person['talenta_id'].'|'.$date;
                $state = ! empty($source['kosong']) ? 'KOSONG'
                    : (in_array($person['talenta_id'], $maps['kecualikan'] ?? [], true) || ($maps['pilihan'][$choiceKey] ?? null) === 'EXCLUDE' ? 'DIKECUALIKAN'
                        : (($maps['pilihan'][$choiceKey] ?? null) === 'KEEP' ? 'DIPERTAHANKAN' : (isset($noChangeDates[$date]) ? 'TIDAK_BERUBAH'
                            : (isset($mappedDates[$date]) ? 'SIAP' : ($code ?? (($person['user_id'] ?? null) === null ? 'PERLU_PEMETAAN' : 'TIDAK_DIPROSES'))))));
                $sourceCells[] = ['tanggal' => $date, 'shift_sumber' => $source['shift_sumber'] ?? null,
                    'mulai' => $source['mulai'] ?? '', 'selesai' => $source['selesai'] ?? '', 'kosong' => (bool) ($source['kosong'] ?? false),
                    'status' => $state, 'boleh_kecualikan' => empty($source['kosong'])];
            }
            unset($person['raw_cells']);
            unset($person['no_change_dates']);
            $person['sumber_sel'] = $sourceCells;

            return $person;
        }, $rows);
    }

    private function displayCell(?array $cell): ?array
    {
        if ($cell === null) {
            return null;
        }

        return ['t' => (string) ($cell['t'] ?? ''), 'm' => (string) ($cell['m'] ?? ''),
            's' => (string) ($cell['s'] ?? ''), 'n' => (string) ($cell['n'] ?? '')];
    }

    private function recoverApply(object $batch): array
    {
        $db = DB::connection('core');
        $cells = DB::connection('core')->table('hris_roster_impor_sel')->where('impor_id', $batch->id)->orderBy('user_id')->orderBy('tanggal')->get();
        if ($cells->isEmpty()) {
            $db->transaction(fn () => $db->table('hris_roster_impor')->where('id', $batch->id)->where('status', 'APPLYING')
                ->update(['status' => 'NEEDS_REVIEW', 'needs_review_reason' => 'Journal APPLYING tidak memiliki sel.', 'updated_at' => now()]));
            throw new HrisError('needs_review', 'Status APPLYING tidak dapat dipulihkan secara aman.', 409);
        }
        $outcome = $this->jadwal->withImportCellsLocked($cells->map(fn ($cell) => ['u' => $cell->user_id, 'd' => $cell->tanggal])->all(),
            function (array $locked) use ($db, $batch, $cells): array {
                $receipt = [];
                foreach ($cells as $cell) {
                    $key = $cell->user_id.'|'.$cell->tanggal;
                    $current = $locked[$key] ?? null;
                    $target = json_decode($cell->target_cell, true);
                    if (! $current || ! $this->jadwal->cellHasTargetForImport($current, $target, $batch->operation_id)) {
                        $db->table('hris_roster_impor')->where('id', $batch->id)->where('status', 'APPLYING')->update([
                            'status' => 'NEEDS_REVIEW', 'needs_review_reason' => 'Marker operasi atau target sel tidak cocok.', 'updated_at' => now(),
                        ]);

                        return ['error' => 'Status APPLYING tidak dapat dipulihkan secara aman.'];
                    }
                    $before = $cell->before_cell ? json_decode($cell->before_cell, true) : null;
                    $receipt[$key] = ['u' => $cell->user_id, 'd' => $cell->tanggal, 'before' => $before, 'target' => $current,
                        'marker' => 'HRIS-IMPORT:'.$batch->operation_id];
                }
                $simpanId = (string) Str::ulid();
                $result = $db->transaction(function () use ($db, $batch, $receipt, $cells, $simpanId): array {
                    $lockedBatch = $db->table('hris_roster_impor')->where('id', $batch->id)->lockForUpdate()->first();
                    if ($lockedBatch?->status === 'APPLIED') {
                        return ['id' => $batch->id, 'status' => 'APPLIED', 'jumlah_sel' => $db->table('hris_roster_impor_sel')->where('impor_id', $batch->id)->count(),
                            'simpan_id' => $lockedBatch->simpan_id, 'idempotent' => true, 'pulih' => true];
                    }
                    if ($lockedBatch?->status !== 'APPLYING') {
                        return ['error' => 'Status APPLYING berubah saat pemulihan.'];
                    }
                    $updated = $db->table('hris_roster_impor')->where('id', $batch->id)->where('status', 'APPLYING')
                        ->update(['status' => 'APPLIED', 'receipt' => json_encode($receipt), 'simpan_id' => $simpanId, 'updated_at' => now()]);
                    if ($updated !== 1) {
                        return ['error' => 'Status APPLYING berubah saat pemulihan.'];
                    }
                    $this->recordBatch($simpanId, ['id' => $batch->actor_id, 'name' => $batch->actor_name], array_map(fn ($cell) => [
                        'u' => $cell->user_id, 'd' => $cell->tanggal, 'divisi' => $cell->divisi,
                        'before' => $cell->before_cell ? json_decode($cell->before_cell, true) : null,
                        'target' => json_decode($cell->target_cell, true)], $cells->all()), 'Impor Talenta', HrisRosterEvent::IMPOR_TALENTA);

                    return ['id' => $batch->id, 'status' => 'APPLIED', 'jumlah_sel' => count($receipt), 'simpan_id' => $simpanId,
                        'idempotent' => true, 'pulih' => true];
                });

                return $result;
            });

        if (isset($outcome['error'])) {
            throw new HrisError('needs_review', $outcome['error'], 409);
        }

        return $outcome;
    }

    public function undo(string $id, array $actor, HrisLingkup $scope): array
    {
        $this->placement = [];
        $this->blocked = [];
        $db = DB::connection('core');
        $batch = $db->table('hris_roster_impor')->where('id', $id)->first();
        if (! $batch) {
            throw new HrisError('not_found', 'Impor tidak ditemukan.', 404);
        }
        $isAdmin = $this->isImporterAdmin($actor);
        if ($batch->actor_id !== (string) $actor['id'] && ! $isAdmin) {
            throw new HrisError('not_found', 'Impor tidak ditemukan.', 404);
        }
        if ($batch->status === 'UNDONE') {
            return ['id' => $id, 'status' => 'UNDONE', 'simpan_id' => $batch->undo_simpan_id, 'idempotent' => true];
        }
        if ($batch->status === 'UNDOING') {
            $receipt = json_decode($batch->receipt ?? '[]', true) ?: [];
            foreach ($receipt as $cell) {
                $division = $this->divisionOn($cell['u'], $cell['d']);
                if ($division === null || ! $this->allowed($actor, $scope, $division, $cell['d'])) {
                    throw new HrisError('not_found', 'Impor tidak ditemukan.', 404);
                }
            }
            $db->transaction(fn () => $db->table('hris_roster_impor')->where('id', $id)->where('actor_id', $batch->actor_id)
                ->where('status', 'UNDOING')->update(['status' => 'NEEDS_REVIEW', 'needs_review_reason' => 'Terjadi jeda proses saat pembatalan; hasil tidak dapat dipastikan.', 'updated_at' => now()]));
            throw new HrisError('undo_needs_review', 'Pembatalan terputus dan perlu ditinjau manual. Jangan ulangi pembatalan.', 409);
        }
        if ($batch->status !== 'APPLIED' || ! $batch->receipt) {
            throw new HrisError('conflict', 'Impor tidak dapat dibatalkan dari status ini.', 409);
        }
        $receipt = json_decode($batch->receipt, true) ?: [];
        $placementUsers = array_column($receipt, 'u');
        $placementDates = array_column($receipt, 'd');
        $this->primePlacement($placementUsers, $placementDates);
        $this->primeBlocked($receipt);
        foreach ($receipt as $cell) {
            $division = $this->divisionOn($cell['u'], $cell['d']);
            if ($division === null || ! $this->allowed($actor, $scope, $division, $cell['d'])
                || $this->blockedCell($cell['u'], $cell['d'], false) !== '') {
                throw new HrisError('undo_needs_review', 'Hak akses atau perlindungan jadwal berubah; impor perlu ditinjau.', 409);
            }
        }
        $undo = function () use ($db, $id, $receipt, $actor, $batch): array {
            $changed = $db->table('hris_roster_impor')->where('id', $id)->where('status', 'APPLIED')->update(['status' => 'UNDOING', 'updated_at' => now()]);
            if ($changed !== 1) {
                throw new HrisError('conflict', 'Impor sedang diproses; muat ulang statusnya.', 409);
            }
            $state = $this->jadwal->undoCellBatch($receipt);
            if ($state !== 'undone') {
                $db->table('hris_roster_impor')->where('id', $id)->update(['status' => 'NEEDS_REVIEW', 'needs_review_reason' => 'Kepemilikan sel berubah.', 'updated_at' => now()]);

                return ['id' => $id, 'status' => 'NEEDS_REVIEW'];
            }
            $undoSimpanId = (string) Str::ulid();
            $db->transaction(function () use ($db, $id, $actor, $receipt, $batch, $undoSimpanId): void {
                $db->table('hris_roster_impor')->where('id', $id)->update(['status' => 'UNDONE', 'undo_simpan_id' => $undoSimpanId, 'updated_at' => now()]);
                $cells = DB::connection('core')->table('hris_roster_impor_sel')->where('impor_id', $id)->get(['user_id', 'tanggal', 'divisi']);
                $divisions = $cells->mapWithKeys(fn ($cell) => [$cell->user_id.'|'.$cell->tanggal => $cell->divisi]);
                $this->recordBatch($undoSimpanId, $actor, array_map(fn ($c) => ['u' => $c['u'], 'd' => $c['d'], 'divisi' => $divisions[$c['u'].'|'.$c['d']] ?? '', 'before' => $c['target'], 'target' => $c['before']], $receipt), 'Pembatalan impor Talenta '.$batch->id, HrisRosterEvent::SISTEM);
            });

            return ['id' => $id, 'status' => 'UNDONE', 'simpan_id' => $undoSimpanId, 'idempotent' => false];
        };

        $result = JadwalService::onCore() ? $db->transaction($undo) : $undo();
        if ($result['status'] === 'NEEDS_REVIEW') {
            throw new HrisError('undo_needs_review', 'Sebagian jadwal berubah; impor tidak dibatalkan dan perlu ditinjau.', 409);
        }

        return $result;
    }

    private function recordBatch(string $id, array $actor, array $cells, string $note, string $source): void
    {
        $exists = HrisRosterSimpan::query()->whereKey($id)->exists();
        if (! $exists) {
            $dates = array_column($cells, 'd');
            $divisions = array_values(array_unique(array_filter(array_column($cells, 'divisi'))));
            HrisRosterSimpan::query()->create(['id' => $id, 'waktu' => (int) (microtime(true) * 1000), 'aktor' => $actor['name'],
                'aktor_user_id' => $actor['id'], 'peran' => $this->isImporterAdmin($actor) ? 'HR' : 'KEPALA', 'divisi' => $divisions, 'tanggal_dari' => min($dates),
                'tanggal_sampai' => max($dates), 'jumlah_isi' => count($cells), 'jumlah_hapus' => 0, 'jumlah_berubah' => count($cells), 'catatan' => $note]);
        }
        if (HrisRosterEvent::query()->where('simpan_id', $id)->where('catatan', $note)->exists()) {
            return;
        }
        foreach ($cells as $cell) {
            HrisRosterEvent::query()->create(['waktu' => (int) (microtime(true) * 1000), 'aktor' => $actor['name'],
                'sumber' => $source, 'user_id' => $cell['u'], 'divisi_kode' => $cell['divisi'] ?? null,
                'tanggal_kerja' => $cell['d'], 'simpan_id' => $id, 'sel_lama' => $cell['before'], 'sel_baru' => $cell['target'], 'catatan' => $note]);
        }
    }

    private function divisionOn(string $userId, string $date): ?string
    {
        if (array_key_exists($date, $this->placement[$userId] ?? [])) {
            return $this->placement[$userId][$date]['divisi'];
        }

        return $this->penempatan->divisiOn($userId, $date);
    }

    private function primePlacement(array $userIds, array $dates): void
    {
        $this->placement = $this->penempatan->rentang($userIds, array_values(array_unique(array_map('strval', $dates))));
    }

    private function primeBlocked(array $cells): void
    {
        if ($cells === []) {
            $this->blocked = [];

            return;
        }
        $users = array_values(array_unique(array_column($cells, 'u')));
        $dates = array_values(array_unique(array_column($cells, 'd')));
        $min = min($dates);
        $max = max($dates);
        $months = array_values(array_unique(array_map(fn ($date) => substr((string) $date, 0, 7), $dates)));
        $locked = array_flip(HrisPeriode::query()->whereIn('bulan', $months)->where('status', 'TERKUNCI')->pluck('bulan')->all());
        $attendance = [];
        foreach (HrisKetukan::query()->whereIn('user_id', $users)->whereBetween('tanggal_kerja', [$min, $max])->get(['user_id', 'tanggal_kerja']) as $row) {
            $attendance[(string) $row->user_id.'|'.substr((string) $row->tanggal_kerja, 0, 10)] = true;
        }
        $leaves = [];
        foreach (HrisPengajuan::query()->whereIn('user_id', $users)->whereIn('status', ['DISETUJUI', 'MENUNGGU', 'MENUNGGU_HRD'])
            ->whereDate('tgl_mulai', '<=', $max)->whereDate('tgl_selesai', '>=', $min)->get(['user_id', 'tgl_mulai', 'tgl_selesai']) as $row) {
            $leaves[(string) $row->user_id][] = [
                $row->tgl_mulai instanceof \DateTimeInterface ? $row->tgl_mulai->format('Y-m-d') : substr((string) $row->tgl_mulai, 0, 10),
                $row->tgl_selesai instanceof \DateTimeInterface ? $row->tgl_selesai->format('Y-m-d') : substr((string) $row->tgl_selesai, 0, 10),
            ];
        }
        $this->blocked = [];
        foreach ($cells as $cell) {
            $user = (string) $cell['u'];
            $date = (string) $cell['d'];
            $leave = false;
            foreach ($leaves[$user] ?? [] as [$from, $to]) {
                if ($from <= $date && $date <= $to) {
                    $leave = true;
                    break;
                }
            }
            $this->blocked[$user.'|'.$date] = [
                'terkunci' => isset($locked[substr($date, 0, 7)]),
                'absen' => isset($attendance[$user.'|'.$date]),
                'izin' => $leave,
            ];
        }
    }

    private function allowed(array $actor, HrisLingkup $scope, string $division, string $date): bool
    {
        if (app(OfficeAccess::class)->isModuleAdmin((string) $actor['id'], 'hris')
            || app(OfficeAccess::class)->isSuperadmin((string) $actor['id'])) {
            return true;
        }

        return in_array($division, $scope->headDivisi($actor), true);
    }

    private function isImporterAdmin(array $actor): bool
    {
        $access = app(OfficeAccess::class);

        return $access->isModuleAdmin((string) $actor['id'], 'hris') || $access->isSuperadmin((string) $actor['id']);
    }

    private function publicIssues(array $issues): array
    {
        $out = [];
        foreach ($issues as $issue) {
            $code = (string) ($issue['kode'] ?? 'ADA_DATA_BELUM_DIPETAKAN');
            $out[$code] = ['kode' => $code];
        }

        return array_values($out);
    }

    private function blockedCell(string $user, string $date, bool $includePast = true): string
    {
        $facts = $this->blocked[$user.'|'.$date] ?? null;
        if ($facts !== null) {
            if ($includePast && $date < now('Asia/Jakarta')->toDateString()) {
                return 'TANGGAL_LAMPAU';
            }
            if ($facts['terkunci']) {
                return 'PERIODE_TERKUNCI';
            }
            if ($facts['absen']) {
                return 'SUDAH_ABSEN';
            }
            if ($facts['izin']) {
                return 'ADA_PENGAJUAN_IZIN';
            }

            return '';
        }
        if ($includePast && $date < now('Asia/Jakarta')->toDateString()) {
            return 'TANGGAL_LAMPAU';
        }
        if (app(HrisPeriodeKunci::class)->terkunci($date)) {
            return 'PERIODE_TERKUNCI';
        }
        if (HrisKetukan::query()->where('user_id', $user)->whereDate('tanggal_kerja', $date)->exists()) {
            return 'SUDAH_ABSEN';
        }
        if (HrisPengajuan::query()->where('user_id', $user)->whereIn('status', ['DISETUJUI', 'MENUNGGU', 'MENUNGGU_HRD'])
            ->whereDate('tgl_mulai', '<=', $date)->whereDate('tgl_selesai', '>=', $date)->exists()) {
            return 'ADA_PENGAJUAN_IZIN';
        }

        return '';
    }
}
