<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisGajiStruktur;
use App\Modules\Hris\Models\HrisJabatan;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisPenawaran;
use App\Support\Modules;
use Illuminate\Support\Facades\DB;

final class HrisKonversiService
{
    public function __construct(
        private readonly HrisKaryawanService $karyawan,
        private readonly HrisOnboardingService $onboarding,
        private readonly HrisPayrollStrukturService $payroll,
        private readonly HrisAuditService $audit,
        private readonly AccountRepository $users,
        private readonly DwService $dw,
        private readonly HrisDwAkunService $akunDw,
    ) {}

    public function pratinjau(HrisLamaran $l): array
    {
        if ($l->tahap !== 'DITERIMA') {
            throw new HrisError('belum_diterima', 'Lamaran belum diterima.', 422);
        }
        $l->loadMissing(['kandidat', 'lowongan']);
        $low = $l->lowongan;
        $kandidat = $l->kandidat;
        $d = HrisDivisi::query()->where('kode', $low?->divisi)->first();
        $p = HrisPenawaran::query()->where('lamaran_id', $l->id)->where('jawaban', 'DITERIMA')
            ->orderByDesc('versi')->first();
        $mirip = [];
        foreach ($this->users->allUsers() as $u) {
            if (mb_strtolower(trim((string) ($u['name'] ?? ''))) !== mb_strtolower(trim((string) $kandidat?->nama))) {
                continue;
            }
            $id = (string) ($u['id'] ?? '');
            $mirip[] = ['id' => $id, 'name' => (string) ($u['name'] ?? ''),
                'sudah_karyawan' => HrisKaryawan::withTrashed()->where('user_id', $id)->exists()];
        }
        $posisi = HrisJabatan::query()->where('aktif', true)->orderBy('nama')->get(['id', 'nama'])
            ->map(fn (HrisJabatan $j) => ['id' => $j->id, 'nama' => $j->nama])->all();

        return ['jenis_kerja' => $low?->jenis_kerja, 'nama' => $kandidat?->nama, 'hp' => $kandidat?->hp,
            'email' => $kandidat?->email, 'domisili' => $kandidat?->domisili, 'divisi' => $low?->divisi,
            'divisi_id' => $d?->id, 'divisi_nama' => $d?->nama, 'posisi' => $p?->posisi ?? $low?->posisi,
            'tanggal_mulai' => $p?->tanggal_mulai?->format('Y-m-d'), 'nominal' => $p?->nominal,
            'satuan' => $p?->satuan, 'konversi' => $l->konversi, 'berubah' => (int) $l->version,
            'langkah' => $l->konversi_langkah ?? [], 'akun_mirip' => $mirip, 'jabatan' => $posisi,
            'status_kerja' => HrisKaryawan::STATUS_KERJA, 'dw_mirip' => $this->dwMirip($kandidat?->hp)];
    }

    private function dwMirip(?string $hp): ?array
    {
        $normal = DwService::hpNormal($hp ?? '');
        if ($normal === '') {
            return null;
        }
        $row = Modules::db('dw')->table('dw_pekerja')->where('no_hp', $normal)->first(['id', 'nama', 'status']);

        return $row ? ['id' => (string) $row->id, 'nama' => (string) $row->nama, 'status' => (string) $row->status] : null;
    }

    /**
     * Converts the applicant into a DW and, once the DW exists, gives them a
     * HRIS login (#427). The PIN rides on `akun` only in the call that
     * creates the login; a repeat answers `akun: null` and HRD resets the PIN
     * from the DW profile if it was lost.
     */
    public function jalankanPekerjaHarian(array $me, HrisLamaran $lamaran, array $in): array
    {
        $hasil = $this->konversiPekerjaHarian($me, $lamaran, $in);
        $hasil['akun'] = null;
        if (($hasil['konversi'] ?? '') === 'SELESAI' && ! empty($hasil['dw_pekerja_id'])) {
            try {
                $hasil['akun'] = $this->akunDw->buatBilaBelumAda((string) $hasil['dw_pekerja_id'], (string) ($me['name'] ?? ''));
            } catch (\Throwable $e) {
                report($e);
                $hasil['akun_galat'] = $e instanceof HrisError ? $e->getMessage() : 'Akun belum bisa dibuat. Coba lagi dari profil DW.';
            }
        }

        return $hasil;
    }

