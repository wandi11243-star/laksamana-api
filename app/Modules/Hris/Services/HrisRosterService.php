<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisRosterEvent;
use App\Modules\Hris\Models\HrisRosterStatus;
use App\Modules\Jadwal\Services\JadwalService;
use App\Support\Divisi;
use App\Support\JsonDoc;
use Illuminate\Support\Str;

/**
 * The roster in HRIS (J6–J7, ADR-0012): the monthly grid per shift Divisi,
 * cell writes, the warnings, the recap and "Jadwal Saya". Cells stay in
 * Jadwal's storage and are written through JadwalService, so the old panel
 * shows the same roster during the parallel run.
 *
 * Who writes: HR any shift Divisi (and Nonshift crew), a Kepala Divisi only
 * the crew of the Divisi they head. The legacy "anyone while no head is
 * configured" rule does not apply here: HRIS checks every row itself and
 * then writes with jadwal admin authority.
 */
final class HrisRosterService
{
    /** Leave codes are never stamped by hand; only an approved request writes them. */
    private const KUNCI_MANUAL = ['CUTI', 'IZIN', 'LAIN'];

    public function __construct(
        private readonly JadwalService $jadwal,
        private readonly HrisShiftService $shift,
        private readonly HrisAuditService $audit,
        private readonly HrisRosterEventService $event,
        private readonly HrisPeriodeKunci $periode,
        private readonly HrisPenempatanTanggal $penempatan,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    /** @return array{0:string,1:string} first and last day of YYYY-MM */
    private static function rentang(string $bulan): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) {
            throw new HrisError('validation_failed', 'Bulan harus YYYY-MM.', 422);
        }

