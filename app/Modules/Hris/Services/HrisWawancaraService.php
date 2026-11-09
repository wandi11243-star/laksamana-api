<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisKandidat;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisWawancara;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

final class HrisWawancaraService
{
    public function __construct(
        private readonly HrisAuditService $audit,
        private readonly HrisSettingsService $settings,
        private readonly HrisLamaranService $lamaran,
    ) {}

    public function jadwalkan(array $me, HrisLamaran $l, array $in): array
    {
        $this->validasi($in);
        $mulai = $this->mulaiAt($in);
        $pesan = $this->pesan($l, $in, $mulai);
        $w = DB::connection('core')->transaction(function () use ($me, $l, $in, $mulai) {
            $l = HrisLamaran::query()->lockForUpdate()->findOrFail($l->id);
            HrisDivisiService::assertVersion($l->version, $in);
            if (! in_array($l->tahap, ['BARU', 'DISARING', 'INTERVIEW'], true)) {
                throw new HrisError('validation_failed', 'Lamaran ini tidak bisa dijadwalkan.', 422);
            }
            $ada = HrisWawancara::query()->where('lamaran_id', $l->id)->where('status', 'TERJADWAL')->first();
            if ($ada) {
                throw new HrisError('jadwal_sudah_ada', 'Lamaran ini sudah memiliki jadwal.', 409, ['wawancara_id' => $ada->id]);
            }
            $jenisKerja = HrisLowongan::query()->findOrFail($l->lowongan_id)->jenis_kerja;
            $kriteria = array_map(fn ($label) => ['label' => $label, 'skor' => null], (array) $this->settings->get('rekrutmenKriteriaNilai', [])[$jenisKerja] ?? []);
            $w = HrisWawancara::query()->create([
                'lamaran_id' => $l->id, 'jenis' => strtoupper((string) $in['jenis']), 'mulai_at' => $mulai,
                'lokasi' => trim((string) $in['lokasi']), 'yang_dibawa' => trim((string) ($in['yang_dibawa'] ?? '')),
                'status' => 'TERJADWAL', 'wa_dibuka_at' => ! empty($in['buka_wa']) ? PunchRules::ms() : null,
                'kriteria' => $kriteria, 'catatan' => '', 'batal_catatan' => '',
            ]);
            if (in_array($l->tahap, ['BARU', 'DISARING'], true)) {
                $this->lamaran->pindahTahap($me, $l, ['tahap' => 'INTERVIEW', 'berubah' => (int) $l->version]);
            }
            $this->audit->record(trim((string) ($me['name'] ?? '')), 'wawancara_dijadwalkan', 'hris_wawancara', $w->id,
                ['lamaran_id' => $l->id, 'jenis' => $w->jenis, 'mulai_at' => $mulai]);

            return $w->fresh();
        });

        return ['wawancara' => $this->bentuk($w), 'pesan' => $pesan, 'wa_url' => $this->wa($l, $pesan)];
    }

    public function pratinjau(HrisLamaran $l, array $in): array
    {
        $this->validasi($in);
        $pesan = $this->pesan($l, $in, $this->mulaiAt($in));

        return ['pesan' => $pesan, 'wa_url' => $this->wa($l, $pesan)];
    }

    public function ubah(array $me, HrisWawancara $w, array $in): array
    {
        $this->validasiJadwal($in, false);
        [$w, $lama, $baru] = DB::connection('core')->transaction(function () use ($me, $w, $in) {
            $w = HrisWawancara::query()->lockForUpdate()->findOrFail($w->id);
            HrisDivisiService::assertVersion($w->version, $in);
            if ($w->status !== 'TERJADWAL') {
                throw new HrisError('validation_failed', 'Hanya jadwal terjadwal yang bisa diubah.', 422);
            }
            $lama = (int) $w->mulai_at;
            $baru = $this->mulaiAt($in);
            $w->fill(['mulai_at' => $baru, 'lokasi' => trim((string) $in['lokasi']), 'yang_dibawa' => trim((string) ($in['yang_dibawa'] ?? ''))])->save();
            $this->audit->record(trim((string) ($me['name'] ?? '')), 'wawancara_diubah', 'hris_wawancara', $w->id,
                ['mulai_at_lama' => $lama, 'mulai_at_baru' => $baru]);

            return [$w->fresh(), $lama, $baru];
        });
        $l = HrisLamaran::query()->findOrFail($w->lamaran_id);
        $pesan = $this->pesan($l, ['jenis' => $w->jenis, 'tanggal' => $this->tanggal($baru), 'jam' => $this->jam($baru), 'lokasi' => $w->lokasi], $baru, 'ubah_jadwal');

        return ['wawancara' => $this->bentuk($w), 'pesan' => $pesan, 'wa_url' => $this->wa($l, $pesan)];
    }