    private function konversiPekerjaHarian(array $me, HrisLamaran $lamaran, array $in): array
    {
        $state = DB::connection('core')->transaction(function () use ($lamaran, $in) {
            $l = HrisLamaran::query()->lockForUpdate()->findOrFail($lamaran->id);
            $low = HrisLowongan::query()->findOrFail($l->lowongan_id);
            if ($l->tahap !== 'DITERIMA' || $low->jenis_kerja !== 'PEKERJA_HARIAN') {
                throw new HrisError('konversi_tidak_valid', 'Lamaran ini tidak dapat dikonversi menjadi pekerja harian.', 422);
            }
            if ($l->konversi === 'SELESAI') {
                return ['hasil' => $this->hasil($l)];
            }
            if ($l->konversi === 'BELUM') {
                HrisDivisiService::assertVersion($l->version, $in);
            }
            if ($l->dw_pekerja_id) {
                $l->konversi = 'SELESAI';
                $steps = $l->konversi_langkah ?? [];
                $steps['dw'] = ['status' => 'ok', 'pesan' => 'Memakai data DW yang ada', 'waktu' => now()->toIso8601String()];
                $this->simpan($l, $steps);

                return ['hasil' => $this->hasil($l)];
            }
            $steps = $l->konversi_langkah ?? [];
            if (! empty($steps['dw']['dw_pekerja_id'])) {
                return ['id' => $l->id, 'dw_id' => (string) $steps['dw']['dw_pekerja_id']];
            }
            $l->loadMissing('kandidat');
            $mirip = $this->dwMirip($l->kandidat?->hp);
            if ($mirip && (string) ($in['pakai_dw_id'] ?? '') !== $mirip['id']) {
                throw new HrisError('hp_dw_dipakai', 'Nomor HP ini sudah terdaftar di DW atas nama '.$mirip['nama'].'. Pakai data itu atau minta nomor lain.', 409,
                    ['dw_mirip' => $mirip]);
            }
            if ($mirip) {
                $l->dw_pekerja_id = $mirip['id'];
                $l->konversi = 'SELESAI';
                $steps = $l->konversi_langkah ?? [];
                $steps['dw'] = ['status' => 'ok', 'pesan' => 'Memakai data DW yang ada', 'waktu' => now()->toIso8601String()];
                $this->simpan($l, $steps);
                $this->audit->record((string) ($me['name'] ?? ''), 'lamaran_bergabung', 'hris_lamaran', $l->id,
                    ['dw_pekerja_id' => $mirip['id']]);

                return ['hasil' => $this->hasil($l)];
            }

            return ['id' => $l->id, 'nama' => (string) $l->kandidat->nama, 'hp' => (string) $l->kandidat->hp,
                'domisili' => (string) ($l->kandidat->domisili ?? ''), 'divisi' => (string) $low->divisi,
                'posisi' => (string) $low->posisi, 'steps' => $l->konversi_langkah ?? []];
        });
        if (isset($state['hasil'])) {
            return $state['hasil'];
        }
        $by = (string) ($me['name'] ?? '');
        $dwId = $state['dw_id'] ?? null;
        if ($dwId === null) {
            try {
                $saved = $this->dw->savePekerja(['nama' => $state['nama'], 'hp' => $state['hp'], 'area' => $state['domisili'],
                    'divisi' => $state['divisi'], 'posisi' => $state['posisi'], 'status' => 'AKTIF', 'catatan' => 'Dari rekrutmen HRIS'], $by);
                $dwId = (string) $saved['id'];
            } catch (\Throwable $e) {
                return DB::connection('core')->transaction(function () use ($state, $e) {
                    $l = HrisLamaran::query()->lockForUpdate()->findOrFail($state['id']);
                    $steps = $l->konversi_langkah ?? [];
                    $steps['dw'] = ['status' => 'gagal', 'pesan' => $e->getMessage(), 'waktu' => now()->toIso8601String()];
                    $l->konversi = 'PERLU_DILANJUTKAN';
                    $this->simpan($l, $steps);

                    return $this->hasil($l);
                });
            }
            DB::connection('core')->transaction(function () use ($state, $dwId) {
                $l = HrisLamaran::query()->lockForUpdate()->findOrFail($state['id']);
                $steps = $l->konversi_langkah ?? [];
                $steps['dw'] = ['status' => 'ok', 'pesan' => 'Pekerja DW dibuat; siap ditautkan.',
                    'dw_pekerja_id' => $dwId, 'waktu' => now()->toIso8601String()];
                $this->simpan($l, $steps);
            });
        }

        return DB::connection('core')->transaction(function () use ($state, $dwId, $by) {
            $l = HrisLamaran::query()->lockForUpdate()->findOrFail($state['id']);
            if ($l->dw_pekerja_id) {
                return $this->hasil($l);
            }
            $l->dw_pekerja_id = $dwId;
            $l->konversi = 'SELESAI';
            $steps = $l->konversi_langkah ?? [];
            $steps['dw'] = ['status' => 'ok', 'pesan' => 'Pekerja DW dibuat.', 'dw_pekerja_id' => $dwId, 'waktu' => now()->toIso8601String()];
            $this->simpan($l, $steps);
            $this->audit->record($by, 'lamaran_bergabung', 'hris_lamaran', $l->id, ['dw_pekerja_id' => $dwId]);

            return $this->hasil($l);
        });
    }

