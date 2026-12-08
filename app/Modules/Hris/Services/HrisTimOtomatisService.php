<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\OfficeAccess;
use App\Modules\Account\Services\AccountService;
use App\Modules\Hris\Models\HrisJabatan;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisPengaturan;
use App\Support\TimOtomatis;

/**
 * Tim from Divisi + Jabatan (owner, Dec 2026). HR sets labels per Jabatan,
 * reviews the proposed Tim of every Karyawan next to what it takes away, and
 * applies it per person. Nothing changes until HR applies: a Tim is written
 * only by terapkan(), or by HrisKaryawanService when the Tim already
 * followed the old Divisi/Jabatan (ikutiPerubahan()).
 *
 * Labels live in hris_pengaturan under one key (no schema change). The Tim
 * itself is the Office `keterangan`, written through the same
 * rosterSaveUserCore path HRIS already uses for Jabatan and Divisi: name,
 * PIN, phone and Talenta id are passed back unchanged, so no login ends.
 */
final class HrisTimOtomatisService
{
    public const KUNCI = 'timJabatan';

    public function __construct(
        private readonly OfficeAccess $users,
        private readonly AccountService $account,
        private readonly HrisJadwalSinkron $jadwal,
        private readonly HrisAuditService $audit,
    ) {}

    // ------------------------------------------------------------- labels

    /** @return array<string,string> jabatan id => labels */
    public function label(): array
    {
        $row = HrisPengaturan::query()->where('kunci', self::KUNCI)->first();
        $nilai = $row?->nilai;
        $out = [];
        foreach (is_array($nilai) ? $nilai : [] as $id => $l) {
            if (is_string($id) && is_string($l) && trim($l) !== '') {
                $out[$id] = $l;
            }
        }

        return $out;
    }

    /**
     * Replace the labels of the Jabatan sent; an empty label removes it.
     * Ids of other Jabatan are kept.
     *
     * @param  array<string,mixed>  $peta
     * @return array<string,string>
     */
    public function simpanLabel(array $peta, string $by): array
    {
        $ada = HrisJabatan::query()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $baru = $this->label();
        foreach ($peta as $id => $l) {
            $id = (string) $id;
            if (! in_array($id, $ada, true)) {
                throw new HrisError('validation_failed', 'Jabatan tidak dikenal.', 422);
            }
            try {
                $bersih = TimOtomatis::bersihkanLabel($l);
            } catch (\InvalidArgumentException $e) {
                throw new HrisError('validation_failed', $e->getMessage(), 422);
            }
            if ($bersih === null) {
                unset($baru[$id]);
            } else {
                $baru[$id] = $bersih;
            }
        }
        HrisPengaturan::query()->updateOrCreate(['kunci' => self::KUNCI],
            ['nilai' => $baru, 'berlaku_dari' => PunchRules::tglWib(PunchRules::ms())]);
        $this->audit->record($by, 'tim_jabatan_disimpan', 'hris_pengaturan', self::KUNCI, ['jabatan' => array_keys($peta)]);

        return $baru;
    }

    // ------------------------------------------------------------ preview

    /** @return array<string,string> */
    private function override(): array
    {
        return $this->jadwal->divOverride();
    }

    /** Proposed Tim for one Karyawan (null without a Divisi). */
    public function usulan(HrisKaryawan $k, ?array $label = null): ?string
    {
        $label ??= $this->label();
        $k->loadMissing(['divisi', 'jabatan']);

        return TimOtomatis::susun($k->divisi?->nama, $k->divisi?->jenis,
            $k->jabatan_id !== null ? ($label[(string) $k->jabatan_id] ?? null) : null);
    }

    /**
     * Every active Karyawan with an Office User: current Tim, proposal and
     * its effect.
     *
     * @return array<int,array<string,mixed>>
     */
    public function pratinjau(): array
    {
        $label = $this->label();
        $override = $this->override();
        $hariIni = PunchRules::tglWib(PunchRules::ms());
        $out = [];
        $rows = HrisKaryawan::query()->with(['divisi', 'jabatan'])
            ->where('user_id', 'not like', 'dw:%')->get();
        foreach ($rows as $k) {
            if ($k->tanggal_keluar !== null && $k->tanggal_keluar->format('Y-m-d') < $hariIni) {
                continue;
            }
            $u = $this->users->userById((string) $k->user_id);
            if (! $u || (int) ($u['active'] ?? 0) !== 1) {
                continue;
            }
            $lama = (string) ($u['keterangan'] ?? '');
            $baru = $this->usulan($k, $label);
            $sama = $baru !== null && TimOtomatis::sama($lama, $baru);
            $out[] = [
                'user_id' => (string) $k->user_id,
                'nama' => (string) ($u['name'] ?? $k->user_id),
                'divisi' => $k->divisi?->nama,
                'jabatan_id' => $k->jabatan_id,
                'jabatan' => $k->jabatan?->nama,
                'tim_sekarang' => $lama,
                'tim_usulan' => $baru,
                'sama' => $sama,
                'dampak' => $baru === null || $sama ? null
                    : TimOtomatis::dampak((string) $k->user_id, $lama, $baru, $override),
            ];
        }
        usort($out, fn (array $a, array $b) => [(int) $a['sama'], (string) $a['divisi'], $a['nama']]
            <=> [(int) $b['sama'], (string) $b['divisi'], $b['nama']]);

        return $out;
    }

