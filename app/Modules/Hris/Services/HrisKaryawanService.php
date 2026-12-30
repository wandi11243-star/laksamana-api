<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Account\Services\AccountService;
use App\Modules\Account\Services\PinWajibGanti;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisDokumen;
use App\Modules\Hris\Models\HrisGajiStruktur;
use App\Modules\Hris\Models\HrisJabatan;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKaryawanArsip;
use App\Modules\Hris\Models\HrisKaryawanRiwayat;
use App\Modules\Hris\Models\HrisKontrak;
use App\Modules\Hris\Models\HrisWajah;
use App\Support\DataRahasia;
use App\Support\JsonDoc;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Karyawan records (E1–E9, ADR-0012). The login (name, PIN, phone, email,
 * Tim) stays on the Office User and is created through AccountService, so
 * every old panel knows the person; HRIS keeps the HR record.
 *
 * After a write HRIS keeps two legacy views in line: the Jadwal Penempatan
 * Divisi (E5) and the User's HR columns (Jabatan, status kerja, join date,
 * Divisi name — E3). Those writes go to other databases after the core
 * commit; a failure is audited and returned as `peringatan`, never hidden.
 */
final class HrisKaryawanService
{
    /** Status kerja => the Talenta word the old screens show. */
    public const STATUS_TALENTA = ['PROBATION' => 'Probation', 'KONTRAK' => 'Contract',
        'TETAP' => 'Permanent', 'MAGANG' => 'Intern'];

    /** Columns whose changes go to hris_karyawan_riwayat. */
    private const RIWAYAT = ['divisi_id' => 'divisi', 'jabatan_id' => 'jabatan',
        'atasan_user_id' => 'atasan', 'status_kerja' => 'status_kerja'];

    /** @var array<string,array<string,mixed>>|null userId => Office User row */
    private ?array $userMap = null;