        return [$bulan.'-01', date('Y-m-t', strtotime($bulan.'-01'))];
    }

    /** @return array<int,array{user_id:string,nama:string,jabatan:?string}> active crew of one Divisi */
    public function kru(string $divisi): array
    {
        $jabatan = HrisKaryawan::query()->with('jabatan')->get()
            ->mapWithKeys(fn (HrisKaryawan $k) => [$k->user_id => $k->jabatan?->nama])->all();
        $out = [];
        foreach ($this->jadwal->rosterWithDivisi() as $r) {
            $r = (array) $r;
            if ((string) ($r['divisi'] ?? '') !== $divisi || (int) ($r['active'] ?? 1) !== 1) {
                continue;
            }
            $uid = (string) ($r['id'] ?? '');
            $out[] = ['user_id' => $uid, 'nama' => (string) ($r['name'] ?? $uid), 'jabatan' => $jabatan[$uid] ?? null];
        }
        usort($out, fn ($a, $b) => strcmp(mb_strtolower($a['nama']), mb_strtolower($b['nama'])));

        return $out;
    }

    /** Members and editable dates for a Divisi in one month. Incomplete
     * history keeps the established current-placement view until HR repairs it. */
    private function kruUntukRentang(string $divisi, string $dari, string $sampai): array
    {
        $jabatan = HrisKaryawan::query()->with('jabatan')->get()->mapWithKeys(fn (HrisKaryawan $k) => [$k->user_id => $k->jabatan?->nama])->all();
        $dates = [];
        for ($date = $dari; $date <= $sampai; $date = date('Y-m-d', strtotime($date.' +1 day'))) {
            $dates[] = $date;
        }
        $rows = array_map(fn ($row) => (array) $row, $this->jadwal->rosterWithDivisi());
        $ids = array_map(fn ($row) => (string) ($row['id'] ?? ''), array_filter($rows, fn ($row) => (int) ($row['active'] ?? 1) === 1));
        $placement = $this->penempatan->rentang($ids, $dates);
        $out = [];
        foreach ($rows as $row) {
            if ((int) ($row['active'] ?? 1) !== 1) {
                continue;
            }
            $userId = (string) ($row['id'] ?? '');
            $current = (string) ($row['divisi'] ?? '');
            $allowedDates = [];
            foreach ($dates as $date) {
                $resolved = $placement[$userId][$date] ?? null;
                $dateDivision = $resolved['divisi'] ?? (($resolved && $resolved['riwayat_lengkap']) ? '' : $current);
                if ($dateDivision === $divisi) {
                    $allowedDates[] = $date;
                }
            }
            if ($allowedDates !== []) {
                $out[] = ['user_id' => $userId, 'nama' => (string) ($row['name'] ?? $userId),
                    'jabatan' => $jabatan[$userId] ?? null, 'allowed_dates' => $allowedDates];
            }
        }
        usort($out, fn ($a, $b) => strcmp(mb_strtolower($a['nama']), mb_strtolower($b['nama'])));

        return $out;
    }

    /** The monthly grid of one shift Divisi. */
    public function bulan(string $bulan, string $divisi): array
    {
        [$dari, $sampai] = self::rentang($bulan);
        $kru = $this->kruUntukRentang($divisi, $dari, $sampai);
        $ids = array_flip(array_column($kru, 'user_id'));
        $kruById = array_column($kru, null, 'user_id');
        $sel = array_values(array_filter($this->jadwal->readAll($dari, $sampai)['sel'],
            fn ($c) => isset($ids[(string) $c['u']]) && in_array((string) $c['d'], $kruById[(string) $c['u']]['allowed_dates'] ?? [], true)));
        $dipakai = array_flip(array_map(fn ($c) => (string) $c['t'], $sel));
        $shift = array_values(array_filter($this->shift->list(), fn ($x) => isset($dipakai[$x['kode']])
            || ($x['aktif'] && ($x['divisi'] === [] || in_array($divisi, $x['divisi'], true)))));
        $hari = [];
        for ($d = $dari; $d <= $sampai; $d = date('Y-m-d', strtotime($d.' +1 day'))) {
            $hari[] = $d;
        }

        return ['bulan' => $bulan, 'divisi' => $divisi, 'hari' => $hari, 'kru' => $kru,
            'sel' => $sel, 'shift' => $shift, 'aturan' => $this->aturan()];
    }

    /** Existing J7 warning rules, summarized across every crew member in a month. */
    public function peringatanBulan(string $bulan, string $divisi): array
    {
        [$dari, $sampai] = self::rentang($bulan);
        $hari = [];
        for ($tgl = $dari; $tgl <= $sampai; $tgl = date('Y-m-d', strtotime($tgl.' +1 day'))) {
            $hari[] = $tgl;
        }
        $orang = [];
        foreach ($this->kruUntukRentang($divisi, $dari, $sampai) as $k) {
            $orang[(string) $k['user_id']] = array_fill_keys($k['allowed_dates'], true);
        }
        $defs = [];
        foreach ($this->shift->list() as $shift) {
            $defs[$shift['kode']] = $shift;
        }

        return $this->peringatan($orang, $defs);
    }

    /**
     * Write cells. $bolehDivisi = the shift Divisi the caller may edit, null
     * for HR (every Divisi and Nonshift crew).
     *
     * @param  array<int,string>|null  $bolehDivisi
     * @return array{isi:int,hapus:int,peringatan:array<int,string>}
     */
    /**
     * Write roster cells. A Kepala Divisi publishes directly (owner decision
     * 2026-10-24) but only from today on; past dates are HR's, and nobody
     * writes inside a locked period. Every save that changed a cell is
     * logged for HR (hris_roster_simpan) with its cell events.
     */
    public function simpan(?array $bolehDivisi, array $isi, array $hapus, string $by, string $byId = '', string $catatan = ''): array
    {
        $defs = [];
        foreach ($this->shift->list() as $x) {
            $defs[$x['kode']] = $x;
        }
        $rows = [];
        $hapusRows = [];
        $orang = [];
        $manual = [];
        foreach ($isi as $c) {
            $c = is_array($c) ? $c : [];
            [$uid, $tgl] = $this->assertBaris($c, $bolehDivisi);
            $t = self::s($c['t'] ?? '');
            $def = $defs[$t] ?? throw new HrisError('validation_failed', "Shift {$t} tidak dikenal.", 422);
            if (! $def['aktif']) {
                throw new HrisError('validation_failed', "Shift {$def['nama']} sudah nonaktif.", 422);
            }
            $div = $this->penempatan->divisiOn($uid, $tgl)
                ?? ($this->penempatan->historyComplete($uid, $tgl) ? Divisi::NONSHIFT : $this->jadwal->divisiUser($uid));
            if ($def['divisi'] !== [] && ! in_array($div, $def['divisi'], true)) {
                throw new HrisError('validation_failed', "Shift {$def['nama']} bukan untuk Divisi {$div}.", 422);
            }
            if (in_array($t, self::KUNCI_MANUAL, true)) {
                $manual[] = ['u' => $uid, 'tanggal' => $tgl, 'kode' => $t];
            }
            // A block shift takes its hours from the master (J4).
            $berblok = count($def['blok']) >= 2;
            $rows[] = ['u' => $uid, 'd' => $tgl, 't' => $t,
                'm' => $berblok ? '' : self::jam($c['m'] ?? ''), 's' => $berblok ? '' : self::jam($c['s'] ?? ''),
                'n' => mb_substr(self::s($c['n'] ?? ''), 0, 120)];
            $orang[$uid][] = $tgl;
        }
        foreach ($hapus as $c) {
            $c = is_array($c) ? $c : [];
            [$uid, $tgl] = $this->assertBaris($c, $bolehDivisi);
            $hapusRows[] = ['u' => $uid, 'd' => $tgl];
            $orang[$uid][] = $tgl;
        }
        if ($manual !== []) {
            throw new HrisError('cuti_tak_bisa_manual',
                'Cuti, izin, dan lain-lain hanya bisa ditulis lewat pengajuan yang disetujui.', 422, $manual);
        }
        $terkunci = $this->selTerkunci($rows, $hapusRows);
        if ($terkunci !== []) {
            throw new HrisError('cuti_terkunci',
                'Sel cuti/izin yang didukung pengajuan disetujui hanya bisa diubah lewat alur pengajuan.', 422, $terkunci);
        }
        if ($rows === [] && $hapusRows === []) {
            return ['isi' => 0, 'hapus' => 0, 'berubah' => 0, 'peringatan' => []];
        }
        $tanggal = array_merge(...array_values($orang));
        foreach (array_unique(array_map(fn ($t) => substr($t, 0, 7).'-01', $tanggal)) as $bulan) {
            $this->periode->pastikanTerbuka($bulan);
        }
        $kunci = $this->kunciTersentuh($rows, $hapusRows);
        $r = $this->jadwal->saveCells($rows, $hapusRows, 'HRIS:'.$by,
            ['id' => '', 'name' => $by, 'adminModules' => ['jadwal']], true);
        $this->audit->record($by, 'roster_disimpan', 'jadwal_sel', '', ['isi' => count($rows), 'hapus' => count($hapusRows)]);
        $simpanId = (string) Str::ulid();
        $berubah = $this->catatEvent($kunci, $r['before'] ?? [], $by, $defs, $simpanId);
        if ($berubah > 0) {
            $uidSet = array_values(array_unique(array_map(fn ($c) => (string) ($c['u'] ?? ''), $kunci)));
            $divByUser = HrisKaryawan::query()->whereIn('user_id', $uidSet)->pluck('divisi_id', 'user_id')->all();
            $divById = HrisDivisi::query()->pluck('kode', 'id')->all();
            $idByCode = HrisDivisi::query()->pluck('id', 'kode')->all();
            foreach ($kunci as $key => $cell) {
                $old = ($r['before'] ?? [])[$key] ?? null;
                $new = ! empty($cell['hapus']) ? null : ['kode' => (string) ($cell['t'] ?? ''),
                    'm' => self::s($cell['m'] ?? ''), 's' => self::s($cell['s'] ?? ''), 'n' => self::s($cell['n'] ?? '')];
                if ($this->selSama($old, $new)) {
                    continue;
                }
                [$uid, $date] = explode('|', $key, 2);
                $historicalCode = $this->penempatan->divisiOn($uid, $date);
                $divisiId = (string) ($historicalCode !== null ? ($idByCode[$historicalCode] ?? '') : ($divByUser[$uid] ?? ''));
                $code = (string) ($divById[$divisiId] ?? '');
                if ($divisiId === '' || $code === '') {
                    continue;
                }
                $status = HrisRosterStatus::query()->where('bulan', substr($date, 0, 7))->where('divisi_id', $divisiId)
                    ->whereNotNull('selesai_at')->first();
                if ($status) {
                    $status->fill(['selesai_at' => null, 'selesai_oleh_id' => null, 'selesai_oleh' => null])->save();
                    $this->audit->record($by, 'roster_selesai_dihapus_perubahan', 'hris_roster_status', $status->id,
                        ['bulan' => substr($date, 0, 7), 'tanggal' => $date, 'alasan' => 'sel_roster_berubah']);
                }
            }
        }
        $divisi = [];
        foreach ($orang as $uid => $dates) {
            foreach ($dates as $date) {
                $divisi[] = $this->penempatan->divisiOn((string) $uid, (string) $date) ?? $this->jadwal->divisiUser((string) $uid);
            }
        }
        $this->event->catatSimpan($simpanId, $by, $byId, $bolehDivisi === null, $divisi,
            min($tanggal), max($tanggal), count($rows), count($hapusRows), $berubah, $catatan);
        if ($berubah > 0) {
            $this->pushJadwalBerubah($kunci, $r['before'] ?? [], $defs);
        }

        return ['isi' => (int) ($r['isi'] ?? count($rows)), 'hapus' => (int) ($r['hapus'] ?? count($hapusRows)),
            'berubah' => $berubah, 'peringatan' => $this->peringatan($orang, $defs)];
    }

    /**
     * Tell each crew member whose shift from today on really changed (push,
     * HRIS app). One notification per person per save, naming up to three dates.
     *
     * @param  array<string,array<string,mixed>>  $kunci
     * @param  array<string,mixed>  $before
     * @param  array<string,array<string,mixed>>  $defs
     */
    private function pushJadwalBerubah(array $kunci, array $before, array $defs): void
    {
        $hariIni = PunchRules::tglWib(PunchRules::ms());
        $orang = [];
        foreach ($kunci as $key => $cell) {
            [$uid, $date] = explode('|', (string) $key, 2) + ['', ''];
            if ($uid === '' || $date < $hariIni) {
                continue;
            }
            $new = ! empty($cell['hapus']) ? null : ['kode' => (string) ($cell['t'] ?? ''),
                'm' => self::s($cell['m'] ?? ''), 's' => self::s($cell['s'] ?? ''), 'n' => self::s($cell['n'] ?? '')];
            if ($this->selSama($before[$key] ?? null, $new)) {
                continue;
            }
            $orang[$uid][$date] = $new === null ? 'dihapus' : (string) ($defs[$new['kode']]['nama'] ?? $new['kode']);
        }
        foreach ($orang as $uid => $hari) {
            ksort($hari);
            $bagian = [];
            foreach (array_slice($hari, 0, 3, true) as $tgl => $nama) {
                $bagian[] = HrisPush::tgl($tgl).' '.$nama;
            }
            $sisa = count($hari) - count($bagian);
            HrisPush::kirim([(string) $uid], 'Jadwal kamu diperbarui',
                implode(', ', $bagian).($sisa > 0 ? " dan {$sisa} hari lain" : ''), '/jadwal', 'hris-jadwal');
        }
    }

    /** @return array<string,array<string,mixed>> key `u|d` => row (+hapus flag) */
    private function kunciTersentuh(array $rows, array $hapusRows): array
    {
        $kunci = [];
        foreach ($rows as $c) {
            $kunci[(string) ($c['u'] ?? '').'|'.(string) ($c['d'] ?? '')] = $c;
        }
        foreach ($hapusRows as $c) {
            $kunci[(string) ($c['u'] ?? '').'|'.(string) ($c['d'] ?? '')] = $c + ['hapus' => true];
        }

        return $kunci;
    }

    /**
     * Cells the save may not touch: an existing leave cell (CUTI/IZIN, or an
     * OFF carrying a PH note) backed by an approved request overlapping that
     * date. Rewriting the same code is idempotent and stays allowed, so old
     * unapproved cells can still be cleaned by hand.
     *
     * @return array<int,array{u:string,tanggal:string,kode:string}>
     */
    private function selTerkunci(array $rows, array $hapusRows): array
    {
        $kunci = $this->kunciTersentuh($rows, $hapusRows);
        if ($kunci === []) {
            return [];
        }
        $tgls = [];
        $uids = [];
        foreach (array_keys($kunci) as $key) {
            [$uid, $tgl] = explode('|', $key, 2) + [null, null];
            $uids[] = (string) $uid;
            $tgls[] = (string) $tgl;
        }
        $lama = [];
        foreach ($this->jadwal->readAll(min($tgls), max($tgls))['sel'] as $c) {
            $lama[(string) ($c['u'] ?? '').'|'.(string) ($c['d'] ?? '')] = $c;
        }
        $disetujui = $this->pengajuanDisetujui($uids);
        $out = [];
        foreach ($kunci as $key => $c) {
            [$uid, $tgl] = explode('|', $key, 2) + [null, null];
            $old = $lama[$key] ?? null;
            if ($old === null) {
                continue;
            }
            $kodeLama = (string) ($old['t'] ?? '');
            $kodeBaru = ! empty($c['hapus']) ? null : (string) ($c['t'] ?? '');
            if ($kodeBaru !== null && $kodeBaru === $kodeLama) {
                continue;
            }
            if (! self::selPerluDukungan($kodeLama, (string) ($old['n'] ?? ''))) {
                continue;
            }
            if (! self::adaDukungan($disetujui[(string) $uid] ?? [], (string) $tgl)) {
                continue;
            }
            $out[] = ['u' => (string) $uid, 'tanggal' => (string) $tgl, 'kode' => $kodeBaru ?? $kodeLama];
        }

        return $out;
    }

    /** Whether the stored cell only an approved request may explain. */
    private static function selPerluDukungan(string $kode, string $catatan): bool
    {
        if ($kode === 'CUTI' || $kode === 'IZIN') {
            return true;
        }
        if ($kode !== 'OFF') {
            return false;
        }
        // Approved PH writes OFF with a "PH 25 Des" note.
        $n = mb_strtoupper(trim($catatan));

        return $n === 'PH' || str_starts_with($n, 'PH ');
    }

    /**
     * Approved request ranges per user: userId => [[mulai, selesai], …],
     * both ends inclusive (YYYY-MM-DD).
     *
     * @param  array<int,string>  $uids
     * @return array<string,array<int,array{0:string,1:string}>>
     */
    private function pengajuanDisetujui(array $uids): array
    {
        $uids = array_values(array_unique(array_filter(array_map('strval', $uids))));
        if ($uids === []) {
            return [];
        }
        $out = [];
        foreach (HrisPengajuan::query()->whereIn('user_id', $uids)
            ->where('status', HrisPengajuan::DISETUJUI)
            ->get(['user_id', 'tgl_mulai', 'tgl_selesai']) as $p) {
            $mulai = $p->tgl_mulai instanceof \DateTimeInterface ? $p->tgl_mulai->format('Y-m-d') : (string) $p->tgl_mulai;
            $selesai = $p->tgl_selesai instanceof \DateTimeInterface ? $p->tgl_selesai->format('Y-m-d') : (string) $p->tgl_selesai;
            $out[(string) $p->user_id][] = [$mulai, $selesai];
        }

        return $out;
    }

    /** Inclusive overlap of one date with approved ranges. */
    private static function adaDukungan(array $rentang, string $tgl): bool
    {
        foreach ($rentang as [$mulai, $selesai]) {
            if ($mulai <= $tgl && $tgl <= $selesai) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read-only cleanup report: leave cells (CUTI/IZIN, or OFF with a PH
     * note) of one Divisi month with no overlapping approved request.
     *
     * @return array<int,array{user_id:string,nama:string,tanggal:string,kode_roster:string}>
     */
    public function selisihCuti(string $bulan, string $divisi): array
    {
        [$dari, $sampai] = self::rentang($bulan);
        $nama = [];
        foreach ($this->kru($divisi) as $k) {
            $nama[(string) $k['user_id']] = (string) $k['nama'];
        }
        if ($nama === []) {
            return [];
        }
        $disetujui = $this->pengajuanDisetujui(array_keys($nama));
        $out = [];
        foreach ($this->jadwal->readAll($dari, $sampai)['sel'] as $c) {
            $uid = (string) ($c['u'] ?? '');
            $tgl = (string) ($c['d'] ?? '');
            if (! isset($nama[$uid])) {
                continue;
            }
            $kode = (string) ($c['t'] ?? '');
            if (! self::selPerluDukungan($kode, (string) ($c['n'] ?? ''))) {
                continue;
            }
            if (self::adaDukungan($disetujui[$uid] ?? [], $tgl)) {
                continue;
            }
            $out[] = ['user_id' => $uid, 'nama' => $nama[$uid], 'tanggal' => $tgl, 'kode_roster' => $kode];
        }
        usort($out, fn ($a, $b) => [$a['tanggal'], $a['user_id']] <=> [$b['tanggal'], $b['user_id']]);

        return $out;
    }

    /** One roster event per cell the manual/batch/clear write changed. */
    private function catatEvent(array $kunci, array $lama, string $by, array $defs, string $simpanId): int
    {
        if ($kunci === []) {
            return 0;
        }
        $n = 0;
        $uids = [];
        foreach (array_keys($kunci) as $k) {
            [$uid] = explode('|', $k, 2) + [null];
            if ($uid) {
                $uids[$uid] = true;
            }
        }
        $divisi = [];
        foreach (HrisKaryawan::query()->with('divisi')->whereIn('user_id', array_keys($uids))->get() as $k) {
            $divisi[(string) $k->user_id] = $k->divisi;
        }
        foreach ($kunci as $k => $c) {
            [$uid, $tgl] = explode('|', $k, 2) + [null, null];
            $sebelum = $lama[$k] ?? null;
            $sesudah = ! empty($c['hapus']) ? null : ['kode' => (string) ($c['t'] ?? ''),
                'm' => self::s($c['m'] ?? ''), 's' => self::s($c['s'] ?? ''), 'n' => self::s($c['n'] ?? '')];
            if ($this->selSama($sebelum, $sesudah)) {
                continue;
            }
            $n++;
            $this->event->catat(HrisRosterEvent::EDIT_MANUAL, $by, [
                'user_id' => (string) $uid, 'simpan_id' => $simpanId,
                'divisi_kode' => ($divisi[(string) $uid] ?? null)?->kode,
                'divisi_nama' => ($divisi[(string) $uid] ?? null)?->nama,
                'tanggal_kerja' => (string) $tgl,
                'sel_lama' => $sebelum === null ? null : $this->potretSel($sebelum, $defs),
                'sel_baru' => $sesudah === null ? null : $this->potretSel($sesudah, $defs),
            ]);
        }

        return $n;
    }

    private static function selSama(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return (string) ($a['t'] ?? '') === (string) ($b['kode'] ?? '')
            && self::s($a['m'] ?? '') === self::s($b['m'] ?? '')
            && self::s($a['s'] ?? '') === self::s($b['s'] ?? '');
    }

    private function potretSel(array $c, array $defs): array
    {
        $kode = (string) ($c['t'] ?? $c['kode'] ?? '');
        $def = $defs[$kode] ?? [];
        $m = self::s($c['m'] ?? '');
        $s = self::s($c['s'] ?? '');

        return ['kode' => $kode, 'nama' => (string) ($def['nama'] ?? ''),
            'mulai' => $m !== '' ? $m : (string) ($def['mulai'] ?? ''),
            'selesai' => $s !== '' ? $s : (string) ($def['selesai'] ?? ''),
            'blok' => $def['blok'] ?? [], 'libur' => (bool) ($def['libur'] ?? false),
            'm' => $m, 's' => $s, 'n' => self::s($c['n'] ?? '')];
    }

    /** @return array{0:string,1:string} [userId, date] after the Divisi check */
    private function assertBaris(array $c, ?array $bolehDivisi): array
    {
        $uid = self::s($c['u'] ?? '');
        $tgl = PunchRules::tglValid($c['d'] ?? '');
        if ($uid === '' || $tgl === '') {
            throw new HrisError('validation_failed', 'Setiap sel butuh u dan d (YYYY-MM-DD).', 422);
        }
        if ($bolehDivisi !== null) {
            $div = $this->penempatan->divisiOn($uid, $tgl)
                ?? ($this->penempatan->historyComplete($uid, $tgl) ? Divisi::NONSHIFT : $this->jadwal->divisiUser($uid));
            if ($div === Divisi::NONSHIFT || ! in_array($div, $bolehDivisi, true)) {
                throw new HrisError('forbidden', 'Jadwal kru ini hanya bisa diatur HR atau Kepala Divisinya.', 403);
            }
            if ($tgl < PunchRules::tglWib(PunchRules::ms())) {
                throw new HrisError('tanggal_lewat',
                    'Jadwal tanggal yang sudah lewat hanya bisa diubah HR ('.$tgl.').', 403, ['tanggal' => $tgl]);
            }
        }

        return [$uid, $tgl];
    }

    /**
     * J7 warnings (never a block): more than maksBeruntun working days in a
     * row, or less than jedaMin hours between two shifts, around the dates
     * just written.
     *
     * @param  array<string,array<int,string>>  $orang  userId => touched dates
     * @param  array<string,array<string,mixed>>  $defs
     * @return array<int,string>
     */
    private function peringatan(array $orang, array $defs): array
    {
        $aturan = $this->aturan();
        $maks = $aturan['maksBeruntun'];
        $out = [];
        foreach ($orang as $uid => $tgl) {
            $dates = array_is_list($tgl) ? $tgl : array_keys($tgl);
            sort($dates);
            if ($dates === []) {
                continue;
            }
            $allowedDates = array_fill_keys($dates, true);
            $dari = date('Y-m-d', strtotime($dates[0].' -'.$maks.' days'));
            $sampai = date('Y-m-d', strtotime(end($dates).' +'.$maks.' days'));
            $sel = [];
            foreach ($this->jadwal->shiftRange($uid, $dari, $sampai)['rows'] as $r) {
                $date = (string) $r['d'];
                if (isset($allowedDates[$date])) {
                    $sel[$date] = $r;
                }
            }
            $nama = $uid;
            foreach ($this->jadwal->rosterWithDivisi() as $x) {
                $x = (array) $x;
                if ((string) ($x['id'] ?? '') === $uid) {
                    $nama = (string) ($x['name'] ?? $uid);
                    break;
                }
            }
            $beruntun = 0;
            $terpanjang = 0;
            $jedaMin = null;
            for ($d = $dari; $d <= $sampai; $d = date('Y-m-d', strtotime($d.' +1 day'))) {
                $c = $sel[$d] ?? null;
                $kerja = $c !== null && empty($c['libur']);
                $beruntun = $kerja ? $beruntun + 1 : 0;
                $terpanjang = max($terpanjang, $beruntun);
                $besok = $sel[date('Y-m-d', strtotime($d.' +1 day'))] ?? null;
                if ($kerja && $besok !== null && empty($besok['libur'])) {
                    $jeda = self::jedaJam($c, $besok);
                    if ($jeda !== null && ($jedaMin === null || $jeda < $jedaMin)) {
                        $jedaMin = $jeda;
                    }
                }
            }
            if ($terpanjang > $maks) {
                $out[] = "{$nama}: {$terpanjang} hari masuk beruntun tanpa libur (batas {$maks}).";
            }
            if ($jedaMin !== null && $jedaMin < $aturan['jedaMin']) {
                $out[] = "{$nama}: jeda antar shift hanya {$jedaMin} jam (batas {$aturan['jedaMin']}).";
            }
        }

        return $out;
    }

    /** Hours between the end of one day's shift and the start of the next day's. */
    private static function jedaJam(array $hariIni, array $besok): ?float
    {
        $m1 = PunchRules::jamKeMenit($hariIni['m'] ?? '');
        $s1 = PunchRules::jamKeMenit($hariIni['s'] ?? '');
        $m2 = PunchRules::jamKeMenit($besok['m'] ?? '');
        if ($m1 < 0 || $s1 < 0 || $m2 < 0) {
            return null;
        }
        $selesai = $s1 <= $m1 ? $s1 + 1440 : $s1;

        return round((1440 + $m2 - $selesai) / 60, 1);
    }

    /** @return array{maksBeruntun:int,jedaMin:int} */
    public function aturan(): array
    {
        $b = JsonDoc::toArray($this->jadwal->setting());

        return ['maksBeruntun' => (int) ($b['maksBeruntun'] ?? 0) > 0 ? (int) $b['maksBeruntun'] : 6,
            'jedaMin' => array_key_exists('jedaMin', $b) && is_numeric($b['jedaMin'])
                ? (int) $b['jedaMin'] : 10];
    }

    public function simpanAturan(array $in, string $by): array
    {
        $b = JsonDoc::toArray($this->jadwal->setting());
        foreach (['maksBeruntun' => [1, 31], 'jedaMin' => [0, 24]] as $k => [$min, $max]) {
            if (! array_key_exists($k, $in)) {
                continue;
            }
            if (! is_numeric($in[$k]) || (int) $in[$k] < $min || (int) $in[$k] > $max) {
                throw new HrisError('validation_failed', "{$k} harus {$min}–{$max}.", 422);
            }
            $b[$k] = (int) $in[$k];
        }
        $this->jadwal->saveSetting($b, 'HRIS:'.$by);
        $this->audit->record($by, 'aturan_roster_disimpan', 'jadwal_setting', '', $in);

        return $this->aturan();
    }

    /** J6 recap: per crew member, shift counts, working and off days, empty days. */
    public function rekap(string $bulan, string $divisi): array
    {
        $g = $this->bulan($bulan, $divisi);
        $defs = [];
        foreach ($g['shift'] as $x) {
            $defs[$x['kode']] = $x;
        }
        $per = [];
        foreach ($g['sel'] as $c) {
            $per[(string) $c['u']][(string) $c['d']] = (string) $c['t'];
        }
        $out = [];
        foreach ($g['kru'] as $k) {
            $sel = $per[$k['user_id']] ?? [];
            $hitung = array_count_values($sel);
            $kerja = 0;
            foreach ($sel as $t) {
                if (! ($defs[$t]['libur'] ?? false)) {
                    $kerja++;
                }
            }
            $hariTerikat = count($k['allowed_dates'] ?? $g['hari']);
            $out[] = $k + ['per_shift' => $hitung, 'hari_kerja' => $kerja,
                'hari_libur' => count($sel) - $kerja, 'kosong' => max(0, $hariTerikat - count($sel))];
        }

        return ['bulan' => $bulan, 'divisi' => $divisi, 'shift' => $g['shift'], 'kru' => $out];
    }

    /** "Jadwal Saya": the caller's own cells with their shift's name, colour and blocks. */
    public function jadwalSaya(string $userId, string $dari, string $sampai): array
    {
        $dari = PunchRules::tglValid($dari);
        $sampai = PunchRules::tglValid($sampai);
        if ($dari === '' || $sampai === '' || $sampai < $dari || strtotime($sampai) - strtotime($dari) > 62 * 86400) {
            throw new HrisError('validation_failed', 'Rentang dari–sampai harus YYYY-MM-DD, paling panjang 62 hari.', 422);
        }
        $defs = [];
        foreach ($this->shift->list() as $x) {
            $defs[$x['kode']] = $x;
        }
        $out = [];
        foreach ($this->jadwal->shiftRange($userId, $dari, $sampai)['rows'] as $r) {
            $d = $defs[(string) $r['t']] ?? null;
            $out[] = ['tanggal' => (string) $r['d'], 'kode' => (string) $r['t'],
                'nama' => $d['nama'] ?? (string) $r['t'], 'warna' => $d['warna'] ?? '',
                'mulai' => (string) $r['m'], 'selesai' => (string) $r['s'],
                'blok' => count($d['blok'] ?? []) >= 2 ? $d['blok'] : [],
                'libur' => ! empty($r['libur'])];
        }
        usort($out, fn ($a, $b) => strcmp($a['tanggal'], $b['tanggal']));

        return $out;
    }

    private static function jam(mixed $v): string
    {
        $v = self::s($v);
        if ($v !== '' && PunchRules::jamKeMenit($v) < 0) {
            throw new HrisError('validation_failed', 'Jam harus HH:MM.', 422);
        }

        return $v;
    }
}
