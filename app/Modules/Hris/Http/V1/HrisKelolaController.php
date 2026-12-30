<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Http\V1\Concerns\GerbangKelola;
use App\Modules\Hris\Services\HrisDirektoriService;
use App\Modules\Hris\Services\HrisDivisiService;
use App\Modules\Hris\Services\HrisDokumenService;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisHalaman;
use App\Modules\Hris\Services\HrisJabatanService;
use App\Modules\Hris\Services\HrisJejakAkses;
use App\Modules\Hris\Services\HrisKaryawanService;
use App\Modules\Hris\Services\HrisKontrakService;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisShiftService;
use App\Modules\Hris\Services\PunchRules;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris/kelola — Karyawan, org chart, Divisi, Jabatan (E1–E9) and
 * master shift (J1–J4), ADR-0012.
 *
 *   Pengelola  HR (HRIS admins + `hr` list) and Pengelola Roster (admins of
 *              jadwal, Tim HRD): read everything, add and change Karyawan.
 *   HR         Divisi, Jabatan and shift master data (shifts are readable
 *              by every HRIS user: they carry no personal data).
 *   Kepala     a Kepala Divisi: their Divisi's Karyawan and their own org
 *              subtree, without personal data; no writes.
 *   Crew       nothing here (Q26).
 */
final class HrisKelolaController extends HrisBaseController
{
    use GerbangKelola;

    public function __construct(
        OfficeAccess $access,
        private readonly HrisLingkup $lingkup,
        private readonly HrisKaryawanService $karyawan,
        private readonly HrisDivisiService $divisi,
        private readonly HrisJabatanService $jabatan,
        private readonly HrisShiftService $shift,
        private readonly HrisKontrakService $kontrak,
        private readonly HrisDokumenService $dokumen,
        private readonly HrisJejakAkses $jejak,
    ) {
        parent::__construct($access);
    }

    // ---------------------------------------------------------------- karyawan

    public function index(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $f = $r->validate(['status' => ['nullable', 'in:aktif,keluar,semua'], 'divisi' => ['nullable', 'string', 'max:26'],
            'q' => ['nullable', 'string', 'max:120'], 'saring' => ['nullable', 'in:kontrak,dokumen']]);

        return $this->run(function () use ($me, $f) {
            $scope = $this->scopeBaca($me);
            $today = HrisKontrakService::hariIni();
            $saring = self::s($f['saring'] ?? '');
            if ($saring === 'kontrak') {
                $f['hanya'] = $this->kontrak->idSaringKontrak($today);
            } elseif ($saring === 'dokumen') {
                // Documents are HR only, so is the filter built on them.
                $this->lingkup->assertHr($me, 'Filter dokumen');
                $f['hanya'] = $this->dokumen->idSaring($today);
            }
            $pii = $this->pengelola($me);
            $rows = $this->karyawan->list($scope, $pii, $f);
            if ($pii) {
                $this->jejak->catat($me, 'daftar_karyawan', '', ['jumlah' => count($rows)]);
            }
            $sisa = $this->kontrak->sisaHariPeta($rows, $today);

            return array_map(fn (array $row) => $row + ['kontrak_sisa_hari' => $sisa[$row['user_id']] ?? null], $rows);
        });
    }

