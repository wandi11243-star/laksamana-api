<?php

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Account\Services\AccountService;
use App\Modules\Hris\Models\HrisIzinJenis;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Services\HrisAttendanceService;
use App\Modules\Hris\Services\HrisCalendarService;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisPayrollRunService;
use App\Modules\Hris\Services\HrisSettingsService;
use App\Modules\Hris\Services\PunchRules;
use App\Modules\Jadwal\Services\JadwalService;
use App\Support\JsonDoc;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

/*
 * Shared fixtures for the HRIS B1 tests. HRIS is greenfield on `core`;
 * Jadwal/account reads go through their own services on whatever storage
 * they are on. One Sanctum identity per test (the guard caches its user),
 * so cross-identity setup goes through the services directly.
 */

/** Grant `hris` and return a Sanctum token for the user. */
/** The harness empties core tables after migrating, so the seeded kinds are recreated here. */
function hrisIzinJenisId(string $nama = 'Sakit'): string
{
    $defaults = [
        'dibayar' => $nama === 'Sakit',
        'wajib_bukti' => true,
        'aktif' => true,
        'tanpa_kepala' => $nama === 'Sakit',
        'bukti_rahasia' => $nama === 'Sakit',
        'bukti_galeri' => $nama === 'Sakit',
        'mundur_koreksi' => false, // fixed past dates in older tests
        'batas_dibayar_hari' => null,
    ];

    return (string) HrisIzinJenis::query()->firstOrCreate(['nama' => $nama], $defaults)->id;
}

function hrisToken(string $uid): string
{
    app(AccountService::class)->setModuleAccessCore('test', $uid, 'hris', true);

    return loginAs(officeUser($uid));
}

/** Make the user HR: a module admin of hris (plus the module grant). */
function hrisMakeHr(string $uid): void
{
    app(AccountService::class)->setModuleAccessCore('test', $uid, 'hris', true);
    app(AccountRepository::class)->grantAdmin($uid, 'hris');
    app(OfficeAccess::class)->forgetUser($uid);
}

/** Reset HRIS settings to known defaults, with overrides. */
function hrisSettings(array $over = []): array
{
    return app(HrisSettingsService::class)->save($over + [
        'awalMenit' => 180, 'toleransiTelat' => 5,
        'akurasiMaks' => 100, 'pulangLewatMenit' => 180,
        'durasiKerja' => ['default' => 540, 'orang' => []],
        'tanpaShiftBoleh' => false, 'hr' => [],
    ]);
}

/** Add the user to the Finance list without disturbing the other settings. */
function hrisMakeFinance(string $uid): void
{
    $svc = app(HrisSettingsService::class);
    $ids = $svc->get('finance', []);
    $ids = is_array($ids) ? array_values(array_filter(array_map(
        fn ($x) => trim((string) $x), $ids), fn (string $x) => $x !== '')) : [];
    if (! in_array($uid, $ids, true)) {
        $ids[] = $uid;
    }
    $svc->save(['finance' => $ids]);
}

/** Run a service call that must fail and return its HrisError. */
function hrisError(callable $fn): HrisError
{
    try {
        $fn();
    } catch (HrisError $e) {
        return $e;
    }
    test()->fail('Panggilan seharusnya gagal dengan HrisError.');

    return new HrisError('uji', 'tidak tercapai', 500);
}

/** The stored sidik_draf a client would send with its approval. */
function hrisSidikRun(string $bulan): string
{
    return (string) HrisPayrollRun::query()->where('bulan', $bulan)->value('sidik_draf');
}

/** One approval (one peran) at service level, binding the stored sidik. */
function hrisSetujuPeran(string $bulan, string $peran, string $uid, ?string $sidik = null): array
{
    return app(HrisPayrollRunService::class)->setuju(hrisMe($uid), $bulan,
        ['peran' => $peran, 'sidik' => $sidik ?? hrisSidikRun($bulan)]);
}

/** Make the user a second owner (superadmin) so the drafter need not fill the owner role. */
function hrisMakeOwner(string $uid): void
{
    app(AccountService::class)->setModuleAccessCore('test', $uid, 'hris', true);
    app(AccountRepository::class)->grantAdmin($uid, '*');
    app(OfficeAccess::class)->forgetUser($uid);
}

/**
 * Approve a draft as Finance at service level. HR drafts and Finance
 * approves, and one test may hold only one Sanctum identity, so cross-role
 * steps go through the service. Default Finance: u-arif, never the drafter.
 */