    public function batal(array $me, HrisWawancara $w, array $in): array
    {
        return DB::connection('core')->transaction(function () use ($me, $w, $in) {
            $w = HrisWawancara::query()->lockForUpdate()->findOrFail($w->id);
            HrisDivisiService::assertVersion($w->version, $in);
            if ($w->status !== 'TERJADWAL') {
                throw new HrisError('validation_failed', 'Hanya jadwal terjadwal yang bisa dibatalkan.', 422);
            }
            $w->fill(['status' => 'DIBATALKAN', 'batal_catatan' => trim((string) ($in['catatan'] ?? ''))])->save();
            $this->audit->record(trim((string) ($me['name'] ?? '')), 'wawancara_dibatalkan', 'hris_wawancara', $w->id);

            return $this->bentuk($w->fresh());
        });
    }

    public function catatHasil(array $me, HrisWawancara $w, array $in): array
    {
        return DB::connection('core')->transaction(function () use ($me, $w, $in) {
            $w = HrisWawancara::query()->lockForUpdate()->findOrFail($w->id);
            HrisDivisiService::assertVersion($w->version, $in);
            if (! in_array($w->status, ['TERJADWAL', 'HADIR'], true)) {
                throw new HrisError('validation_failed', 'Hasil hanya bisa dicatat untuk jadwal terjadwal atau hadir.', 422);
            }
            $data = ['catatan' => trim((string) ($in['catatan'] ?? '')), 'dinilai_oleh' => trim((string) ($me['name'] ?? '')), 'dinilai_at' => PunchRules::ms()];
            if (empty($in['datang'])) {
                $data += ['status' => 'TIDAK_DATANG', 'kriteria' => null, 'kesimpulan' => null];
            } else {
                $snapshot = (array) $w->kriteria;
                $input = (array) ($in['kriteria'] ?? []);
                $byLabel = [];
                foreach ($input as $item) {
                    $label = (string) ($item['label'] ?? '');
                    if (! array_key_exists($label, array_column($snapshot, null, 'label'))) {
                        throw new HrisError('validation_failed', 'Label kriteria tidak dikenal.', 422);
                    }
                    // Scoring is optional: an unrated criterion arrives as null.
                    if (($item['skor'] ?? null) === null) {
                        continue;
                    }
                    if (! is_int($item['skor']) || $item['skor'] < 1 || $item['skor'] > 5) {
                        throw new HrisError('validation_failed', 'Skor harus bilangan 1 sampai 5.', 422);
                    }
                    $byLabel[$label] = $item['skor'];
                }
                foreach ($snapshot as &$item) {
                    $item['skor'] = $byLabel[$item['label']] ?? null;
                }
                unset($item);
                $kesimpulan = $in['kesimpulan'] ?? null;
                if ($kesimpulan !== null && ! in_array($kesimpulan, ['LANJUT', 'PERTIMBANGKAN', 'TIDAK'], true)) {
                    throw new HrisError('validation_failed', 'Kesimpulan tidak dikenal.', 422);
                }
                $data += ['status' => 'HADIR', 'kriteria' => $snapshot, 'kesimpulan' => $kesimpulan];
            }
            $w->fill($data)->save();
            $this->audit->record(trim((string) ($me['name'] ?? '')), 'wawancara_hasil', 'hris_wawancara', $w->id, ['status' => $w->status]);

            return $this->bentuk($w->fresh());
        });
    }