    /** The Karyawan screen: employees and daily workers together, one page per request. */
    public function direktori(Request $r, HrisDirektoriService $direktori, DwService $dw): JsonResponse
    {
        $me = $this->me($r);
        $f = $r->validate(['status' => ['nullable', 'in:aktif,keluar,semua'], 'divisi' => ['nullable', 'string', 'max:26'],
            'q' => ['nullable', 'string', 'max:120'], 'saring' => ['nullable', 'in:kontrak,dokumen'],
            'status_kerja' => ['nullable', 'string', 'max:20'], 'jenis' => ['nullable', 'in:semua,karyawan,dw'],
            'cepat' => ['nullable', 'in:lengkapi,kontrak,percobaan,wajah']] + HrisHalaman::ATURAN);

        try {
            $scope = $this->scopeBaca($me);
            $today = HrisKontrakService::hariIni();
            $saring = self::s($f['saring'] ?? '');
            if ($saring === 'kontrak') {
                $f['hanya'] = $this->kontrak->idSaringKontrak($today);
            } elseif ($saring === 'dokumen') {
                $this->lingkup->assertHr($me, 'Filter dokumen');
                $f['hanya'] = $this->dokumen->idSaring($today);
            }
            $pii = $this->pengelola($me);
            $punyaDw = $this->access->hasModule(self::s($me['id'] ?? ''), 'dw');
            $hasil = $direktori->halaman($scope, $f, [
                'pii' => $pii, 'wajah' => $this->lingkup->isHr($me), 'dw' => $punyaDw,
                'dwHp' => $punyaDw && $dw->bolehLihat($me), 'hrdDw' => $punyaDw && $dw->isHrd($me),
            ]);
            if ($pii) {
                $this->jejak->catat($me, 'daftar_karyawan', '', ['jumlah' => count($hasil['data'])]);
            }

            return ApiResponse::ok($hasil['data'], $hasil['meta']);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function show(Request $r, string $userId): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me, $userId) {
            $scope = $this->scopeBaca($me);
            if ($scope !== null && ! in_array($userId, $scope, true)) {
                throw new HrisError('forbidden', 'Tidak berhak melihat karyawan ini.', 403);
            }

            $pii = $this->pengelola($me);
            $out = $this->karyawan->detail($userId, $pii);
            if ($pii && $userId !== self::s($me['id'] ?? '')) {
                $this->jejak->catat($me, 'profil_karyawan', $userId);
            }

            return $out;
        });
    }

    /** Who opened or downloaded personal data (HrisJejakAkses). The owner and HR only. */
    public function jejakAkses(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'oleh' => ['nullable', 'string', 'max:120']]);

        try {
            if (! $this->lingkup->isPemilik($me) && ! $this->lingkup->isHr($me)) {
                throw new HrisError('forbidden', 'Catatan akses data pribadi hanya untuk pemilik dan HR.', 403);
            }
            $hasil = $this->jejak->daftar((int) ($d['page'] ?? 1), (int) ($d['per_page'] ?? 50), self::s($d['oleh'] ?? ''));

            return ApiResponse::ok($hasil['data'], $hasil['meta']);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function calon(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me) {
            $this->assertPengelola($me, 'Daftar calon karyawan');

            return $this->karyawan->calon();
        });
    }

    public function store(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate($this->aturan() + [
            'nama' => ['required', 'string', 'max:120'],
            'pin' => ['nullable', 'string', 'regex:/^\d{4,8}$/'],
            'tim' => ['nullable', 'string', 'max:255'],
            'no_hp' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'string', 'max:190'],
        ]);

        return $this->run(function () use ($me, $d) {
            $this->assertPengelola($me, 'Menambah karyawan');

            return $this->karyawan->create($d, self::by($me));
        }, 201);
    }

    public function jadikan(Request $r, string $userId): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate($this->aturan());

        return $this->run(function () use ($me, $userId, $d) {
            $this->assertPengelola($me, 'Menjadikan karyawan');

            return $this->karyawan->jadikan($userId, $d, self::by($me));
        }, 201);
    }

    public function update(Request $r, string $userId): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate($this->aturan() + [
            'berlaku_dari' => ['nullable', 'date_format:Y-m-d'],
            'catatan' => ['nullable', 'string', 'max:255'],
            'berubah' => ['nullable', 'integer'],
        ]);

        return $this->run(function () use ($me, $userId, $d) {
            $this->assertPengelola($me, 'Mengubah karyawan');

            return $this->karyawan->update($userId, $d, self::by($me));
        });
    }

    public function keluar(Request $r, string $userId): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['tanggal' => ['required', 'date_format:Y-m-d'], 'alasan' => ['required', 'string', 'max:16'],
            'catatan' => ['nullable', 'string', 'max:255'], 'berubah' => ['nullable', 'integer']]);

        return $this->run(function () use ($me, $userId, $d) {
            $this->assertPengelola($me, 'Mencatat karyawan keluar');

            return $this->karyawan->keluar($userId, $d, self::by($me));
        });
    }

    /**
     * Delete a former employee and their Office login (Admin Modul HRIS only).
     * History stays; see HrisKaryawanService::hapus.
     */
    public function hapus(Request $r, string $userId): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me, $userId) {
            $this->assertPengelola($me, 'Menghapus karyawan');
            if (! $this->access->isModuleAdmin(self::s($me['id'] ?? ''), 'hris')) {
                throw new HrisError('forbidden', 'Hanya Admin Modul HRIS yang boleh menghapus karyawan.', 403);
            }

            return $this->karyawan->hapus($userId, self::s($me['id'] ?? ''), self::by($me));
        });
    }

    public function batalKeluar(Request $r, string $userId): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me, $userId) {
            $this->assertPengelola($me, 'Membatalkan karyawan keluar');

            return $this->karyawan->batalKeluar($userId, self::by($me));
        });
    }

    public function struktur(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me) {
            if ($this->pengelola($me)) {
                return $this->karyawan->struktur();
            }
            if ($this->kepala($me)) {
                return $this->karyawan->struktur(self::s($me['id']));
            }
            throw new HrisError('forbidden', 'Struktur organisasi hanya untuk HR dan Kepala Divisi.', 403);
        });
    }

    /** @return array<string,array<int,string>> */
    private function aturan(): array
    {
        return [
            'divisi_id' => ['nullable', 'string', 'max:26'],
            'jabatan_id' => ['nullable', 'string', 'max:26'],
            'atasan_user_id' => ['nullable', 'string', 'max:64'],
            'shift_bawaan' => ['nullable', 'string', 'max:16'],
            'status_kerja' => ['nullable', 'string', 'max:12'],
            'nik' => ['nullable', 'string', 'max:24'],
            'jenis_kelamin' => ['nullable', 'string', 'max:1'],
            'tanggal_lahir' => ['nullable', 'date_format:Y-m-d'],
            'alamat' => ['nullable', 'string', 'max:500'],
            'kontak_darurat_nama' => ['nullable', 'string', 'max:120'],
            'kontak_darurat_hp' => ['nullable', 'string', 'max:32'],
            'tanggal_gabung' => ['nullable', 'date_format:Y-m-d'],
            'akhir_percobaan' => ['nullable', 'date_format:Y-m-d'],
            'akhir_kontrak' => ['nullable', 'date_format:Y-m-d'],
            'tempat_lahir' => ['nullable', 'string', 'max:80'],
            'agama' => ['nullable', 'string', 'max:16'],
            'status_nikah' => ['nullable', 'string', 'max:16'],
            'golongan_darah' => ['nullable', 'string', 'max:2'],
            'alamat_ktp' => ['nullable', 'string', 'max:500'],
            'bpjs_tk' => ['nullable', 'string', 'max:32'],
            'bpjs_kes' => ['nullable', 'string', 'max:32'],
        ];
    }

    // ------------------------------------------------------------------ divisi

    public function divisiIndex(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me) {
            $this->scopeBaca($me);

            return $this->divisi->list();
        });
    }

    public function divisiStore(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['nama' => ['required', 'string', 'max:60'], 'jenis' => ['required', 'in:shift,kantor'],
            'urutan' => ['nullable', 'integer']]);

        return $this->run(function () use ($me, $d) {
            $this->lingkup->assertHr($me, 'Membuat Divisi');
            $div = $this->divisi->create($d, self::by($me));

            return $this->divisi->shape($div, 0);
        }, 201);
    }

    public function divisiUpdate(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['nama' => ['sometimes', 'string', 'max:60'], 'jenis' => ['sometimes', 'in:shift,kantor'],
            'urutan' => ['sometimes', 'integer'], 'aktif' => ['sometimes', 'boolean'], 'berubah' => ['nullable', 'integer'],
            'karir_ringkas' => ['sometimes', 'nullable', 'string', 'max:200'], 'karir_deskripsi' => ['sometimes', 'nullable', 'string', 'max:5000']]);

        return $this->run(function () use ($me, $id, $d) {
            $this->lingkup->assertHr($me, 'Mengubah Divisi');
            $div = $this->divisi->update($id, $d, self::by($me));

            return $this->divisi->shape($div, $this->divisi->anggota($div));
        });
    }

    public function divisiDestroy(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me, $id) {
            $this->lingkup->assertHr($me, 'Menghapus Divisi');
            $this->divisi->delete($id, self::by($me));

            return ['dihapus' => true];
        });
    }

    public function divisiKepala(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['user_ids' => ['present', 'array'], 'user_ids.*' => ['string', 'max:64']]);

        return $this->run(function () use ($me, $id, $d) {
            $this->lingkup->assertHr($me, 'Mengatur Kepala Divisi');

            return $this->divisi->setKepala($id, $d['user_ids'], self::by($me));
        });
    }

    public function divisiPindahkan(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['ke' => ['required', 'string', 'max:26'], 'berlaku_dari' => ['nullable', 'date_format:Y-m-d']]);

        return $this->run(function () use ($me, $id, $d) {
            $this->lingkup->assertHr($me, 'Memindahkan anggota Divisi');
            $this->divisi->find($id);
            $n = $this->karyawan->pindahkanDivisi($id, $d['ke'],
                $d['berlaku_dari'] ?? PunchRules::tglWib(PunchRules::ms()), self::by($me));

            return ['dipindah' => $n];
        });
    }

    // ----------------------------------------------------------------- jabatan

    public function jabatanIndex(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me) {
            $this->scopeBaca($me);

            return $this->jabatan->list();
        });
    }

    public function jabatanStore(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['nama' => ['required', 'string', 'max:120'], 'level_id' => ['required', 'string', 'max:26'],
            'divisi_id' => ['nullable', 'string', 'max:26'], 'urutan' => ['nullable', 'integer']]);

        return $this->run(function () use ($me, $d) {
            $this->lingkup->assertHr($me, 'Membuat jabatan');

            return $this->jabatan->shape($this->jabatan->create($d, self::by($me))->load('level'));
        }, 201);
    }

    public function jabatanUpdate(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['nama' => ['sometimes', 'string', 'max:120'], 'level_id' => ['sometimes', 'string', 'max:26'],
            'divisi_id' => ['sometimes', 'nullable', 'string', 'max:26'], 'urutan' => ['sometimes', 'integer'],
            'aktif' => ['sometimes', 'boolean'], 'berubah' => ['nullable', 'integer']]);

        return $this->run(function () use ($me, $id, $d) {
            $this->lingkup->assertHr($me, 'Mengubah jabatan');

            return $this->jabatan->shape($this->jabatan->update($id, $d, self::by($me)));
        });
    }

    public function jabatanDestroy(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me, $id) {
            $this->lingkup->assertHr($me, 'Menghapus jabatan');
            $this->jabatan->delete($id, self::by($me));

            return ['dihapus' => true];
        });
    }

    public function levelStore(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['nama' => ['required', 'string', 'max:60'], 'urutan' => ['nullable', 'integer']]);

        return $this->run(function () use ($me, $d) {
            $this->lingkup->assertHr($me, 'Membuat level jabatan');

            return $this->jabatan->shapeLevel($this->jabatan->createLevel($d, self::by($me)));
        }, 201);
    }

    public function levelUpdate(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['nama' => ['sometimes', 'string', 'max:60'], 'urutan' => ['sometimes', 'integer'],
            'aktif' => ['sometimes', 'boolean'], 'berubah' => ['nullable', 'integer']]);

        return $this->run(function () use ($me, $id, $d) {
            $this->lingkup->assertHr($me, 'Mengubah level jabatan');

            return $this->jabatan->shapeLevel($this->jabatan->updateLevel($id, $d, self::by($me)));
        });
    }

    public function levelDestroy(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me, $id) {
            $this->lingkup->assertHr($me, 'Menghapus level jabatan');
            $this->jabatan->deleteLevel($id, self::by($me));

            return ['dihapus' => true];
        });
    }

    // ------------------------------------------------------------------- shift

    public function shiftIndex(Request $r): JsonResponse
    {
        return $this->run(fn () => $this->shift->list());
    }

    public function shiftStore(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate($this->aturanShift() + ['nama' => ['required', 'string', 'max:32']]);

        return $this->run(function () use ($me, $d) {
            $this->lingkup->assertHr($me, 'Membuat shift');

            return $this->shift->create($d, self::by($me));
        }, 201);
    }

    public function shiftUpdate(Request $r, string $kode): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate($this->aturanShift() + ['nama' => ['sometimes', 'string', 'max:32'],
            'urutan' => ['sometimes', 'integer'], 'aktif' => ['sometimes', 'boolean']]);

        return $this->run(function () use ($me, $kode, $d) {
            $this->lingkup->assertHr($me, 'Mengubah shift');

            return $this->shift->update($kode, $d, self::by($me));
        });
    }

    public function shiftDestroy(Request $r, string $kode): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me, $kode) {
            $this->lingkup->assertHr($me, 'Menghapus shift');
            $this->shift->delete($kode, self::by($me));

            return ['dihapus' => true];
        });
    }

    /** @return array<string,array<int,string>> */
    private function aturanShift(): array
    {
        return [
            'warna' => ['sometimes', 'string', 'max:7'],
            'libur' => ['sometimes', 'boolean'],
            'blok' => ['sometimes', 'array', 'max:3'],
            'blok.*.mulai' => ['required_with:blok', 'string', 'max:5'],
            'blok.*.selesai' => ['required_with:blok', 'string', 'max:5'],
            'divisi' => ['sometimes', 'array'],
            'divisi.*' => ['string', 'max:32'],
            'toleransi' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:120'],
            'fleksibel_menit' => ['sometimes', 'nullable', 'integer', 'min:60', 'max:900'],
        ];
    }
}