function hrisSetujuFinance(string $bulan, string $uid = 'u-arif'): array
{
    hrisMakeFinance($uid);

    return hrisSetujuPeran($bulan, 'finance', $uid);
}

/**
 * Give the owner approval (a second superadmin, never the drafter) and, when
 * `$hrOleh` is null, stop there so the test's own HR call lands last. With an
 * HR user id the HR approval follows and the run locks (the third approval).
 * Finance must already have approved (hrisSetujuFinance).
 */
function hrisSetujuOwner(string $bulan, string $owner = 'u-novi', ?string $hrOleh = null): array
{
    hrisMakeOwner($owner);
    $hasil = hrisSetujuPeran($bulan, 'owner', $owner);
    if ($hrOleh !== null) {
        $hasil = hrisSetujuPeran($bulan, 'hr', $hrOleh);
    }

    return $hasil;
}

/**
 * Lock a drafted run through the three approvals at service level: Finance
 * and a second owner first, then HR as the third (which locks). Replaces the
 * old standalone lock call; a failing lock precondition throws from here.
 */
function hrisKunciRun(string $bulan, string $hrOleh = 'u-admin', string $finance = 'u-arif', string $owner = 'u-novi'): array
{
    $run = HrisPayrollRun::query()->where('bulan', $bulan)->first();
    if (! $run || ! (bool) $run->setuju_finance) {
        hrisSetujuFinance($bulan, $finance);
    }

    return hrisSetujuOwner($bulan, $owner, $hrOleh);
}

/**
 * Final approval over HTTP as the token holder (HR; the drafter may approve as
 * hr): the owner approval goes in first through the service, so this call is
 * the third one and carries the lock. Finance must already have approved.
 */
function hrisKunciHttp(string $bulan, array $h, string $owner = 'u-novi'): TestResponse
{
    hrisSetujuOwner($bulan, $owner);

    return test()->postJson("/api/v1/hris/payroll/run/{$bulan}/setuju",
        ['peran' => 'hr', 'sidik' => hrisSidikRun($bulan)], $h);
}

/**
 * Deterministic per-user face descriptor. Each user takes the next row of
 * the 16x16 Sylvester-Hadamard matrix (entries repeated 8x to 128 dims):
 * the same user always matches (distance 0) while two users agree in
 * exactly half the entries (cosine distance 1.0, far above the 0.4
 * threshold), so the enrol duplicate check never misfires in tests.
 */
function hrisWajahSeed(string $uid): array
{
    static $idx = [];
    if (! isset($idx[$uid])) {
        if (count($idx) >= 16) {
            throw new RuntimeException('hrisWajahSeed: pattern pool exhausted');
        }
        $idx[$uid] = count($idx);
    }
    $k = $idx[$uid];
    $out = [];
    for ($j = 0; $j < 16; $j++) {
        $v = 1;
        for ($b = 0; $b < 4; $b++) {
            if ((($k >> $b) & 1) === 1 && ((($j >> $b) & 1) === 1)) {
                $v = -$v;
            }
        }
        for ($r = 0; $r < 8; $r++) {
            $out[] = $v === 1 ? 0.5 : -0.5;
        }
    }

    return $out;
}

/** Enrol the user once (no-op when already enrolled). Needs Storage::fake('local') first. */
function hrisEnrolOnce(string $uid): void
{
    $svc = app(HrisAttendanceService::class);
    if ($svc->faceEnrolled($uid)) {
        return;
    }
    $svc->enrol(hrisMe($uid), ['descriptor' => hrisWajahSeed($uid),
        'model' => 'sface-2021dec-int8', 'consent' => true, 'foto' => hrisFoto()]);
}

/** Punch input carrying the user's own (matching) face. */
function hrisWajahPunch(string $uid, string $arah = 'MASUK', array $extra = []): array
{
    return ['arah' => $arah, 'descriptor' => hrisWajahSeed($uid), 'model' => 'sface-2021dec-int8'] + $extra;
}

function hrisPunch(array $me, array $in, ?int $nowMs = null): array
{
    return app(HrisAttendanceService::class)->recordPunch($me, $in, $nowMs);
}

/** A constant face descriptor (same person) or its negation (another person). */
function hrisDescriptor(float $v = 0.5, int $n = 128): array
{
    return array_fill(0, $n, $v);
}

/** Epoch ms of a WIB wall-clock time (deterministic punch times). */
function hrisMs(int $y, int $mo, int $d, int $h, int $mi): int
{
    return (int) (CarbonImmutable::create($y, $mo, $d, $h, $mi, 0, 'Asia/Jakarta')->timestamp * 1000);
}