    public function jadwal(string $rentang): array
    {
        if (! in_array($rentang, ['hari_ini', 'minggu_ini'], true)) {
            throw new HrisError('validation_failed', 'Rentang jadwal tidak dikenal.', 422);
        }
        $tz = new DateTimeZone('Asia/Jakarta');
        $today = new DateTimeImmutable('today', $tz);
        $start = $rentang === 'hari_ini' ? $today : $today->modify('monday this week');
        $end = $rentang === 'hari_ini' ? $today->modify('+1 day') : $start->modify('+7 days');
        $lo = (int) $start->setTimezone(new DateTimeZone('UTC'))->format('U') * 1000;
        $hi = (int) $end->setTimezone(new DateTimeZone('UTC'))->format('U') * 1000;

        return HrisWawancara::query()->where('status', 'TERJADWAL')->where('mulai_at', '>=', $lo)->where('mulai_at', '<', $hi)->orderBy('mulai_at')->get()->map(function ($w) {
            $l = HrisLamaran::query()->find($w->lamaran_id);
            $k = $l ? HrisKandidat::query()->find($l->kandidat_id) : null;
            $low = $l ? HrisLowongan::query()->find($l->lowongan_id) : null;

            return ['id' => $w->id, 'lamaran_id' => $w->lamaran_id, 'nama' => $k?->nama, 'posisi' => $low?->posisi, 'jenis' => $w->jenis,
                'mulai_at' => (int) $w->mulai_at, 'lokasi' => $w->lokasi, 'status' => $w->status, 'lewat' => (int) $w->mulai_at < PunchRules::ms()];
        })->all();
    }

    public function bentuk(HrisWawancara $w): array
    {
        return HrisWawancara::bentuk($w);
    }

    private function validasi(array $in): void
    {
        $this->validasiJadwal($in, true);
        if (! in_array(strtoupper((string) ($in['jenis'] ?? '')), ['WAWANCARA', 'COBA_KERJA'], true)) {
            throw new HrisError('validation_failed', 'Jenis jadwal tidak dikenal.', 422);
        }
    }

    private function validasiJadwal(array $in, bool $includeJenis): void
    {
        if (empty($in['tanggal']) || PunchRules::tglValid($in['tanggal']) === '') {
            throw new HrisError('validation_failed', 'Tanggal jadwal tidak valid.', 422);
        }
        if (empty($in['jam']) || PunchRules::jamKeMenit($in['jam']) < 0) {
            throw new HrisError('validation_failed', 'Jam jadwal tidak valid.', 422);
        }
        $lokasi = trim((string) ($in['lokasi'] ?? ''));
        if ($lokasi === '' || mb_strlen($lokasi) > 190 || mb_strlen((string) ($in['yang_dibawa'] ?? '')) > 190) {
            throw new HrisError('validation_failed', 'Lokasi wajib diisi dan data jadwal maksimal 190 karakter.', 422);
        }
        if (mb_strlen((string) ($in['pesan'] ?? '')) > 1000) {
            throw new HrisError('validation_failed', 'Pesan maksimal 1000 karakter.', 422);
        }
    }

    private function mulaiAt(array $in): int
    {
        $date = new DateTimeImmutable($in['tanggal'].' '.$in['jam'], new DateTimeZone('Asia/Jakarta'));

        return (int) $date->setTimezone(new DateTimeZone('UTC'))->format('U') * 1000;
    }

    private function tanggal(int $ms): string
    {
        return gmdate('Y-m-d', (int) floor($ms / 1000) + 7 * 3600);
    }

    private function jam(int $ms): string
    {
        return gmdate('H:i', (int) floor($ms / 1000) + 7 * 3600);
    }

    private function pesan(HrisLamaran $l, array $in, int $ms, ?string $templateKey = null): string
    {
        if ($templateKey === null && array_key_exists('pesan', $in)) {
            return (string) $in['pesan'];
        }
        $k = HrisKandidat::query()->findOrFail($l->kandidat_id);
        $low = HrisLowongan::query()->findOrFail($l->lowongan_id);
        $key = $templateKey ?? (strtoupper((string) $in['jenis']) === 'WAWANCARA' ? 'panggil_wawancara' : 'panggil_coba_kerja');
        $template = (array) $this->settings->get('rekrutmenTemplatePesan', []);
        $dt = PesanRekrutmen::tanggalJam($ms);

        return PesanRekrutmen::render((string) ($template[$key] ?? ''), ['nama' => $k->nama, 'posisi' => $low->posisi, 'hari' => $dt['hari'], 'tanggal' => $dt['tanggal'], 'jam' => $dt['jam'],
            'lokasi' => (string) ($in['lokasi'] ?? ''), 'yang_dibawa' => PesanRekrutmen::yangDibawa((string) ($in['yang_dibawa'] ?? '')), 'jenis' => strtolower(str_replace('_', ' ', (string) ($in['jenis'] ?? '')))]);
    }

    private function wa(HrisLamaran $l, string $pesan): string
    {
        return PesanRekrutmen::waUrl((string) HrisKandidat::query()->findOrFail($l->kandidat_id)->hp, $pesan);
    }
}
