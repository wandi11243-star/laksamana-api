<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKontrak;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Employee contracts (F13). hris_kontrak holds one row per contract period;
 * the current row (latest non-cancelled with mulai <= today, WIB) is written
 * back to status_kerja / akhir_kontrak / akhir_percobaan on hris_karyawan so
 * payroll and leave keep reading the same columns.
 *
 * A Karyawan with no stored rows still shows one read-only entry built from
 * those columns (`sumber: profil`), so existing data is visible without a
 * backfill. Rows are never deleted, only cancelled.
 */
final class HrisKontrakService
{
    private const FOLDER = 'hris-kontrak';

    /** UU Cipta Kerja: PKWT including extensions lasts at most 5 years. */
    public const PKWT_BATAS_HARI = 5 * 365;

    /** The "near the limit" flag starts this many days before it. */
    public const PKWT_PERINGATAN_HARI = 90;

    private const JENIS_PROFIL = ['PROBATION' => 'PROBATION', 'KONTRAK' => 'PKWT', 'TETAP' => 'PKWTT', 'MAGANG' => 'MAGANG'];

    public function __construct(
        private readonly HrisKaryawanService $karyawan,
        private readonly HrisAuditService $audit,
        private readonly HrisPayrollStrukturService $struktur,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    public static function hariIni(): string
    {
        return PunchRules::tglWib(PunchRules::ms());
    }

    private static function hariSebelum(string $tanggal): string
    {
        return date('Y-m-d', strtotime($tanggal.' 12:00:00 UTC -1 day'));
    }

    /** Whole days from $dari to $ke (negative when $ke is earlier). */
    private static function selisihHari(string $dari, string $ke): int
    {
        return (int) round((strtotime($ke.' 12:00:00 UTC') - strtotime($dari.' 12:00:00 UTC')) / 86400);
    }

    // ------------------------------------------------------------------ reads

    /**
     * Full history of one Karyawan, newest first.
     *
     * @param  bool  $penuh  HR/Pengelola view (catatan, who, cancelled rows); false = limited view
     * @return array{data:array<int,array<string,mixed>>,meta:array<string,mixed>}
     */
    public function riwayat(string $userId, bool $penuh, bool $kelola = true): array
    {
        $k = $this->karyawan->find($userId);
        $today = self::hariIni();
        $rows = HrisKontrak::query()->where('user_id', $k->user_id)
            ->orderByDesc('mulai')->orderByDesc('created_at')->orderByDesc('id')->get();
        if (! $penuh) {
            $rows = $rows->whereNull('dibatalkan_at')->values();
        }
        $aktif = HrisKontrak::aktifUntuk($k->user_id, $today);
        $data = $rows->map(fn (HrisKontrak $r) => $this->bentuk($r, $today, $aktif?->id, $penuh, $kelola))->all();
        if ($rows->whereNull('dibatalkan_at')->isEmpty() && ($profil = $this->bentukProfil($k, $today)) !== null) {
            array_unshift($data, $profil);
        }

        return ['data' => $data, 'meta' => ['aktif_id' => $aktif?->id] + $this->totalPkwt($k->user_id)];
    }

    /**
     * The caller's own contracts (never cancelled rows, never HR notes).
     *
     * @return array{data:array<int,array<string,mixed>>,meta:array<string,mixed>}
     */
    public function riwayatSaya(array $me): array
    {
        return $this->riwayat(self::s($me['id'] ?? ''), false, false);
    }

    /** @return array<string,mixed> */
    public function bentuk(HrisKontrak $r, string $today, ?string $aktifId, bool $penuh, bool $kelola = true): array
    {
        $akhir = $r->akhir?->format('Y-m-d');
        $mulai = $r->mulai->format('Y-m-d');
        $status = match (true) {
            $r->dibatalkan_at !== null => 'DIBATALKAN',
            $r->id === $aktifId => 'AKTIF',
            $mulai > $today => 'AKAN_DATANG',
            default => 'SELESAI',
        };
        $url = $kelola ? "/api/v1/hris/kelola/kontrak/{$r->id}/berkas" : "/api/v1/hris/me/kontrak/{$r->id}/berkas";
        $out = [
            'id' => $r->id, 'sumber' => 'kontrak', 'jenis' => $r->jenis,
            'mulai' => $mulai, 'akhir' => $akhir,
            'sisa_hari' => $akhir !== null ? self::selisihHari($today, $akhir) : null,
            'status' => $status, 'keputusan' => $r->keputusan,
            'diputus_at' => $r->diputus_at?->toIso8601String(),
            'berkas' => HrisBerkas::meta($r, $url),
            'dibatalkan_at' => $r->dibatalkan_at?->toIso8601String(),
        ];
        if ($penuh) {
            $out += ['catatan' => $r->catatan, 'diputus_oleh' => $r->diputus_oleh, 'dibuat_oleh' => $r->dibuat_oleh,
                'dibatalkan_oleh' => $r->dibatalkan_oleh, 'alasan_batal' => $r->alasan_batal,
                'berubah' => (int) $r->version];
        }

        return $out;
    }

    /** The synthesized read-only entry from the profile columns, or null when status_kerja is empty. */
    private function bentukProfil(HrisKaryawan $k, string $today): ?array
    {
        $jenis = self::JENIS_PROFIL[(string) $k->status_kerja] ?? null;
        if ($jenis === null) {
            return null;
        }

        return $this->bentukProfilDari($k, $jenis, $today);
    }

    /** @return array<string,mixed> */
    private function bentukProfilDari(HrisKaryawan $k, string $jenis, string $today): array
    {
        $akhir = match ($jenis) {
            'PROBATION' => $k->akhir_percobaan?->format('Y-m-d'),
            'PKWT', 'MAGANG' => $k->akhir_kontrak?->format('Y-m-d'),
            default => null,
        };

        return ['id' => null, 'sumber' => 'profil', 'jenis' => $jenis,
            'mulai' => $k->tanggal_gabung?->format('Y-m-d'), 'akhir' => $akhir,
            'sisa_hari' => $akhir !== null ? self::selisihHari($today, $akhir) : null,
            'status' => 'AKTIF', 'keputusan' => null, 'diputus_at' => null, 'berkas' => null,
            'dibatalkan_at' => null];
    }

    /** @return array{pkwt_total_hari:int,pkwt_mendekati_batas:bool,pkwt_lewat_batas:bool} */
    public function totalPkwt(string $userId): array
    {
        $total = 0;
        foreach (HrisKontrak::berlaku($userId)->where('jenis', 'PKWT')->whereNotNull('akhir')->get(['mulai', 'akhir']) as $r) {
            $total += self::selisihHari($r->mulai->format('Y-m-d'), $r->akhir->format('Y-m-d')) + 1;
        }

        return self::tandaPkwt($total);
    }

    /** @return array{pkwt_total_hari:int,pkwt_mendekati_batas:bool,pkwt_lewat_batas:bool} */
    private static function tandaPkwt(int $total): array
    {
        return ['pkwt_total_hari' => $total,
            'pkwt_mendekati_batas' => $total >= self::PKWT_BATAS_HARI - self::PKWT_PERINGATAN_HARI,
            'pkwt_lewat_batas' => $total > self::PKWT_BATAS_HARI];
    }

    /** One row for download: ownership/scope is checked by the caller. */
    public function cari(string $id): HrisKontrak
    {
        return HrisKontrak::query()->find($id) ?? throw new HrisError('not_found', 'Kontrak tidak ada.', 404);
    }

    /** @return array{file:string,nama:string,mime:string} */
    public function berkas(HrisKontrak $r): array
    {
        return HrisBerkas::untukUnduh(self::FOLDER, $r->berkas_path, (string) $r->berkas_nama, (string) $r->berkas_mime);
    }

    /** Download for the owner: only own, non-cancelled rows; anything else is a plain 404. */
    public function berkasSaya(array $me, string $id): array
    {
        $r = HrisKontrak::query()->find($id);
        if (! $r || $r->dibatalkan_at !== null || self::s($me['id'] ?? '') === '' || $r->user_id !== self::s($me['id'])) {
            throw new HrisError('not_found', 'Kontrak tidak ada.', 404);
        }

        return $this->berkas($r);
    }

    public function auditBuka(string $by, HrisKontrak $r): void
    {
        $this->audit->record($by, 'kontrak_berkas_dibuka', 'hris_kontrak', $r->id, ['user_id' => $r->user_id]);
    }

    // ----------------------------------------------------------------- writes

    /** @param array<string,mixed> $in  @return array<string,mixed> */
    public function buat(string $userId, array $in, mixed $file, string $by): array
    {
        $k = $this->karyawan->find($userId);
        $jenis = strtoupper(self::s($in['jenis'] ?? ''));
        if (! in_array($jenis, HrisKontrak::JENIS, true)) {
            throw new HrisError('validation_failed', 'Jenis harus PROBATION, PKWT, PKWTT atau MAGANG.', 422);
        }
        [$mulai, $akhir] = $this->tanggal($jenis, $in['mulai'] ?? '', $in['akhir'] ?? null);
        $this->tolakTumpangTindih($k->user_id, $mulai, $akhir, null);
        $gajiBaru = $this->bersihGajiBaru($k, $jenis, $mulai, $in['gaji_baru'] ?? null);
        // Probation recorded only on the profile: the day before this contract is its last day,
        // which is what payroll reads to find the graduation date once status_kerja changes.
        $akhirPercobaan = in_array($jenis, ['PKWT', 'PKWTT'], true) && ! HrisKontrak::adaUntuk($k->user_id)
            && strtoupper((string) $k->status_kerja) === 'PROBATION' ? self::hariSebelum($mulai) : null;
        $berkas = $file !== null ? HrisBerkas::baca($file) : null;
        $path = $berkas ? HrisBerkas::simpan(self::FOLDER, $berkas) : null;

        try {
            $row = DB::connection('core')->transaction(function () use ($k, $jenis, $mulai, $akhir, $in, $berkas, $path, $by, $gajiBaru, $akhirPercobaan) {
                if ($akhirPercobaan !== null) {
                    $k->forceFill(['akhir_percobaan' => $akhirPercobaan])->save();
                }
                $this->putuskanPendahulu($k->user_id, $mulai, $jenis, $by);
                $baru = HrisKontrak::query()->create([
                    'user_id' => $k->user_id, 'jenis' => $jenis, 'mulai' => $mulai, 'akhir' => $akhir,
                    'catatan' => self::catatan($in['catatan'] ?? null),
                    'dibuat_oleh' => mb_substr($by, 0, 120),
                ] + $this->kolomBerkas($berkas, $path));
                if ($gajiBaru !== null) {
                    // Same path (locked-run check, audit) as a manual change; a refusal rolls the contract back too.
                    $this->struktur->jadwalkanPerubahan($k->user_id, [
                        'berlaku_bulan' => substr($mulai, 0, 7),
                        'berlaku_tanggal' => substr($mulai, 8, 2) === '01' ? null : $mulai,
                        'pokok' => $gajiBaru,
                        'alasan' => 'Lulus probation',
                    ], $by);
                }

                return $baru;
            });
        } catch (\Throwable $e) {
            HrisBerkas::hapus(self::FOLDER, $path);
            throw $e;
        }
        $this->audit->record($by, 'kontrak_dibuat', 'hris_kontrak', $row->id,
            ['user_id' => $k->user_id, 'jenis' => $jenis, 'mulai' => $mulai, 'akhir' => $akhir]);

        return $this->hasilTulis($row, $by)
            + ($gajiBaru === null ? [] : ['gaji_baru' => ['pokok' => $gajiBaru, 'berlaku_tanggal' => $mulai]]);
    }

    /**
     * The salary a PKWT/PKWTT contract starts paying, only for someone who is
     * on probation just before it. Null when none was sent.
     */
    private function bersihGajiBaru(HrisKaryawan $k, string $jenis, string $mulai, mixed $mentah): ?int
    {
        if ($mentah === null || $mentah === '') {
            return null;
        }
        if (! in_array($jenis, ['PKWT', 'PKWTT'], true) || ! $this->sedangProbation($k, $mulai)) {
            throw new HrisError('validation_failed', 'Gaji baru hanya untuk karyawan yang lulus probation.', 422);
        }
        if (is_bool($mentah) || ! is_numeric($mentah) || (float) $mentah != floor((float) $mentah) || (float) $mentah < 1) {
            throw new HrisError('validation_failed', 'Gaji baru harus rupiah bulat ≥ 1.', 422);
        }

        return (int) $mentah;
    }

    /** On probation just before $mulai: the contract in force then is PROBATION, or no contract and the profile says so. */
    private function sedangProbation(HrisKaryawan $k, string $mulai): bool
    {
        if (! HrisKontrak::adaUntuk($k->user_id)) {
            return strtoupper((string) $k->status_kerja) === 'PROBATION';
        }
        $p = HrisKontrak::berlaku($k->user_id)->where('mulai', '<', $mulai)
            ->orderByDesc('mulai')->orderByDesc('created_at')->orderByDesc('id')->first();

        return $p !== null && $p->jenis === 'PROBATION';
    }

    /** @param array<string,mixed> $in  @return array<string,mixed> */
    public function ubah(string $id, array $in, mixed $file, string $by): array
    {
        $row = $this->cari($id);
        $this->assertBelumBatal($row);
        $mulai = array_key_exists('mulai', $in) ? $in['mulai'] : $row->mulai->format('Y-m-d');
        $akhir = array_key_exists('akhir', $in) ? $in['akhir'] : $row->akhir?->format('Y-m-d');
        [$mulai, $akhir] = $this->tanggal($row->jenis, $mulai, $akhir);
        $this->tolakTumpangTindih($row->user_id, $mulai, $akhir, $row->id);
        $berkas = $file !== null ? HrisBerkas::baca($file) : null;
        $path = $berkas ? HrisBerkas::simpan(self::FOLDER, $berkas) : null;
        $lama = $row->berkas_path;

        $isi = ['mulai' => $mulai, 'akhir' => $akhir];
        if (array_key_exists('catatan', $in)) {
            $isi['catatan'] = self::catatan($in['catatan']);
        }
        try {
            $row->fill($isi + ($berkas ? $this->kolomBerkas($berkas, $path) : []))->save();
        } catch (\Throwable $e) {
            HrisBerkas::hapus(self::FOLDER, $path);
            throw $e;
        }
        if ($berkas) {
            HrisBerkas::hapus(self::FOLDER, $lama);
        }
        $this->audit->record($by, 'kontrak_diubah', 'hris_kontrak', $row->id,
            ['user_id' => $row->user_id, 'kolom' => array_keys($isi), 'berkas_baru' => $berkas !== null]);

        return $this->hasilTulis($row, $by);
    }

    /** @return array<string,mixed> */
    public function batal(string $id, mixed $alasan, string $by): array
    {
        $row = $this->cari($id);
        $this->assertBelumBatal($row);
        $alasan = self::s($alasan);
        if ($alasan === '') {
            throw new HrisError('validation_failed', 'Alasan pembatalan wajib diisi.', 422);
        }
        DB::connection('core')->transaction(function () use ($row, $alasan, $by) {
            $row->fill(['dibatalkan_at' => now(), 'dibatalkan_oleh' => mb_substr($by, 0, 120),
                'alasan_batal' => mb_substr($alasan, 0, 255)])->save();
            // The automatic decision on the predecessor only stood because of this row.
            $pendahulu = HrisKontrak::berlaku($row->user_id)->where('mulai', '<', $row->mulai->format('Y-m-d'))
                ->orderByDesc('mulai')->orderByDesc('created_at')->first();
            if ($pendahulu && in_array($pendahulu->keputusan, ['DIPERPANJANG', 'DIANGKAT'], true)
                && ! HrisKontrak::berlaku($row->user_id)->where('mulai', '>', $pendahulu->mulai->format('Y-m-d'))->exists()) {
                $pendahulu->fill(['keputusan' => null, 'diputus_at' => null, 'diputus_oleh' => null])->save();
            }
        });
        $this->audit->record($by, 'kontrak_dibatalkan', 'hris_kontrak', $row->id,
            ['user_id' => $row->user_id, 'alasan' => mb_substr($alasan, 0, 255)]);

        return $this->hasilTulis($row, $by);
    }

    /**
     * hris:harian: a contract that has started since the last write becomes
     * current without anyone saving, so the columns are re-synced daily.
     *
     * @return int Karyawan whose columns changed
     */
    public function sinkronHarian(string $today, string $by): int
    {
        $n = 0;
        foreach (HrisKontrak::query()->whereNull('dibatalkan_at')->distinct()->pluck('user_id') as $uid) {
            $c = HrisKontrak::aktifUntuk((string) $uid, $today);
            $k = HrisKaryawan::query()->where('user_id', (string) $uid)->first();
            if (! $c || ! $k) {
                continue;
            }
            $sebelum = $k->version;
            $this->karyawan->terapkanKontrak($k, $c, $by);
            if ($k->version !== $sebelum) {
                $n++;
            }
        }

        return $n;
    }

    // ---------------------------------------------------------------- helpers

    private function assertBelumBatal(HrisKontrak $r): void
    {
        if ($r->dibatalkan_at !== null) {
            throw new HrisError('kontrak_dibatalkan', 'Kontrak yang sudah dibatalkan tidak bisa diubah.', 409);
        }
    }

    /** Sync the Karyawan columns, then answer with the row. @return array<string,mixed> */
    private function hasilTulis(HrisKontrak $row, string $by): array
    {
        $today = self::hariIni();
        $k = $this->karyawan->find($row->user_id);
        $aktif = HrisKontrak::aktifUntuk($row->user_id, $today);
        $peringatan = $aktif ? $this->karyawan->terapkanKontrak($k, $aktif, $by) : [];

        return $this->bentuk($row->fresh(), $today, $aktif?->id, true) + ['peringatan' => $peringatan];
    }

    /**
     * Validated dates of a contract.
     *
     * @return array{0:string,1:?string} [mulai, akhir]
     */
    private function tanggal(string $jenis, mixed $mulai, mixed $akhir): array
    {
        $m = PunchRules::tglValid($mulai);
        if ($m === '') {
            throw new HrisError('validation_failed', 'Tanggal mulai wajib diisi (YYYY-MM-DD).', 422);
        }
        $akhirTeks = self::s($akhir);
        if ($jenis === 'PKWTT') {
            if ($akhirTeks !== '') {
                throw new HrisError('validation_failed', 'Kontrak tetap (PKWTT) tidak punya tanggal akhir.', 422);
            }

            return [$m, null];
        }
        $a = PunchRules::tglValid($akhirTeks);
        if ($a === '') {
            throw new HrisError('validation_failed', 'Tanggal akhir wajib diisi (YYYY-MM-DD) untuk jenis ini.', 422);
        }
        if ($a < $m) {
            throw new HrisError('validation_failed', 'Tanggal akhir tidak boleh sebelum tanggal mulai.', 422);
        }

        return [$m, $a];
    }

    private function tolakTumpangTindih(string $userId, string $mulai, ?string $akhir, ?string $kecuali): void
    {
        $q = HrisKontrak::berlaku($userId)
            ->where(fn ($w) => $w->whereNull('akhir')->orWhere('akhir', '>=', $mulai));
        if ($akhir !== null) {
            $q->where('mulai', '<=', $akhir);
        }
        if ($kecuali !== null) {
            $q->where('id', '<>', $kecuali);
        }
        if ($q->exists()) {
            throw new HrisError('kontrak_tumpang_tindih', 'Tanggal kontrak tumpang tindih dengan kontrak lain karyawan ini.', 422);
        }
    }

    /**
     * A new row starting after the previous one settles it when nobody has:
     * PKWTT means "diangkat", anything else "diperpanjang".
     */
    private function putuskanPendahulu(string $userId, string $mulai, string $jenisBaru, string $by): void
    {
        $p = HrisKontrak::berlaku($userId)->where('mulai', '<', $mulai)
            ->orderByDesc('mulai')->orderByDesc('created_at')->first();
        if ($p && $p->keputusan === null) {
            $p->fill(['keputusan' => $jenisBaru === 'PKWTT' ? 'DIANGKAT' : 'DIPERPANJANG',
                'diputus_at' => now(), 'diputus_oleh' => mb_substr($by, 0, 120)])->save();
        }
    }

    private static function catatan(mixed $v): ?string
    {
        return mb_substr(self::s($v), 0, 1000) ?: null;
    }

    /**
     * @param  array<string,mixed>|null  $berkas
     * @return array<string,mixed>
     */
    private function kolomBerkas(?array $berkas, ?string $path): array
    {
        if ($berkas === null) {
            return [];
        }

        return ['berkas_path' => $path, 'berkas_nama' => $berkas['nama'], 'berkas_mime' => $berkas['mime'],
            'berkas_sha256' => $berkas['sha256'], 'berkas_ukuran' => $berkas['ukuran']];
    }

    // -------------------------------------------------------- perhatian / saring

    /**
     * What needs HR attention about contracts, per item kode, for active
     * employees. One pass: the active Karyawan, their non-cancelled rows
     * and the PKWT totals. Used by the perhatian box and the list filter.
     *
     * @return array{
     *   kontrak_segera_habis:array<int,array{user_id:string,jenis:string,akhir:string}>,
     *   kontrak_lewat:array<int,array{user_id:string,jenis:string,akhir:string}>,
     *   kontrak_data_kurang:array<int,string>,
     *   pkwt_batas:array<int,array{user_id:string,total:int,lewat:bool}>}
     */
    public function temuan(string $today): array
    {
        $batas = date('Y-m-d', strtotime($today.' +'.HrisPerhatianService::PENGINGAT_HARI.' days'));
        $out = ['kontrak_segera_habis' => [], 'kontrak_lewat' => [], 'kontrak_data_kurang' => [], 'pkwt_batas' => []];

        $aktif = HrisKaryawan::query()->whereNull('tanggal_keluar')->get();
        $ids = $aktif->pluck('user_id')->all();
        /** @var Collection<string,Collection<int,HrisKontrak>> $rows */
        $rows = $ids === [] ? collect() : HrisKontrak::query()->whereIn('user_id', $ids)->whereNull('dibatalkan_at')
            ->orderByDesc('mulai')->orderByDesc('created_at')->orderByDesc('id')->get()->groupBy('user_id');

        foreach ($aktif as $k) {
            $uid = (string) $k->user_id;
            $milik = $rows->get($uid, collect());
            $cur = $milik->first(fn (HrisKontrak $r) => $r->mulai->format('Y-m-d') <= $today);
            if ($cur) {
                [$jenis, $akhir, $putus] = [$cur->jenis, $cur->akhir?->format('Y-m-d'), $cur->keputusan !== null];
            } elseif ($milik->isEmpty() && ($jp = self::JENIS_PROFIL[(string) $k->status_kerja] ?? null) !== null) {
                // No stored rows: the profile columns stand in, and nobody can have decided yet.
                $p = $this->bentukProfilDari($k, $jp, $today);
                [$jenis, $akhir, $putus] = [$jp, $p['akhir'], false];
            } else {
                [$jenis, $akhir, $putus] = [null, null, true];
            }
            if ($jenis !== null && $jenis !== 'PKWTT' && $akhir !== null && ! $putus) {
                $item = ['user_id' => $uid, 'jenis' => $jenis, 'akhir' => $akhir];
                if ($akhir < $today) {
                    $out['kontrak_lewat'][] = $item;
                } elseif ($akhir <= $batas) {
                    $out['kontrak_segera_habis'][] = $item;
                }
            }
            if ($this->dataKurang($k)) {
                $out['kontrak_data_kurang'][] = $uid;
            }
            $total = 0;
            foreach ($milik as $r) {
                if ($r->jenis === 'PKWT' && $r->akhir !== null) {
                    $total += self::selisihHari($r->mulai->format('Y-m-d'), $r->akhir->format('Y-m-d')) + 1;
                }
            }
            $tanda = self::tandaPkwt($total);
            if ($tanda['pkwt_mendekati_batas']) {
                $out['pkwt_batas'][] = ['user_id' => $uid, 'total' => $total, 'lewat' => $tanda['pkwt_lewat_batas']];
            }
        }
        usort($out['kontrak_segera_habis'], fn ($a, $b) => strcmp($a['akhir'], $b['akhir']));

        return $out;
    }

    /** Status kerja missing, or its matching end date missing (columns are kept in sync). */
    private function dataKurang(HrisKaryawan $k): bool
    {
        return match ((string) $k->status_kerja) {
            '' => true,
            'PROBATION' => $k->akhir_percobaan === null,
            'KONTRAK', 'MAGANG' => $k->akhir_kontrak === null,
            default => false,
        };
    }

    /**
     * User ids for the list filter saring=kontrak (any contract item).
     *
     * @return array<int,string>
     */
    public function idSaringKontrak(string $today): array
    {
        $t = $this->temuan($today);
        $ids = [];
        foreach (['kontrak_segera_habis', 'kontrak_lewat', 'pkwt_batas'] as $kode) {
            foreach ($t[$kode] as $x) {
                $ids[$x['user_id']] = true;
            }
        }
        foreach ($t['kontrak_data_kurang'] as $uid) {
            $ids[$uid] = true;
        }

        return array_map('strval', array_keys($ids));
    }

    /**
     * Days left on the contract of each listed Karyawan (from the synced
     * columns): PROBATION uses akhir_percobaan, KONTRAK/MAGANG akhir_kontrak.
     *
     * @param  array<int,array<string,mixed>>  $rows  list() rows
     * @return array<string,?int> user_id => days
     */
    public function sisaHariPeta(array $rows, string $today): array
    {
        $out = [];
        foreach ($rows as $r) {
            $akhir = match ((string) ($r['status_kerja'] ?? '')) {
                'PROBATION' => $r['akhir_percobaan'] ?? null,
                'KONTRAK', 'MAGANG' => $r['akhir_kontrak'] ?? null,
                default => null,
            };
            $out[(string) $r['user_id']] = $akhir ? self::selisihHari($today, (string) $akhir) : null;
        }

        return $out;
    }
}
