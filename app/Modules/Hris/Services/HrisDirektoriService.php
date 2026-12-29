<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDivisi;

/**
 * The Kelola "Karyawan" list, one page at a time: employees first, then daily
 * workers (DW module, another database). Filters and counts run here so the
 * browser never needs the whole directory.
 */
final class HrisDirektoriService
{
    public function __construct(
        private readonly HrisKaryawanService $karyawan,
        private readonly HrisKontrakService $kontrak,
        private readonly DwService $dw,
        private readonly HrisDwAkunService $akun,
        private readonly HrisAttendanceService $hadir,
    ) {}

    /**
     * @param  string[]|null  $scope  user ids this viewer may read, null = everyone
     * @param  array<string,mixed>  $f  validated request input
     * @param  array{pii:bool,wajah:bool,dw:bool,dwHp:bool,hrdDw:bool}  $hak
     * @return array{data:array<int,array<string,mixed>>,meta:array<string,mixed>}
     */
    public function halaman(?array $scope, array $f, array $hak): array
    {
        $today = HrisKontrakService::hariIni();
        $status = (string) ($f['status'] ?? 'aktif');
        $q = trim((string) ($f['q'] ?? ''));
        $jenis = (string) ($f['jenis'] ?? 'semua');
        $cepat = (string) ($f['cepat'] ?? '');
        $statusKerja = (string) ($f['status_kerja'] ?? '');
        $saring = (string) ($f['saring'] ?? '');
        $divisiId = (string) ($f['divisi'] ?? '');

        $rows = $this->karyawan->list($scope, $hak['pii'], $f);
        $sisa = $this->kontrak->sisaHariPeta($rows, $today);
        $rows = array_map(fn (array $r) => $r + ['kontrak_sisa_hari' => $sisa[$r['user_id']] ?? null], $rows);
        if ($statusKerja !== '') {
            $rows = array_values(array_filter($rows, fn ($r) => ($r['status_kerja'] ?? '') === $statusKerja));
        }

        $per = $this->tindakLanjut($rows, $today, $hak['wajah']);
        $baris = $cepat === '' ? $rows : ($per[$cepat] ?? []);

        $pekerja = [];
        $dwGagal = false;
        if ($hak['dw']) {
            // The DW module has its own database: employees still list when it is down.
            try {
                $pekerja = $this->pekerja($today, $hak);
            } catch (\Throwable $e) {
                report($e);
                $dwGagal = true;
            }
        }
        // The follow-up cards, "saring" and status kerja are about employees only.
        $dwTampil = $hak['dw'] && $jenis !== 'karyawan' && $cepat === '' && $saring === '' && $statusKerja === '';
        $barisDw = $dwTampil ? $this->saringDw($pekerja, $status, $divisiId, $q) : [];

        $semua = [
            ...array_map(fn ($r) => ['jenis' => 'karyawan', 'karyawan' => $r, 'dw' => null], $jenis === 'dw' ? [] : $baris),
            ...array_map(fn ($p) => ['jenis' => 'dw', 'karyawan' => null, 'dw' => $p], $barisDw),
        ];
        $hasil = HrisHalaman::potong($semua, $f);
        $hasil['meta'] += [
            'total_karyawan' => $jenis === 'dw' ? 0 : count($baris),
            'total_dw' => count($barisDw),
            'dw_gagal' => $dwGagal,
            'ringkasan' => [
                'karyawan_aktif' => count($this->karyawan->list($scope, false, ['status' => 'aktif'])),
                'dw_aktif' => $hak['dw'] ? count(array_filter($pekerja, fn ($p) => $p['status'] === 'AKTIF')) : null,
                'lengkapi' => count($per['lengkapi']),
                'kontrak' => count($per['kontrak']),
                'percobaan' => count($per['percobaan']),
                'wajah' => $hak['wajah'] ? count($per['wajah']) : null,
            ],
        ];

        return $hasil;
    }

    /**
     * Who needs attention, among rows still employed.
     *
     * @param  array<int,array<string,mixed>>  $rows
     * @return array{lengkapi:array<int,mixed>,kontrak:array<int,mixed>,percobaan:array<int,mixed>,wajah:array<int,mixed>}
     */
    private function tindakLanjut(array $rows, string $today, bool $wajah): array
    {
        $aktif = array_values(array_filter($rows, fn ($r) => empty($r['tanggal_keluar']) || $r['tanggal_keluar'] >= $today));
        $punya = $wajah ? array_flip(array_map(fn ($w) => (string) $w['user_id'], $this->hadir->listFaces())) : [];
        $dekat = static function (?string $tgl, int $batas) use ($today): bool {
            return ! empty($tgl) && (strtotime($tgl) - strtotime($today)) / 86400 <= $batas;
        };

        return [
            'lengkapi' => array_values(array_filter($aktif, fn ($r) => ! self::lengkap($r))),
            'kontrak' => array_values(array_filter($aktif, fn ($r) => $dekat($r['akhir_kontrak'] ?? null, 30))),
            'percobaan' => array_values(array_filter($aktif, fn ($r) => ($r['status_kerja'] ?? '') === 'PROBATION' && $dekat($r['akhir_percobaan'] ?? null, 14))),
            'wajah' => $wajah ? array_values(array_filter($aktif, fn ($r) => ! isset($punya[(string) $r['user_id']]))) : [],
        ];
    }

    /**
     * Same checks as the profile checklist (web `kontrak.ts`).
     *
     * @param  array<string,mixed>  $r
     */
    private static function lengkap(array $r): bool
    {
        foreach (['divisi', 'jabatan', 'tanggal_gabung', 'nik', 'jenis_kelamin', 'tanggal_lahir', 'alamat', 'kontak_darurat_nama', 'kontak_darurat_hp', 'no_hp'] as $k) {
            if (empty($r[$k])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array{dwHp:bool,hrdDw:bool}  $hak
     * @return array<int,array<string,mixed>>
     */
    private function pekerja(string $today, array $hak): array
    {
        $rows = $this->dw->readAll($today, $today, $hak['dwHp'])['pekerja'];
        if (! $hak['hrdDw']) {
            return $rows;
        }
        $ringkas = $this->akun->ringkasan();

        return array_map(fn ($p) => $p + ['akun' => $ringkas[(string) $p['id']] ?? ['ada' => false, 'status' => 'BELUM_ADA']], $rows);
    }

    /**
     * @param  array<int,array<string,mixed>>  $pekerja
     * @return array<int,array<string,mixed>>
     */
    private function saringDw(array $pekerja, string $status, string $divisiId, string $q): array
    {
        $kunci = null;
        if ($divisiId !== '') {
            $d = HrisDivisi::query()->find($divisiId);
            $kunci = $d ? [mb_strtolower((string) $d->kode), mb_strtolower((string) $d->nama)] : [];
        }
        $q = mb_strtolower($q);

        return array_values(array_filter($pekerja, function ($p) use ($status, $kunci, $q) {
            if ($status === 'aktif' && $p['status'] !== 'AKTIF') {
                return false;
            }
            if ($status === 'keluar' && $p['status'] === 'AKTIF') {
                return false;
            }
            if ($kunci !== null) {
                $milik = array_map(fn ($x) => mb_strtolower(trim($x)), explode(',', (string) $p['divisi']));
                if (array_intersect($kunci, $milik) === []) {
                    return false;
                }
            }

            return $q === '' || str_contains(mb_strtolower((string) $p['nama']), $q) || str_contains((string) ($p['hp'] ?? ''), $q);
        }));
    }
}