    // -------------------------------------------------------------- apply

    /**
     * Write the proposed Tim of the Users sent. A change that takes
     * something away (access, team, Stock team, Jadwal Divisi) is skipped
     * unless that User is also in $izinkanHilang: HR confirms each loss.
     *
     * @param  array<int,string>  $userIds
     * @param  array<int,string>  $izinkanHilang
     * @return array<int,array{user_id:string,nama:string,status:string,pesan:string}>
     */
    public function terapkan(array $userIds, array $izinkanHilang, string $by): array
    {
        $label = $this->label();
        $override = $this->override();
        $hasil = [];
        foreach (array_values(array_unique(array_map('strval', $userIds))) as $uid) {
            $k = HrisKaryawan::query()->with(['divisi', 'jabatan'])->where('user_id', $uid)->first();
            $u = $k ? $this->users->userById($uid) : null;
            $nama = (string) ($u['name'] ?? $uid);
            if (! $k || ! $u || (int) ($u['active'] ?? 0) !== 1 || str_starts_with($uid, 'dw:')) {
                $hasil[] = ['user_id' => $uid, 'nama' => $nama, 'status' => 'dilewati', 'pesan' => 'Bukan karyawan aktif.'];

                continue;
            }
            $lama = (string) ($u['keterangan'] ?? '');
            $baru = $this->usulan($k, $label);
            if ($baru === null) {
                $hasil[] = ['user_id' => $uid, 'nama' => $nama, 'status' => 'dilewati', 'pesan' => 'Divisi belum diisi.'];

                continue;
            }
            if (TimOtomatis::sama($lama, $baru)) {
                $hasil[] = ['user_id' => $uid, 'nama' => $nama, 'status' => 'sama', 'pesan' => 'Tim sudah sesuai.'];

                continue;
            }
            $d = TimOtomatis::dampak($uid, $lama, $baru, $override);
            if ($d['ada_yang_hilang'] && ! in_array($uid, $izinkanHilang, true)) {
                $hasil[] = ['user_id' => $uid, 'nama' => $nama, 'status' => 'dilewati',
                    'pesan' => 'Ada yang hilang; centang konfirmasi dulu.'];

                continue;
            }
            $this->tulis($uid, $u, $baru);
            $this->audit->record($by, 'tim_diterapkan', 'hris_karyawan', (string) $k->id,
                ['dari' => $lama, 'ke' => $baru]);
            $hasil[] = ['user_id' => $uid, 'nama' => $nama, 'status' => 'diterapkan', 'pesan' => $lama.' → '.$baru];
        }

        return $hasil;
    }

    /**
     * After HR changes a Karyawan's Divisi or Jabatan: the new Tim when the
     * Tim had followed the old values, else null (a hand-made Tim is left
     * alone). $sebelum is the proposal computed before the change.
     */
    public function ikutiPerubahan(HrisKaryawan $k, ?string $sebelum, string $timSekarang): ?string
    {
        if ($sebelum === null || ! TimOtomatis::sama($sebelum, $timSekarang)) {
            return null;
        }
        $baru = $this->usulan($k->fresh(['divisi', 'jabatan']) ?? $k);
        if ($baru === null || TimOtomatis::sama($baru, $timSekarang)) {
            return null;
        }

        return $baru;
    }

    /** @param  array<string,mixed>  $u */
    public function tulis(string $uid, array $u, string $tim): void
    {
        $r = $this->account->rosterSaveUserCore(['id' => $uid, 'name' => (string) $u['name'],
            'keterangan' => $tim, 'noHp' => (string) ($u['no_hp'] ?? ''),
            'talentaId' => (string) ($u['talenta_id'] ?? '')]);
        if (! ($r['ok'] ?? false)) {
            throw new HrisError('tim_gagal', 'Tim '.(string) $u['name'].' gagal disimpan: '.($r['error'] ?? '?'), 409);
        }
        $this->users->forgetUser($uid);
    }
}
