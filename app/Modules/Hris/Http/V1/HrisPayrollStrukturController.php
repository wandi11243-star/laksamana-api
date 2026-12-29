<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisHalaman;
use App\Modules\Hris\Services\HrisJejakAkses;
use App\Modules\Hris\Services\HrisKaryawanService;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisMealService;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * /api/v1/hris/payroll — salary structures + versioned settings.
 * Structures and settings are HR-only; crew read their own structure via
 * `saya`. Controllers validate shapes only; ranges live in the service.
 */
final class HrisPayrollStrukturController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisPayrollStrukturService $struktur,
        private readonly HrisLingkup $lingkup,
        private readonly HrisMealService $makan,
        private readonly HrisJejakAkses $jejak,
    ) {
        parent::__construct($access);
    }

    // ------------------------------------------------------------ pengaturan

    public function pengaturan(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me) {
            // Finance reads the same figures the draft it checks was computed from.
            $this->lingkup->assertHrAtauFinance($me, 'Melihat pengaturan payroll');

            return $this->struktur->pengaturan()
                + ['bolehAturKomponen' => $this->access->isModuleAdmin((string) ($me['id'] ?? ''), 'hris')];
        });
    }

    public function pengaturanKru(): JsonResponse
    {
        return $this->run(fn () => $this->struktur->pengaturanKru());
    }

    public function simpanPengaturan(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $this->lingkup->assertHr($me, 'Menyimpan pengaturan payroll');
        $d = $r->validate([
            'tarifLemburJam' => ['nullable', 'integer', 'min:0'],
            'maksLemburJamHari' => ['nullable', 'numeric', 'min:0'],
            'pembagiJam' => ['nullable', 'integer'],
            'overtimeLeaveJam' => ['nullable', 'numeric', 'min:0'],
            'pembulatan' => ['nullable', 'string', 'max:16'],
            'pergantianGaji' => ['nullable', 'string', 'max:16'],
            'plafonKlaim' => ['nullable'],
            'overtimeLeaveBerlakuBulan' => ['nullable', 'integer'],
            'hariKerjaSebulan' => ['nullable', 'integer'],
            'daftarBank' => ['nullable', 'array'],
            'thrHMinus' => ['nullable', 'integer', 'min:0'],
            'bankUtama' => ['nullable', 'string', 'max:64'],
            'dendaProbation' => ['nullable', 'array'],
            'pajakAktif' => ['nullable', 'boolean'],
            'bpjsAktif' => ['nullable', 'boolean'],
            'jabatanEligible' => ['nullable', 'array'],
            'terPerTahun' => ['nullable', 'array'],
            'bpjsPerTahun' => ['nullable', 'array'],
            'komponenGaji' => ['nullable', 'array'],
            'komponenGaji.*.kode' => ['required_with:komponenGaji', 'string', 'max:64'],
            'komponenGaji.*.nama' => ['required_with:komponenGaji', 'string', 'max:64'],
            'komponenGaji.*.aktif' => ['nullable', 'boolean'],
            'komponenGaji.*.dibayar_saat' => ['nullable', 'array'],
        ]);

        if (array_key_exists('komponenGaji', $d) || $r->has('komponenGaji')) {
            $uid = (string) ($me['id'] ?? '');
            if (! $this->access->isModuleAdmin($uid, 'hris')) {
                // Non-admin HR sending identical components is accepted and stripped before save.
                if ($this->struktur->komponenGajiSama($d['komponenGaji'] ?? null)) {
                    unset($d['komponenGaji']);
                } else {
                    throw new HrisError('forbidden', 'Hanya Admin Modul HRIS yang boleh mengubah komponen gaji.', 403);
                }
            }
        }
        if (array_key_exists('pergantianGaji', $d) || $r->has('pergantianGaji')) {
            if (! $this->access->isModuleAdmin((string) ($me['id'] ?? ''), 'hris')) {
                throw new HrisError('forbidden', 'Hanya Admin Modul HRIS yang boleh mengubah aturan pergantian gaji.', 403);
            }
        }

        return $this->run(function () use ($me, $d) {
            return $this->struktur->simpanPengaturan(
                array_filter($d, fn ($v) => $v !== null), self::s($me['name']));
        });
    }

    // -------------------------------------------------------------- struktur

    public function struktur(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['user_id' => ['required', 'string', 'max:64']]);

        return $this->run(function () use ($me, $d) {
            $this->lingkup->assertHr($me, 'Melihat struktur gaji');
            $out = $this->struktur->struktur($d['user_id']);
            $this->jejak->catat($me, 'struktur_gaji', $d['user_id']);

            return $out;
        });
    }

    public function simpanStruktur(Request $r, string $user_id): JsonResponse
    {
        $me = $this->me($r);
        $this->lingkup->assertHr($me, 'Menyimpan struktur gaji');
        $d = $r->validate([
            'pokok' => ['nullable', 'numeric', 'min:0'],
            'tunjangan' => ['nullable', 'array', 'max:20'],
            'tunjangan.*.kode' => ['nullable', 'string', 'max:64'],
            'tunjangan.*.nama' => ['required', 'string', 'max:64'],
            'tunjangan.*.nominal' => ['required', 'numeric', 'min:0'],
            'tunjangan.*.tarif_harian' => ['nullable', 'numeric', 'min:0'],
            'tunjangan.*.kena_pajak' => ['nullable', 'boolean'],
            'tunjangan.*.kena_bpjs' => ['nullable', 'boolean'],
            'bank_nama' => ['nullable', 'string', 'max:64'],
            'bank_no' => ['nullable', 'string', 'max:64'],
            'npwp' => ['nullable', 'string', 'max:32'],
            'ptkp' => ['nullable', 'string', 'max:8'],
            'probation' => ['nullable', 'boolean'],
        ]);

        return $this->run(function () use ($me, $user_id, $d) {
            return $this->struktur->simpanStruktur($user_id,
                array_filter($d, fn ($v) => $v !== null), self::s($me['name']));
        });
    }

    public function strukturSemua(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me) {
            $this->lingkup->assertHr($me, 'Melihat struktur gaji');
            $out = $this->struktur->strukturSemua();
            $this->jejak->catat($me, 'struktur_gaji_semua', '', ['jumlah' => count($out)]);

            return $out;
        });
    }

    /** The bulk form: active employees with their structure, one page per request. */
    public function massal(Request $r, HrisKaryawanService $karyawan): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['q' => ['nullable', 'string', 'max:120'], 'belum' => ['nullable', 'boolean']] + HrisHalaman::ATURAN);

        try {
            $this->lingkup->assertHr($me, 'Melihat struktur gaji');
            $struktur = array_column($this->struktur->strukturSemua(), null, 'user_id');
            $semua = array_map(fn (array $k) => [
                'karyawan' => ['user_id' => $k['user_id'], 'nama' => $k['nama'], 'divisi' => $k['divisi'], 'jabatan' => $k['jabatan']],
                'struktur' => $struktur[$k['user_id']] ?? null,
            ], $karyawan->list(null, false, ['status' => 'aktif']));
            $kosong = array_values(array_filter($semua, fn ($b) => ! self::gajiTerisi($b['struktur'])));
            $q = mb_strtolower(trim((string) ($d['q'] ?? '')));
            $rows = ! empty($d['belum']) ? $kosong : $semua;
            if ($q !== '') {
                $rows = array_values(array_filter($rows, fn ($b) => str_contains(mb_strtolower($b['karyawan']['nama']), $q)));
            }
            $hal = HrisHalaman::potong($rows, $d);
            $this->jejak->catat($me, 'struktur_gaji_semua', '', ['jumlah' => count($hal['data'])]);

            return ApiResponse::ok($hal['data'], $hal['meta'] + ['semua' => count($semua), 'belum' => count($kosong)]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** @param array<string,mixed>|null $s */
    private static function gajiTerisi(?array $s): bool
    {
        if ($s === null) {
            return false;
        }
        if (($s['pokok'] ?? 0) > 0) {
            return true;
        }
        foreach ((array) ($s['tunjangan'] ?? []) as $t) {
            $t = (array) $t;
            if (($t['nominal'] ?? 0) > 0 || ($t['tarif_harian'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    public function simpanMassal(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $this->lingkup->assertHr($me, 'Menyimpan struktur gaji');
        $d = $r->validate([
            'baris' => ['required', 'array', 'max:500'],
            'baris.*.user_id' => ['required', 'string', 'max:64'],
            'baris.*.pokok' => ['nullable', 'numeric', 'min:0'],
            'baris.*.tunjangan' => ['nullable', 'array', 'max:20'],
            'baris.*.tunjangan.*.kode' => ['nullable', 'string', 'max:64'],
            'baris.*.tunjangan.*.nama' => ['required', 'string', 'max:64'],
            'baris.*.tunjangan.*.nominal' => ['required', 'numeric', 'min:0'],
            'baris.*.tunjangan.*.tarif_harian' => ['nullable', 'numeric', 'min:0'],
            'baris.*.tunjangan.*.kena_pajak' => ['nullable', 'boolean'],
            'baris.*.tunjangan.*.kena_bpjs' => ['nullable', 'boolean'],
            'baris.*.bank_nama' => ['nullable', 'string', 'max:64'],
            'baris.*.bank_no' => ['nullable', 'string', 'max:64'],
        ]);

        return $this->run(fn () => $this->struktur->simpanMassal($d['baris'], self::s($me['name'])));
    }

    public function daftarPerubahan(Request $r, string $user_id): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me, $user_id) {
            $this->lingkup->assertHr($me, 'Melihat perubahan gaji');

            return $this->struktur->daftarPerubahan($user_id);
        });
    }

    public function jadwalkanPerubahan(Request $r, string $user_id): JsonResponse
    {
        $me = $this->me($r);
        $this->lingkup->assertHr($me, 'Menjadwalkan perubahan gaji');
        $d = $r->validate([
            'berlaku_bulan' => ['required', 'string', 'max:7'],
            'berlaku_tanggal' => ['nullable', 'string', 'max:10'],
            'pokok' => ['required', 'numeric', 'min:0'],
            'tunjangan' => ['nullable', 'array', 'max:20'],
            'tunjangan.*.kode' => ['nullable', 'string', 'max:64'],
            'tunjangan.*.nama' => ['required', 'string', 'max:64'],
            'tunjangan.*.nominal' => ['required', 'numeric', 'min:0'],
            'tunjangan.*.tarif_harian' => ['nullable', 'numeric', 'min:0'],
            'tunjangan.*.kena_pajak' => ['nullable', 'boolean'],
            'tunjangan.*.kena_bpjs' => ['nullable', 'boolean'],
            'alasan' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->run(fn () => $this->struktur->jadwalkanPerubahan($user_id, $d, self::s($me['name'])));
    }

    /** Stateless payroll calculation simulation without writing data or audit log. HR or Finance only. */
    public function simulasi(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me, $r) {
            $this->lingkup->assertHrAtauFinance($me, 'Melakukan simulasi payroll');

            $d = $r->all();
            $userId = isset($d['user_id']) && is_string($d['user_id']) && trim($d['user_id']) !== ''
                ? trim($d['user_id']) : null;
            $adaTarif = array_key_exists('tarif_harian', $d) && $d['tarif_harian'] !== null && $d['tarif_harian'] !== '';

            if (! $adaTarif && $userId !== null) {
                $divisi = $this->makan->divisiOf($userId);
                $grade = $this->makan->gradeOf($userId);
                $sekarang = Carbon::now('Asia/Jakarta');
                $bulan = $sekarang->format('Y-m');
                $d['tarif_harian'] = $this->makan->nominalUntukOrang($userId, $divisi, $grade, $bulan);
            }

            return $this->struktur->simulasi($d);
        });
    }

    public function batalPerubahan(Request $r, string $user_id, string $id): JsonResponse
    {
        $me = $this->me($r);
        $this->lingkup->assertHr($me, 'Membatalkan perubahan gaji');

        return $this->run(function () use ($user_id, $id, $me) {
            $this->struktur->batalPerubahan($user_id, $id, self::s($me['name']));

            return ['dibatalkan' => true];
        });
    }

    /** Crew read-only preview of their own structure (ESS). */
    public function strukturSaya(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(fn () => $this->struktur->struktur(self::s($me['id'])));
    }
}