    public function jalankanKaryawan(array $me, HrisLamaran $l, array $in): array
    {
        return DB::connection('core')->transaction(function () use ($me, $l, $in) {
            $l = HrisLamaran::query()->lockForUpdate()->findOrFail($l->id);
            $low = HrisLowongan::query()->findOrFail($l->lowongan_id);
            if ($l->tahap !== 'DITERIMA' || $low->jenis_kerja !== 'KARYAWAN') {
                throw new HrisError('konversi_tidak_valid', 'Lamaran ini tidak dapat dikonversi menjadi karyawan.', 422);
            }
            if ($l->konversi === 'SELESAI') {
                return $this->hasil($l);
            }
            if ($l->konversi === 'BELUM') {
                HrisDivisiService::assertVersion($l->version, $in);
            }
            $tanggal = (string) ($in['tanggal_mulai'] ?? HrisPenawaran::query()->where('lamaran_id', $l->id)
                ->where('jawaban', 'DITERIMA')->orderByDesc('versi')->value('tanggal_mulai'));
            $tanggal = substr($tanggal, 0, 10);
            $divisi = HrisDivisi::query()->where('kode', $low->divisi)->first();
            if (! $divisi) {
                throw new HrisError('divisi_tidak_ditemukan', 'Divisi lowongan tidak ditemukan.', 422);
            }
            $by = (string) ($me['name'] ?? '');
            $l->loadMissing('kandidat');
            $steps = $l->konversi_langkah ?? [];
            if (! $l->user_id) {
                $akun = ['divisi_id' => $divisi->id, 'jabatan_id' => $in['jabatan_id'] ?? null,
                    'status_kerja' => $in['status_kerja'] ?? 'PROBATION', 'tanggal_gabung' => $tanggal];
                try {
                    if (! empty($in['pakai_user_id'])) {
                        $created = $this->karyawan->jadikan((string) $in['pakai_user_id'], $akun, $by);
                    } else {
                        $created = $this->karyawan->create(['nama' => $l->kandidat->nama, 'pin' => $in['pin'] ?? '',
                            'no_hp' => $l->kandidat->hp, 'email' => $l->kandidat->email, 'divisi_id' => $divisi->id,
                            'jabatan_id' => $in['jabatan_id'] ?? null, 'status_kerja' => $in['status_kerja'] ?? 'PROBATION',
                            'tanggal_gabung' => $tanggal], $by);
                    }
                } catch (HrisError $e) {
                    if ($e->errorCode === 'name_taken') {
                        throw new HrisError('nama_dipakai', 'Nama ini sudah dipakai akun lain. Pilih akun itu atau ubah nama kandidat.', 409,
                            ['akun_mirip' => $this->pratinjau($l)['akun_mirip']]);
                    }
                    throw $e;
                }
                $l->user_id = (string) ($created['user_id'] ?? $created['id'] ?? '');
                $l->konversi = 'PERLU_DILANJUTKAN';
                $steps['akun_karyawan'] = ['status' => 'ok', 'pesan' => 'User dan Karyawan dibuat.', 'waktu' => now()->toIso8601String()];
                $this->simpan($l, $steps);
            }
            $uid = (string) $l->user_id;
            $penawaran = HrisPenawaran::query()->where('lamaran_id', $l->id)->where('jawaban', 'DITERIMA')
                ->orderByDesc('versi')->first();
            $nominalBulanan = $penawaran?->satuan === 'BULAN' ? (int) $penawaran->nominal : 0;
            $gaji = (int) ($in['gaji_pokok'] ?? $nominalBulanan);
            if (($steps['gaji']['status'] ?? null) !== 'ok') {
                try {
                    if ($gaji > 0 && ! HrisGajiStruktur::query()->where('user_id', $uid)->exists()) {
                        $this->payroll->simpanStruktur($uid, ['pokok' => $gaji], $by);
                        $pesan = 'Struktur gaji dibuat.';
                    } else {
                        $pesan = $gaji > 0 ? 'sudah ada, tidak diubah' : 'Tidak ada gaji bulanan untuk disimpan.';
                    }
                    $steps['gaji'] = ['status' => 'ok', 'pesan' => $pesan, 'waktu' => now()->toIso8601String()];
                } catch (\Throwable $e) {
                    $steps['gaji'] = ['status' => 'gagal', 'pesan' => $e->getMessage(), 'waktu' => now()->toIso8601String()];
                    $l->konversi = 'PERLU_DILANJUTKAN';
                    $this->simpan($l, $steps);

                    return $this->hasil($l);
                }
                $this->simpan($l, $steps);
            }
            if (! $l->onboarding_id) {
                try {
                    $o = $this->onboarding->mulai($me, $uid, $tanggal, (string) $low->divisi);
                    $l->onboarding_id = $o->id;
                    $steps['onboarding'] = ['status' => 'ok', 'pesan' => 'Onboarding dimulai.', 'waktu' => now()->toIso8601String()];
                } catch (\Throwable $e) {
                    $steps['onboarding'] = ['status' => 'gagal', 'pesan' => $e->getMessage(), 'waktu' => now()->toIso8601String()];
                    $l->konversi = 'PERLU_DILANJUTKAN';
                    $this->simpan($l, $steps);

                    return $this->hasil($l);
                }
                $this->simpan($l, $steps);
            }
            $l->konversi = 'SELESAI';
            $this->simpan($l, $steps);
            $this->audit->record($by, 'lamaran_bergabung', 'hris_lamaran', $l->id, ['user_id' => $uid]);

            return $this->hasil($l);
        });
    }

    private function simpan(HrisLamaran $l, array $steps): void
    {
        $l->konversi_langkah = $steps;
        $l->save();
    }

    public function hasil(HrisLamaran $l): array
    {
        return ['konversi' => $l->konversi, 'langkah' => $l->konversi_langkah ?? [], 'user_id' => $l->user_id,
            'onboarding_id' => $l->onboarding_id, 'dw_pekerja_id' => $l->dw_pekerja_id];
    }
}