/** Y-m-d of a WIB wall-clock time. */
function hrisDate(int $y, int $mo, int $d): string
{
    return sprintf('%04d-%02d-%02d', $y, $mo, $d);
}

/** Plant a national holiday on the date (HR calendar). */
function hrisHoliday(string $tgl, string $nama = 'Libur uji', string $jenis = 'NASIONAL'): void
{
    app(HrisCalendarService::class)->save(['tanggal' => $tgl, 'nama' => $nama, 'jenis' => $jenis], 'test');
}

/** Plant a Jadwal cell as an admin (fabricated admin identity, pure array check). */
function hrisPlantShift(string $uid, string $date, string $kode = 'PAGI', string $m = '08:00', string $s = '17:00'): void
{
    app(JadwalService::class)->saveCells(
        [['u' => $uid, 'd' => $date, 't' => $kode, 'm' => $m, 's' => $s]],
        [],
        'test',
        ['id' => 'u-admin', 'name' => 'Admin', 'adminModules' => ['*']],
    );
}

/** Remove any Jadwal cell of the user on the date. */
function hrisClearShift(string $uid, string $date): void
{
    app(JadwalService::class)->saveCells(
        [],
        [['u' => $uid, 'd' => $date]],
        'test',
        ['id' => 'u-admin', 'name' => 'Admin', 'adminModules' => ['*']],
    );
}

/** Remove the person's default shift (shiftKru) so "no shift" is guaranteed. */
function hrisClearDefaultShift(string $uid): void
{
    $jadwal = app(JadwalService::class);
    $data = JsonDoc::toArray($jadwal->setting());
    if (isset($data['shiftKru']) && is_array($data['shiftKru'])) {
        unset($data['shiftKru'][$uid]);
        $jadwal->saveSetting($data, 'test');
    }
}

/** Give the person a default shift (shiftKru) for the fallback path. */
function hrisSetDefaultShift(string $uid, string $kode, string $m, string $s): void
{
    $jadwal = app(JadwalService::class);
    $data = JsonDoc::toArray($jadwal->setting());
    $shifts = is_array($data['shifts'] ?? null) ? $data['shifts'] : [];
    $shifts[$kode] = ['m' => $m, 's' => $s];
    $data['shifts'] = $shifts;
    $kru = is_array($data['shiftKru'] ?? null) ? $data['shiftKru'] : [];
    $kru[$uid] = $kode;
    $data['shiftKru'] = $kru;
    $jadwal->saveSetting($data, 'test');
}

/** A crew member in u-arif's bar division (or null when the dump has none). */
function hrisBarCrew(): ?string
{
    foreach (app(JadwalService::class)->rosterWithDivisi() as $x) {
        $x = (array) $x;
        if (($x['divisi'] ?? '') === 'bar' && ($x['id'] ?? '') !== '' && $x['id'] !== 'u-arif') {
            return (string) $x['id'];
        }
    }

    return null;
}

/** Clear every roster cell of the user in the month, so tests own the denominator. */
function hrisClearMonth(string $uid, string $bulan): void
{
    $rows = app(JadwalService::class)
        ->shiftRange($uid, $bulan.'-01', date('Y-m-t', strtotime($bulan.'-01')))['rows'] ?? [];
    foreach ($rows as $r) {
        hrisClearShift($uid, (string) ($r['d'] ?? ''));
    }
}

/** Where the punch of the token holder lands, for service-level calls. */
function hrisMe(string $uid): array
{
    $u = officeUser($uid);

    return ['id' => $uid, 'name' => $u['name']];
}

/**
 * Close an earlier MASUK with a PULANG `$menit` minutes later (default 9 h).
 * A MASUK left open on a previous work date now locks the next clock-in
 * (belum_pulang), so tests that punch MASUK on several dates close each day.
 */
function hrisTutup(string $uid, int $masukMs, int $menit = 540): array
{
    return app(HrisAttendanceService::class)->recordPunch(hrisMe($uid),
        hrisWajahPunch($uid, 'PULANG', ['alasan' => 'tutup uji']), $masukMs + $menit * 60000);
}

/** Today's WIB date on the server clock. */
function hrisToday(): string
{
    return PunchRules::tglWib(PunchRules::ms());
}

/** A tiny base64 "photo": enrolment requires one (A3). Fake the disk first. */
function hrisFoto(): string
{
    return base64_encode("\xFF\xD8\xFF\xE0test-jpeg\xFF\xD9");
}