    public function __construct(
        private readonly AccountService $account,
        private readonly AccountRepository $users,
        private readonly HrisDivisiService $divisi,
        private readonly HrisJadwalSinkron $jadwal,
        private readonly HrisAuditService $audit,
        private readonly HrisMasterBawaan $bawaan,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    private static function hariIni(): string
    {
        return PunchRules::tglWib(PunchRules::ms());
    }

    // ------------------------------------------------------------------ reads

    /**
     * @param  array<int,string>|null  $scope  user ids the caller may see (null = all)
     * @return array<int,array<string,mixed>>
     */
    public function list(?array $scope, bool $pii, array $f = []): array
    {
        $q = HrisKaryawan::query()->with(['divisi', 'jabatan.level']);
        if ($scope !== null) {
            $q->whereIn('user_id', $scope === [] ? ['__'] : $scope);
        }
        $status = self::s($f['status'] ?? 'aktif');
        if ($status === 'aktif') {
            $q->where(fn ($w) => $w->whereNull('tanggal_keluar')->orWhere('tanggal_keluar', '>=', self::hariIni()));
        } elseif ($status === 'keluar') {
            $q->whereNotNull('tanggal_keluar')->where('tanggal_keluar', '<', self::hariIni());
        }
        if (($d = self::s($f['divisi'] ?? '')) !== '') {
            $q->where('divisi_id', $d);
        }
        // `hanya`: restrict to these user ids (the saring=kontrak|dokumen filter, built by the controller).
        if (isset($f['hanya']) && is_array($f['hanya'])) {
            $q->whereIn('user_id', $f['hanya'] === [] ? ['__'] : $f['hanya']);
        }
        $kepala = $this->kepalaPerDivisi();
        $cari = mb_strtolower(self::s($f['q'] ?? ''));
        $out = [];
        foreach ($q->get() as $k) {
            $row = $this->shape($k, $pii, $kepala);
            if ($cari !== '' && ! str_contains(mb_strtolower($row['nama'].' '.($row['jabatan']['nama'] ?? '')), $cari)) {
                continue;
            }
            $out[] = $row;
        }
        usort($out, fn ($a, $b) => strcmp(mb_strtolower($a['nama']), mb_strtolower($b['nama'])));

        return $out;
    }

    /**
     * Read-only directory for crew (F17): active employees only, with an
     * explicit four-key allowlist `{id, nama, jabatan, divisi}`. Missing
     * position or division values are sent as `null`, never synthesized.
     *
     * @return array<int,array{id:string,nama:string,jabatan:?string,divisi:?string}>
     */
    public function direktori(): array
    {
        $users = $this->userMap();
        $out = [];

        foreach (HrisKaryawan::query()->with(['divisi', 'jabatan'])
            ->where(fn ($w) => $w->whereNull('tanggal_keluar')->orWhere('tanggal_keluar', '>=', self::hariIni()))
            ->get() as $k) {
            $u = $users[(string) $k->user_id] ?? null;
            if (! $u || (int) ($u['active'] ?? 0) !== 1) {
                continue;
            }
            $nama = self::s($u['name'] ?? '');
            if ($nama === '') {
                continue;
            }
            $out[] = $this->bentukDirektori($k, $nama, self::s($u['no_hp'] ?? ''));
        }

        usort($out, fn (array $a, array $b) => strcmp(mb_strtolower($a['nama']), mb_strtolower($b['nama']))
            ?: strcmp($a['id'], $b['id']));

        return $out;
    }

    /**
     * Explicit allowlist projection for one directory row. Never reuses
     * shape() so no PII or internal columns can leak to crew. The work phone
     * number is the one contact field crew may see, so colleagues can reach
     * each other (WhatsApp); email, address, NIK and emergency contacts stay out.
     *
     * @return array{id:string,nama:string,jabatan:?string,divisi:?string,noHp:?string}
     */
    public function bentukDirektori(HrisKaryawan $k, string $nama, string $noHp = ''): array
    {
        $jabatan = $k->jabatan && ($k->jabatan->aktif ?? true) ? self::s($k->jabatan->nama) : '';
        $divisi = $k->divisi && ($k->divisi->aktif ?? true) ? self::s($k->divisi->nama) : '';

        return [
            'id' => (string) ($k->id ?: $k->user_id),
            'nama' => self::s($nama),
            'jabatan' => $jabatan !== '' ? $jabatan : null,
            'divisi' => $divisi !== '' ? $divisi : null,
            'noHp' => $noHp !== '' ? $noHp : null,
        ];
    }

    public function detail(string $userId, bool $pii): array
    {
        $k = $this->find($userId);
        $out = $this->shape($k, $pii, $this->kepalaPerDivisi());
        // Transition hint (P1-2): the legacy shiftKru value, if any, so HR
        // can tell an inherited default from an explicit shift_bawaan.
        // Read-only: attendance still falls back to it when shift_bawaan is empty.
        $out['shift_lama'] = $this->shiftLama($k->user_id);
        $out['bawahan'] = HrisKaryawan::query()->where('atasan_user_id', $k->user_id)
            ->whereNull('tanggal_keluar')->pluck('user_id')->map(fn ($u) => ['user_id' => $u, 'nama' => $this->nama($u)])->all();
        $out['riwayat'] = HrisKaryawanRiwayat::query()->where('karyawan_id', $k->id)
            ->orderByDesc('berlaku_dari')->orderByDesc('created_at')->get()
            ->map(fn (HrisKaryawanRiwayat $r) => [
                'kolom' => $r->kolom, 'dari' => $r->label_lama, 'ke' => $r->label_baru,
                'berlaku_dari' => $r->berlaku_dari->format('Y-m-d'), 'catatan' => $r->catatan,
                'oleh' => $r->dibuat_oleh,
            ])->all();

        return $out;
    }

    /** Legacy shiftKru default for the user, if any (transition read, P1-2). */
    private function shiftLama(string $userId): ?string
    {
        try {
            $kru = JsonDoc::toArray($this->jadwal->setting())['shiftKru'] ?? [];
        } catch (\Throwable) {
            return null;
        }
        $kode = is_array($kru) ? self::s($kru[$userId] ?? '') : '';

        return $kode !== '' ? $kode : null;
    }

    public function find(string $userId): HrisKaryawan
    {
        return HrisKaryawan::query()->with(['divisi', 'jabatan.level'])->where('user_id', self::s($userId))->first()
            ?? throw new HrisError('not_found', 'Karyawan tidak ada.', 404);
    }

    /** Active Office Users without a Karyawan record ("Jadikan karyawan"). */
    public function calon(): array
    {
        $ada = array_flip(HrisKaryawan::withTrashed()->pluck('user_id')->all());
        $out = [];
        foreach ($this->userMap() as $uid => $u) {
            if (! isset($ada[$uid]) && (int) ($u['active'] ?? 0) === 1) {
                $out[] = ['user_id' => $uid, 'nama' => (string) ($u['name'] ?? $uid), 'tim' => (string) ($u['keterangan'] ?? '')];
            }
        }
        usort($out, fn ($a, $b) => strcmp(mb_strtolower($a['nama']), mb_strtolower($b['nama'])));

        return $out;
    }

    /**
     * The org chart (E8): one node per employed Karyawan with its effective
     * superior. With $akar, only that person and everyone below them.
     *
     * @return array<int,array<string,mixed>>
     */
    public function struktur(?string $akar = null): array
    {
        $kepala = $this->kepalaPerDivisi();
        $nodes = [];
        foreach (HrisKaryawan::query()->with(['divisi', 'jabatan.level'])
            ->where(fn ($w) => $w->whereNull('tanggal_keluar')->orWhere('tanggal_keluar', '>=', self::hariIni()))->get() as $k) {
            [$atasan, $otomatis] = $this->atasanEfektif($k, $kepala);
            $nodes[$k->user_id] = ['user_id' => $k->user_id, 'nama' => $this->nama($k->user_id),
                'jabatan' => $k->jabatan?->nama, 'level_urutan' => (int) ($k->jabatan?->level?->urutan ?? 0),
                'divisi_id' => $k->divisi_id, 'divisi' => $k->divisi?->nama,
                'atasan_user_id' => $atasan, 'atasan_otomatis' => $otomatis,
                'kepala' => in_array($k->user_id, $kepala[$k->divisi_id] ?? [], true)];
        }
        // A superior outside the chart (left, or not a Karyawan) makes the node a root.
        foreach ($nodes as $id => $n) {
            if ($n['atasan_user_id'] !== null && ! isset($nodes[$n['atasan_user_id']])) {
                $nodes[$id]['atasan_user_id'] = null;
            }
        }
        if ($akar !== null) {
            $anak = [];
            foreach ($nodes as $n) {
                if ($n['atasan_user_id'] !== null) {
                    $anak[$n['atasan_user_id']][] = $n['user_id'];
                }
            }
            $keep = [];
            $antre = isset($nodes[$akar]) ? [$akar] : [];
            while ($antre) {
                $id = array_shift($antre);
                if (isset($keep[$id])) {
                    continue;
                }
                $keep[$id] = true;
                array_push($antre, ...($anak[$id] ?? []));
            }
            $nodes = array_intersect_key($nodes, $keep);
            if (isset($nodes[$akar])) {
                $nodes[$akar]['atasan_user_id'] = null;
            }
        }

        return array_values($nodes);
    }

    /** User ids in the Divisi that $userId heads (either kind), self included. */
    public function anggotaKepala(string $userId): array
    {
        $divs = $this->divisi->petaKepala()[$userId] ?? [];
        $ids = $divs === [] ? [] : HrisKaryawan::query()->whereIn('divisi_id', $divs)->pluck('user_id')->all();

        return array_values(array_unique([$userId, ...$ids]));
    }

    public function isKepala(string $userId): bool
    {
        return isset($this->divisi->petaKepala()[$userId]);
    }

    // ----------------------------------------------------------------- writes

    /** E3: one form creates the Office User and the Karyawan record. */
    public function create(array $in, string $by): array
    {
        $this->bawaan->pastikan();
        $nama = self::s($in['nama'] ?? '');
        if ($nama === '') {
            throw new HrisError('validation_failed', 'Nama wajib diisi.', 422);
        }
        $isi = $this->isi($in, null);
        $res = $this->account->saveUserCore(['name' => $nama, 'pin' => self::s($in['pin'] ?? ''),
            'keterangan' => self::s($in['tim'] ?? ''), 'noHp' => self::s($in['no_hp'] ?? ''),
            'email' => self::s($in['email'] ?? '')] + $this->kolomHr($isi));
        if (! ($res['ok'] ?? false)) {
            throw new HrisError((string) ($res['error'] ?? 'rejected'), self::pesanAkun($res), 422);
        }
        $uid = (string) $res['id'];
        // HR chose this PIN, so the employee picks an own one at first login.
        app(PinWajibGanti::class)->tandai($uid);
        try {
            $k = HrisKaryawan::query()->create(['user_id' => $uid] + $isi);
        } catch (\Throwable $e) {
            // The User exists but has no record: take the login away again.
            $this->users->setActive($uid, false);
            throw $e;
        }
        $this->audit->record($by, 'karyawan_dibuat', 'hris_karyawan', $k->id, ['user_id' => $uid]);
        $this->userMap = null;

        return $this->setelahTulis($k, $by, true);
    }

    /** "Jadikan karyawan": an existing Office User gets a Karyawan record. */
    public function jadikan(string $userId, array $in, string $by): array
    {
        $this->bawaan->pastikan();
        $userId = self::s($userId);
        $u = $this->users->userById($userId);
        if (! $u) {
            throw new HrisError('not_found', 'User tidak ada.', 404);
        }
        if (HrisKaryawan::withTrashed()->where('user_id', $userId)->exists()) {
            throw new HrisError('sudah_karyawan', 'User ini sudah karyawan.', 409);
        }
        $k = HrisKaryawan::query()->create(['user_id' => $userId] + $this->isi($in, null, $userId));
        $this->audit->record($by, 'karyawan_dibuat', 'hris_karyawan', $k->id, ['user_id' => $userId, 'dari' => 'user']);

        return $this->setelahTulis($k, $by, true);
    }

    public function update(string $userId, array $in, string $by): array
    {
        $k = $this->find($userId);
        HrisDivisiService::assertVersion($k->version, $in);
        $isi = $this->isi($in, $k);
        $this->tolakKolomKontrak($k, $isi);
        $berlaku = PunchRules::tglValid($in['berlaku_dari'] ?? '') ?: self::hariIni();
        $catatan = mb_substr(self::s($in['catatan'] ?? ''), 0, 255) ?: null;
        $divisiBerubah = array_key_exists('divisi_id', $isi) && $isi['divisi_id'] !== $k->divisi_id;
        $jabatanBerubah = array_key_exists('jabatan_id', $isi) && $isi['jabatan_id'] !== $k->jabatan_id;
        // Tim follows Divisi/Jabatan only when it already matched the old
        // proposal (HR applied it). Any failure here leaves Tim untouched.
        $timSebelum = null;
        $timSekarang = '';
        if ($divisiBerubah || $jabatanBerubah) {
            try {
                $timSebelum = app(HrisTimOtomatisService::class)->usulan($k);
                $timSekarang = (string) ($this->users->userById($k->user_id)['keterangan'] ?? '');
            } catch (\Throwable $e) {
                report($e);
                $timSebelum = null;
            }
        }

        DB::connection('core')->transaction(function () use ($k, $isi, $berlaku, $catatan, $by) {
            foreach (self::RIWAYAT as $col => $kolom) {
                if (! array_key_exists($col, $isi) || $isi[$col] === $k->{$col}) {
                    continue;
                }
                HrisKaryawanRiwayat::query()->create(['karyawan_id' => $k->id, 'kolom' => $kolom,
                    'nilai_lama' => $k->{$col}, 'nilai_baru' => $isi[$col],
                    'label_lama' => $this->label($kolom, $k->{$col}), 'label_baru' => $this->label($kolom, $isi[$col]),
                    'berlaku_dari' => $berlaku, 'catatan' => $catatan, 'dibuat_oleh' => mb_substr($by, 0, 120)]);
            }
            $k->fill($isi)->save();
        });
        $this->audit->record($by, 'karyawan_diubah', 'hris_karyawan', $k->id, ['kolom' => array_keys($isi)]);

        $k = $k->fresh(['divisi', 'jabatan.level']);
        $timBaru = null;
        if ($timSebelum !== null) {
            try {
                $timBaru = app(HrisTimOtomatisService::class)->ikutiPerubahan($k, $timSebelum, $timSekarang);
            } catch (\Throwable $e) {
                report($e);
                $timBaru = null;
            }
        }

        return $this->setelahTulis($k, $by, $divisiBerubah, $timBaru);
    }

    /**
     * E9: record the exit. Subordinates and headships must be handed over
     * first. On or before today the login is taken at once; a later date is
     * done by hris:harian on that day.
     */
    public function keluar(string $userId, array $in, string $by): array
    {
        $k = $this->find($userId);
        HrisDivisiService::assertVersion($k->version, $in);
        $tgl = PunchRules::tglValid($in['tanggal'] ?? '');
        $alasan = strtoupper(self::s($in['alasan'] ?? ''));
        if ($tgl === '' || ! in_array($alasan, HrisKaryawan::ALASAN_KELUAR, true)) {
            throw new HrisError('validation_failed', 'Tanggal keluar dan alasan (RESIGN, KONTRAK_HABIS, PHK, LAINNYA) wajib.', 422);
        }
        $bawahan = HrisKaryawan::query()->where('atasan_user_id', $k->user_id)->whereNull('tanggal_keluar')->pluck('user_id')->all();
        if ($bawahan !== []) {
            throw new HrisError('masih_punya_bawahan', 'Pindahkan dulu bawahannya ke atasan lain.', 409,
                ['bawahan' => array_map(fn ($u) => ['user_id' => $u, 'nama' => $this->nama($u)], $bawahan)]);
        }
        if ($this->isKepala($k->user_id)) {
            throw new HrisError('masih_kepala_divisi', 'Ganti dulu Kepala Divisi yang dipegang orang ini.', 409);
        }
        $k->fill(['tanggal_keluar' => $tgl, 'alasan_keluar' => $alasan,
            'catatan_keluar' => mb_substr(self::s($in['catatan'] ?? ''), 0, 255) ?: null])->save();
        $this->audit->record($by, 'karyawan_keluar', 'hris_karyawan', $k->id, ['tanggal' => $tgl, 'alasan' => $alasan]);
        if ($alasan === 'KONTRAK_HABIS') {
            $this->akhiriKontrak($k, $by);
        }

        $peringatan = $tgl <= self::hariIni() ? $this->tutupAkun($k, $by) : [];

        return $this->detail($k->user_id, true) + ['peringatan' => $peringatan];
    }

    /** Undo a recorded exit while the login is still active. */
    public function batalKeluar(string $userId, string $by): array
    {
        $k = $this->find($userId);
        $u = $this->users->userById($k->user_id);
        if (! $u || (int) ($u['active'] ?? 0) !== 1) {
            throw new HrisError('sudah_nonaktif', 'User sudah nonaktif; aktifkan lagi lewat Kelola Akses dulu.', 409);
        }
        $k->fill(['tanggal_keluar' => null, 'alasan_keluar' => null, 'catatan_keluar' => null])->save();
        $this->audit->record($by, 'karyawan_batal_keluar', 'hris_karyawan', $k->id, []);
        $this->bukaKontrak($k, $by);

        return $this->detail($k->user_id, true);
    }

    /** Personal columns cleared on a deleted record; the ones this database lacks are skipped. */
    private const PRIBADI = ['nik', 'nik_hash', 'jenis_kelamin', 'tanggal_lahir', 'tempat_lahir', 'agama',
        'status_nikah', 'golongan_darah', 'alamat', 'alamat_ktp', 'kontak_darurat_nama', 'kontak_darurat_hp',
        'bpjs_tk', 'bpjs_kes'];

    /** Office User errors from AccountService::deleteUserCore, in words HR can act on. */
    private const GAGAL_HAPUS_AKUN = [
        'is_kepala_divisi' => 'Akun ini masih tercatat sebagai Kepala Divisi. Ganti kepalanya dulu.',
        'cannot_delete_admin' => 'Akun superadmin tidak bisa dihapus dari HRIS.',
        'cannot_delete_self' => 'Anda tidak bisa menghapus akun Anda sendiri.',
        'must_deactivate_first' => 'Akun login masih aktif. Catat karyawan keluar dulu.',
    ];

    /**
     * Delete an employee who has already left, together with their Office
     * login (the same account the team app uses). Pay slips, attendance and
     * requests stay for audit and tax: they keep the user id, and the name
     * moves to hris_karyawan_arsip so those screens still show a person.
     *
     * The HR record is soft-deleted (its position history keeps pointing at
     * it) and its personal data is cleared. The archived id is never given to
     * a new account (AccountService::saveUserCore). Salary structure, scheduled
     * raises, enrolled faces and documents go with it, so the last pay must be
     * locked first.
     *
     * @return array{dihapus:bool,nama:string,akun_dihapus:bool}
     */
    public function hapus(string $userId, string $callerId, string $by): array
    {
        $k = $this->find($userId);
        $uid = $k->user_id;
        if ($uid === self::s($callerId)) {
            throw new HrisError('tidak_boleh_diri_sendiri', 'Anda tidak bisa menghapus data Anda sendiri.', 409);
        }
        $u = $this->users->userById($uid);
        if ($u !== null && (int) ($u['active'] ?? 0) === 1) {
            throw new HrisError('masih_aktif',
                'Karyawan ini masih aktif. Catat keluar (resign) dulu; yang bisa dihapus hanya karyawan nonaktif.', 409);
        }
        $bawahan = HrisKaryawan::query()->where('atasan_user_id', $uid)->whereNull('tanggal_keluar')->pluck('user_id')->all();
        if ($bawahan !== []) {
            throw new HrisError('masih_punya_bawahan', 'Pindahkan dulu bawahannya ke atasan lain.', 409,
                ['bawahan' => array_map(fn ($b) => ['user_id' => $b, 'nama' => $this->nama($b)], $bawahan)]);
        }
        if ($this->isKepala($uid)) {
            throw new HrisError('masih_kepala_divisi', 'Ganti dulu Kepala Divisi yang dipegang orang ini.', 409);
        }
        // The draft of an open month lists people from their salary structure, which goes with this delete.
        if ($k->tanggal_keluar === null) {
            throw new HrisError('belum_catat_keluar',
                'Tanggal keluar belum dicatat. Catat lewat Proses keluar dulu supaya gaji terakhirnya bisa dipastikan.', 409);
        }
        $belum = app(HrisPayrollRunService::class)->bulanGajiBelumTerkunci($uid, $k->tanggal_keluar->format('Y-m-d'));
        if ($belum !== null) {
            throw new HrisError('gaji_belum_terkunci',
                'Gaji '.CarbonImmutable::parse($belum.'-01')->locale('id')->translatedFormat('F Y')
                .' orang ini belum dikunci. Kunci dulu di Gaji Bulanan, baru hapus.', 409, ['bulan' => $belum]);
        }
        $nama = mb_substr((string) ($u['name'] ?? $this->users->archivedName($uid) ?? $uid), 0, 120);

        [$foto, $dokumen] = HrisKaryawan::query()->getConnection()->transaction(function () use ($k, $uid, $u, $nama, $callerId, $by): array {
            HrisKaryawanArsip::query()->updateOrCreate(['user_id' => $uid], [
                'nama' => $nama,
                'divisi' => $k->divisi?->nama,
                'jabatan' => $k->jabatan?->nama,
                'tanggal_keluar' => $k->tanggal_keluar?->format('Y-m-d'),
                'alasan_keluar' => $k->alasan_keluar,
                'dihapus_oleh' => mb_substr($by, 0, 120),
            ]);
            // Former colleagues who still name this person as their manager fall back to their Kepala Divisi.
            HrisKaryawan::query()->where('atasan_user_id', $uid)->update(['atasan_user_id' => null]);
            HrisGajiStruktur::query()->where('user_id', $uid)->delete();
            $foto = HrisWajah::query()->where('user_id', $uid)->pluck('foto_path')->all();
            HrisWajah::query()->where('user_id', $uid)->delete();
            // Removed ones included: their files are still on the disk.
            $dokumen = HrisDokumen::query()->where('user_id', $uid)->pluck('berkas_path')->all();
            HrisDokumen::query()->where('user_id', $uid)->delete();

            $kosong = [];
            foreach (self::PRIBADI as $kolom) {
                if (array_key_exists($kolom, $k->getAttributes())) {
                    $kosong[$kolom] = null;
                }
            }
            // user_id holds 64 characters: 31 of the old id + 7 + a 26-character ULID.
            $k->fill($kosong + ['user_id' => mb_substr($uid, 0, 31).'~hapus-'.strtolower((string) Str::ulid())])->save();
            $k->delete();

            if ($u !== null) {
                $r = $this->account->deleteUserCore($uid, self::s($callerId), true);
                if (! ($r['ok'] ?? false)) {
                    $kode = (string) ($r['error'] ?? 'gagal');
                    throw new HrisError('akun_gagal_dihapus',
                        self::GAGAL_HAPUS_AKUN[$kode] ?? "Akun login tidak bisa dihapus ({$kode}). Tidak ada yang dihapus.", 409);
                }
            }

            return [$foto, $dokumen];
        });
        // Only now: files cannot be rolled back. A leftover file is logged, not a failed delete.
        foreach ($foto as $path) {
            try {
                HrisAttendanceService::deletePhoto($path);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        foreach ($dokumen as $path) {
            try {
                HrisBerkas::hapus(HrisDokumenService::FOLDER, $path);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $this->audit->record($by, 'karyawan_dihapus', 'hris_karyawan', $k->id,
            ['user_id' => $uid, 'nama' => $nama, 'akun_dihapus' => $u !== null]);
        $this->userMap = null;

        return ['dihapus' => true, 'nama' => $nama, 'akun_dihapus' => $u !== null];
    }

    /** hris:harian — exits whose date has come: deactivate and clear the roster. */
    public function prosesKeluar(string $hariIni, string $by): int
    {
        $n = 0;
        foreach (HrisKaryawan::query()->whereNotNull('tanggal_keluar')->where('tanggal_keluar', '<=', $hariIni)->get() as $k) {
            $u = $this->users->userById($k->user_id);
            if ($u && (int) ($u['active'] ?? 0) === 1) {
                $this->tutupAkun($k, $by);
                $n++;
            }
        }

        return $n;
    }

    /** E4 "move every member to…": one Divisi change (with history) per member. */
    public function pindahkanDivisi(string $dariId, string $keId, string $berlaku, string $by): int
    {
        if ($dariId === $keId) {
            throw new HrisError('validation_failed', 'Divisi tujuan sama dengan asal.', 422);
        }
        $n = 0;
        foreach (HrisKaryawan::query()->where('divisi_id', $dariId)->whereNull('tanggal_keluar')->pluck('user_id') as $uid) {
            $this->update((string) $uid, ['divisi_id' => $keId, 'berlaku_dari' => $berlaku,
                'catatan' => 'Dipindah bersama seluruh Divisi'], $by);
            $n++;
        }

        return $n;
    }

    // ---------------------------------------------------------------- kontrak (F13)

    /**
     * Once a Karyawan has contract rows, status kerja and the two end dates
     * belong to the Kontrak tab. A value that is not changing still passes:
     * the web form resends the whole record.
     *
     * @param  array<string,mixed>  $isi
     */
    private function tolakKolomKontrak(HrisKaryawan $k, array $isi): void
    {
        if (! HrisKontrak::adaUntuk($k->user_id)) {
            return;
        }
        $tgl = fn ($d) => $d?->format('Y-m-d');
        $lama = ['status_kerja' => $k->status_kerja, 'akhir_kontrak' => $tgl($k->akhir_kontrak),
            'akhir_percobaan' => $tgl($k->akhir_percobaan)];
        foreach ($lama as $kolom => $nilai) {
            if (array_key_exists($kolom, $isi) && $isi[$kolom] !== $nilai) {
                throw new HrisError('kontrak_dikelola', 'Status kerja dan tanggal kontrak diubah lewat tab Kontrak.', 422);
            }
        }
    }

    /** `keluar` with KONTRAK_HABIS: the current contract is ended (only when still undecided). */
    private function akhiriKontrak(HrisKaryawan $k, string $by): void
    {
        $c = HrisKontrak::aktifUntuk($k->user_id, self::hariIni());
        if (! $c || $c->keputusan !== null) {
            return;
        }
        $c->fill(['keputusan' => 'DIAKHIRI', 'diputus_at' => now(), 'diputus_oleh' => mb_substr($by, 0, 120)])->save();
        $this->audit->record($by, 'kontrak_diakhiri', 'hris_kontrak', $c->id, ['user_id' => $k->user_id]);
    }

    /** `batalKeluar`: DIAKHIRI is only ever set by `keluar`, so it is cleared here. */
    private function bukaKontrak(HrisKaryawan $k, string $by): void
    {
        foreach (HrisKontrak::berlaku($k->user_id)->where('keputusan', 'DIAKHIRI')->get() as $c) {
            $c->fill(['keputusan' => null, 'diputus_at' => null, 'diputus_oleh' => null])->save();
            $this->audit->record($by, 'kontrak_diakhiri_batal', 'hris_kontrak', $c->id, ['user_id' => $k->user_id]);
        }
    }

    /**
     * Write the current contract into the HR columns (status_kerja and the
     * end dates), with a riwayat row when the status changes and the Office
     * mirror. akhir_percobaan is left alone unless the contract is PROBATION.
     *
     * @return array<int,string> warnings
     */
    public function terapkanKontrak(HrisKaryawan $k, HrisKontrak $c, string $by): array
    {
        $akhir = $c->akhir?->format('Y-m-d');
        $isi = match ($c->jenis) {
            'PROBATION' => ['status_kerja' => 'PROBATION', 'akhir_percobaan' => $akhir],
            'PKWT' => ['status_kerja' => 'KONTRAK', 'akhir_kontrak' => $akhir],
            'PKWTT' => ['status_kerja' => 'TETAP', 'akhir_kontrak' => null],
            'MAGANG' => ['status_kerja' => 'MAGANG', 'akhir_kontrak' => $akhir],
            default => [],
        };
        $tgl = fn ($d) => $d?->format('Y-m-d');
        $beda = false;
        foreach ($isi as $kolom => $nilai) {
            $lama = in_array($kolom, ['akhir_kontrak', 'akhir_percobaan'], true) ? $tgl($k->{$kolom}) : $k->{$kolom};
            if ($lama !== $nilai) {
                $beda = true;
            }
        }
        if (! $beda) {
            return [];
        }
        DB::connection('core')->transaction(function () use ($k, $isi, $c, $by) {
            if ($isi['status_kerja'] !== $k->status_kerja) {
                HrisKaryawanRiwayat::query()->create(['karyawan_id' => $k->id, 'kolom' => 'status_kerja',
                    'nilai_lama' => $k->status_kerja, 'nilai_baru' => $isi['status_kerja'],
                    'label_lama' => $k->status_kerja, 'label_baru' => $isi['status_kerja'],
                    'berlaku_dari' => $c->mulai->format('Y-m-d'), 'catatan' => 'Dari kontrak '.$c->jenis,
                    'dibuat_oleh' => mb_substr($by, 0, 120)]);
            }
            $k->fill($isi)->save();
        });
        $this->audit->record($by, 'karyawan_sinkron_kontrak', 'hris_karyawan', $k->id,
            ['kontrak' => $c->id, 'kolom' => array_keys($isi)]);
        $peringatan = [];
        try {
            $this->cerminkanKeUser($k->fresh(['divisi', 'jabatan.level']));
        } catch (\Throwable $e) {
            report($e);
            $peringatan[] = 'Data HR di akun Office belum diperbarui.';
            $this->audit->record($by, 'sinkron_gagal', 'hris_karyawan', $k->id, ['peringatan' => $peringatan]);
        }
        $this->userMap = null;

        return $peringatan;
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<int,string> warnings */
    private function tutupAkun(HrisKaryawan $k, string $by): array
    {
        $out = [];
        $r = $this->account->setActiveCore('', $k->user_id, false);
        if (! ($r['ok'] ?? false)) {
            $out[] = 'User tidak bisa dinonaktifkan: '.($r['error'] ?? '?');
        }
        try {
            $this->jadwal->hapusSelSesudah($k->user_id, $k->tanggal_keluar->format('Y-m-d'), $by);
        } catch (\Throwable $e) {
            report($e);
            $out[] = 'Sel jadwal sesudah tanggal keluar belum terhapus.';
        }
        if ($out !== []) {
            $this->audit->record($by, 'karyawan_keluar_sebagian', 'hris_karyawan', $k->id, ['peringatan' => $out]);
        }

        return $out;
    }

    /** Legacy views after a write (E3, E5); failures become warnings. */
    private function setelahTulis(HrisKaryawan $k, string $by, bool $tempatkan, ?string $timBaru = null): array
    {
        $k->loadMissing(['divisi', 'jabatan.level']);
        $peringatan = [];
        if ($tempatkan) {
            try {
                $this->jadwal->tempatkan($k->user_id,
                    $k->divisi && $k->divisi->jenis === 'shift' ? $k->divisi->kode : null, $by);
            } catch (\Throwable $e) {
                report($e);
                $peringatan[] = 'Penempatan Divisi di Jadwal belum diperbarui.';
            }
        }
        $timLama = null;
        try {
            $timLama = $this->cerminkanKeUser($k, $timBaru);
        } catch (\Throwable $e) {
            report($e);
            $peringatan[] = 'Data HR di akun Office belum diperbarui.';
        }
        if ($timBaru !== null && $timLama !== null) {
            $this->audit->record($by, 'tim_diterapkan', 'hris_karyawan', $k->id, ['dari' => $timLama, 'ke' => $timBaru, 'ikut' => true]);
        }
        if ($peringatan !== []) {
            $this->audit->record($by, 'sinkron_gagal', 'hris_karyawan', $k->id, ['peringatan' => $peringatan]);
        }
        $this->userMap = null;

        return $this->detail($k->user_id, true) + ['peringatan' => $peringatan]
            + ($timBaru !== null && $timLama !== null ? ['tim_berubah' => ['dari' => $timLama, 'ke' => $timBaru]] : []);
    }

    /**
     * E3: Jabatan, status kerja, join date and Divisi name on the Office User,
     * plus the Tim when it follows Divisi/Jabatan ($timBaru). Returns the old
     * Tim when $timBaru was written, else null.
     */
    private function cerminkanKeUser(HrisKaryawan $k, ?string $timBaru = null): ?string
    {
        $u = $this->users->userById($k->user_id);
        if (! $u) {
            return null;
        }
        $timLama = (string) ($u['keterangan'] ?? '');
        $tulisTim = $timBaru !== null && $timBaru !== $timLama;
        $hr = $this->kolomHr(['jabatan_id' => $k->jabatan_id, 'status_kerja' => $k->status_kerja,
            'tanggal_gabung' => $k->tanggal_gabung?->format('Y-m-d'), 'divisi_id' => $k->divisi_id]);
        $sama = true;
        foreach (['jobPosition' => 'job_position', 'employmentStatus' => 'employment_status',
            'joinDate' => 'join_date', 'organization' => 'organization'] as $key => $col) {
            if (array_key_exists($key, $hr) && (string) ($u[$col] ?? '') !== $hr[$key]) {
                $sama = false;
            }
        }
        if ($sama && ! $tulisTim) {
            return null;
        }
        $r = $this->account->rosterSaveUserCore(['id' => $k->user_id, 'name' => (string) $u['name'],
            'keterangan' => $tulisTim ? $timBaru : $timLama, 'noHp' => (string) ($u['no_hp'] ?? ''),
            'talentaId' => (string) ($u['talenta_id'] ?? '')] + $hr);
        if (! ($r['ok'] ?? false)) {
            throw new \RuntimeException('rosterSaveUserCore: '.($r['error'] ?? '?'));
        }

        return $tulisTim ? $timLama : null;
    }

    /** @return array<string,string> AccountService HR keys from Karyawan attributes */
    private function kolomHr(array $isi): array
    {
        $out = [];
        if (array_key_exists('jabatan_id', $isi)) {
            $out['jobPosition'] = $isi['jabatan_id'] ? (string) HrisJabatan::query()->whereKey($isi['jabatan_id'])->value('nama') : '';
        }
        if (array_key_exists('status_kerja', $isi)) {
            $out['employmentStatus'] = self::STATUS_TALENTA[$isi['status_kerja'] ?? ''] ?? '';
        }
        if (array_key_exists('tanggal_gabung', $isi)) {
            $out['joinDate'] = (string) ($isi['tanggal_gabung'] ?? '');
        }
        if (array_key_exists('divisi_id', $isi)) {
            $out['organization'] = $isi['divisi_id'] ? (string) HrisDivisi::query()->whereKey($isi['divisi_id'])->value('nama') : '';
        }

        return $out;
    }

    /**
     * Validated Karyawan attributes from input; only keys present are
     * returned (a PATCH changes what it sends).
     *
     * @return array<string,mixed>
     */
    private function isi(array $in, ?HrisKaryawan $k, ?string $userId = null): array
    {
        $uid = $k?->user_id ?? $userId;
        $out = [];
        $teks = ['alamat' => 500, 'kontak_darurat_nama' => 120, 'kontak_darurat_hp' => 32];
        foreach ($teks as $col => $max) {
            if (array_key_exists($col, $in)) {
                $out[$col] = mb_substr(self::s($in[$col]), 0, $max) ?: null;
            }
        }
        foreach (['tanggal_lahir', 'tanggal_gabung', 'akhir_percobaan', 'akhir_kontrak'] as $col) {
            if (array_key_exists($col, $in)) {
                $v = self::s($in[$col]);
                $t = PunchRules::tglValid($v);
                if ($v !== '' && $t === '') {
                    throw new HrisError('validation_failed', "Tanggal {$col} harus YYYY-MM-DD.", 422);
                }
                $out[$col] = $t ?: null;
            }
        }
        if (array_key_exists('nik', $in)) {
            $nik = preg_replace('/\D+/', '', self::s($in['nik'])) ?? '';
            if ($nik !== '' && strlen($nik) !== 16) {
                throw new HrisError('validation_failed', 'NIK harus 16 angka.', 422);
            }
            if ($nik !== '' && HrisKaryawan::withTrashed()->where(fn ($q) => DataRahasia::adaKolom(new HrisKaryawan, 'nik_hash')
                ? $q->where('nik_hash', DataRahasia::sidikNik($nik))->orWhere('nik', $nik)
                : $q->where('nik', $nik))->when($uid, fn ($q) => $q->where('user_id', '<>', $uid))->exists()) {
                throw new HrisError('validation_failed', 'NIK sudah dipakai karyawan lain.', 422);
            }
            $out['nik'] = $nik ?: null;
        }
        if (array_key_exists('jenis_kelamin', $in)) {
            $jk = strtoupper(self::s($in['jenis_kelamin']));
            if ($jk !== '' && ! in_array($jk, ['L', 'P'], true)) {
                throw new HrisError('validation_failed', 'Jenis kelamin harus L atau P.', 422);
            }
            $out['jenis_kelamin'] = $jk ?: null;
        }
        if (array_key_exists('status_kerja', $in)) {
            $st = strtoupper(self::s($in['status_kerja']));
            if ($st !== '' && ! in_array($st, HrisKaryawan::STATUS_KERJA, true)) {
                throw new HrisError('validation_failed', 'Status kerja harus PROBATION, KONTRAK, TETAP atau MAGANG.', 422);
            }
            $out['status_kerja'] = $st ?: null;
        }
        if (array_key_exists('divisi_id', $in)) {
            $id = self::s($in['divisi_id']);
            if ($id !== '' && ! HrisDivisi::query()->whereKey($id)->where('aktif', true)->exists()) {
                throw new HrisError('validation_failed', 'Divisi tidak dikenal atau nonaktif.', 422);
            }
            $out['divisi_id'] = $id ?: null;
            if ($id !== '') {
                $out['divisi_impor'] = null;
            }
        }
        if (array_key_exists('jabatan_id', $in)) {
            $id = self::s($in['jabatan_id']);
            if ($id !== '' && ! HrisJabatan::query()->whereKey($id)->where('aktif', true)->exists()) {
                throw new HrisError('validation_failed', 'Jabatan tidak dikenal atau nonaktif.', 422);
            }
            $out['jabatan_id'] = $id ?: null;
            if ($id !== '') {
                $out['jabatan_impor'] = null;
            }
        }
        if (array_key_exists('shift_bawaan', $in)) {
            $kode = self::s($in['shift_bawaan']);
            if ($kode !== '') {
                $def = JsonDoc::toArray($this->jadwal->setting())['shifts'][$kode] ?? null;
                if (! is_array($def) || ! empty($def['libur']) || (array_key_exists('aktif', $def) && empty($def['aktif']))) {
                    throw new HrisError('validation_failed', 'Shift bawaan harus shift kerja yang aktif.', 422);
                }
            }
            $out['shift_bawaan'] = $kode ?: null;
        }
        if (array_key_exists('atasan_user_id', $in)) {
            $a = self::s($in['atasan_user_id']);
            if ($a !== '') {
                $this->assertAtasan($uid, $a);
            }
            $out['atasan_user_id'] = $a ?: null;
        }

        return $out + HrisProfilTambahan::untukTulis($in);
    }

    /** Superior must be an employed Karyawan, not the person, and not below them. */
    private function assertAtasan(?string $uid, string $atasan): void
    {
        if ($uid !== null && $atasan === $uid) {
            throw new HrisError('validation_failed', 'Atasan tidak boleh diri sendiri.', 422);
        }
        $peta = HrisKaryawan::query()->whereNull('tanggal_keluar')->pluck('atasan_user_id', 'user_id')->all();
        if (! array_key_exists($atasan, $peta)) {
            throw new HrisError('validation_failed', 'Atasan harus karyawan aktif.', 422);
        }
        $lihat = [];
        for ($x = $atasan; $x !== null && ! isset($lihat[$x]); $x = $peta[$x] ?? null) {
            if ($x === $uid) {
                throw new HrisError('validation_failed', 'Atasan ini justru berada di bawah orang tersebut (siklus).', 422);
            }
            $lihat[$x] = true;
        }
    }

    /**
     * @param  array<string,array<int,string>>  $kepala  divisi id => head user ids
     * @return array{0:?string,1:bool} [superior, derived from the Divisi head]
     */
    private function atasanEfektif(HrisKaryawan $k, array $kepala): array
    {
        if ($k->atasan_user_id !== null) {
            return [$k->atasan_user_id, false];
        }
        $heads = $k->divisi_id !== null ? ($kepala[$k->divisi_id] ?? []) : [];
        if (in_array($k->user_id, $heads, true)) {
            return [null, false];
        }

        return [$heads[0] ?? null, ($heads[0] ?? null) !== null];
    }

    /** @return array<string,array<int,string>> divisi id => head user ids */
    private function kepalaPerDivisi(): array
    {
        $out = [];
        foreach ($this->divisi->petaKepala() as $uid => $divs) {
            foreach ($divs as $d) {
                $out[$d][] = (string) $uid;
            }
        }

        return $out;
    }

    private function shape(HrisKaryawan $k, bool $pii, array $kepala): array
    {
        $u = $this->userMap()[$k->user_id] ?? null;
        [$atasan, $otomatis] = $this->atasanEfektif($k, $kepala);
        $tgl = fn ($d) => $d?->format('Y-m-d');
        $out = [
            'user_id' => $k->user_id, 'nama' => (string) ($u['name'] ?? $k->user_id),
            'aktif' => $u !== null && (int) ($u['active'] ?? 0) === 1, 'tim' => (string) ($u['keterangan'] ?? ''),
            'divisi' => $k->divisi ? ['id' => $k->divisi->id, 'kode' => $k->divisi->kode,
                'nama' => $k->divisi->nama, 'jenis' => $k->divisi->jenis] : null,
            'divisi_impor' => $k->divisi_impor,
            'jabatan' => $k->jabatan ? ['id' => $k->jabatan->id, 'nama' => $k->jabatan->nama,
                'level' => $k->jabatan->level?->nama, 'level_urutan' => (int) ($k->jabatan->level?->urutan ?? 0)] : null,
            'jabatan_impor' => $k->jabatan_impor,
            'atasan_user_id' => $k->atasan_user_id, 'shift_bawaan' => $k->shift_bawaan,
            'atasan' => $atasan !== null ? ['user_id' => $atasan, 'nama' => $this->nama($atasan), 'otomatis' => $otomatis] : null,
            'status_kerja' => $k->status_kerja,
            'tanggal_gabung' => $tgl($k->tanggal_gabung), 'akhir_percobaan' => $tgl($k->akhir_percobaan),
            'akhir_kontrak' => $tgl($k->akhir_kontrak), 'tanggal_keluar' => $tgl($k->tanggal_keluar),
            'alasan_keluar' => $k->alasan_keluar, 'catatan_keluar' => $k->catatan_keluar,
            'berubah' => (int) $k->version,
        ];
        if ($pii) {
            $out += ['nik' => $k->nik, 'jenis_kelamin' => $k->jenis_kelamin, 'tanggal_lahir' => $tgl($k->tanggal_lahir),
                'alamat' => $k->alamat, 'kontak_darurat_nama' => $k->kontak_darurat_nama,
                'kontak_darurat_hp' => $k->kontak_darurat_hp,
                'no_hp' => (string) ($u['no_hp'] ?? ''), 'email' => (string) ($u['email'] ?? '')]
                + HrisProfilTambahan::tampil($k);
        }

        return $out;
    }

    private function label(string $kolom, ?string $v): ?string
    {
        if ($v === null) {
            return null;
        }

        return match ($kolom) {
            'divisi' => HrisDivisi::withTrashed()->whereKey($v)->value('nama') ?? $v,
            'jabatan' => HrisJabatan::withTrashed()->whereKey($v)->value('nama') ?? $v,
            'atasan' => $this->nama($v),
            default => $v,
        };
    }

    public function nama(string $uid): string
    {
        return (string) ($this->userMap()[$uid]['name'] ?? $this->users->archivedName($uid) ?? $uid);
    }

    /** @return array<string,array<string,mixed>> */
    private function userMap(): array
    {
        if ($this->userMap === null) {
            $this->userMap = [];
            foreach ($this->users->allUsers() as $u) {
                $this->userMap[(string) $u['id']] = $u;
            }
        }

        return $this->userMap;
    }

    private static function pesanAkun(array $res): string
    {
        return match ($res['error'] ?? '') {
            'name_taken' => 'Nama sudah dipakai '.($res['takenBy'] ?? 'user lain').'.',
            'email_taken' => 'Email sudah dipakai '.($res['takenBy'] ?? 'user lain').'.',
            'bad_email' => 'Format email tidak valid.',
            'talenta_taken' => 'ID Talenta sudah dipakai.',
            'missing_fields' => 'Nama wajib diisi.',
            default => 'Akun Office tidak bisa dibuat ('.($res['error'] ?? '?').').',
        };
    }
}
