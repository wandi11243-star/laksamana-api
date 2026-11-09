<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisKandidat;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisPenawaran;
use DateTimeImmutable;
use DateTimeZone;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class HrisPenawaranService
{
    public function __construct(
        private readonly HrisAuditService $audit,
        private readonly HrisSettingsService $settings,
        private readonly HrisLamaranService $lamaran,
    ) {}

    public function buat(array $me, HrisLamaran $l, array $in): array
    {
        $this->validasiTanggal($in['tanggal_mulai'] ?? '');
        $teks = '';
        $wa = '';
        $p = DB::connection('core')->transaction(function () use ($me, $l, $in, &$teks, &$wa) {
            $l = HrisLamaran::query()->lockForUpdate()->findOrFail($l->id);
            HrisDivisiService::assertVersion($l->version, $in);
            if (! in_array($l->tahap, ['BARU', 'DISARING', 'INTERVIEW', 'DITAWARI'], true)) {
                throw new HrisError('validation_failed', 'Lamaran ini tidak bisa ditawari.', 422);
            }
            $low = HrisLowongan::query()->findOrFail($l->lowongan_id);
            $isKaryawan = $low->jenis_kerja === 'KARYAWAN';
            $rincian = $isKaryawan ? ($in['rincian'] ?? SuratPenawaran::rincianBawaan(
                $this->settings->get('rekrutmenSuratPenawaran')
            )) : null;
            if ($isKaryawan) {
                $rincian = $this->validasiRincian($rincian);
            }
            $nominal = (int) ($in['nominal'] ?? 0);
            if ($isKaryawan) {
                foreach ($rincian['komponen_training'] as $komponen) {
                    if (strcasecmp($komponen['nama'], 'Gaji Pokok') === 0 && $komponen['nominal'] > 0) {
                        $nominal = $komponen['nominal'];
                        break;
                    }
                }
            }
            $latest = HrisPenawaran::query()->where('lamaran_id', $l->id)->orderByDesc('versi')->lockForUpdate()->first();
            $version = $latest ? (int) $latest->versi + 1 : 1;
            HrisPenawaran::query()->where('lamaran_id', $l->id)->where('jawaban', 'MENUNGGU')
                ->update(['jawaban' => 'DIUBAH', 'jawaban_at' => PunchRules::ms()]);
            $p = HrisPenawaran::query()->create([
                'lamaran_id' => $l->id, 'versi' => $version, 'posisi' => trim((string) ($in['posisi'] ?? $low->posisi)),
                'nominal' => $nominal, 'satuan' => strtoupper((string) $in['satuan']),
                'rincian' => $rincian,
                'nomor_surat' => $isKaryawan ? $this->nomorSurat($this->settings->get('rekrutmenSuratPenawaran')['kode_surat']) : null,
                'tanggal_mulai' => $in['tanggal_mulai'], 'catatan' => trim((string) ($in['catatan'] ?? '')),
                'jawaban' => 'MENUNGGU', 'jawaban_catatan' => '',
            ]);
            if ($l->tahap !== 'DITAWARI') {
                $l = $this->lamaran->pindahTahap($me, $l, ['tahap' => 'DITAWARI', 'berubah' => (int) $l->version]);
            }
            $pesan = trim((string) ($in['pesan'] ?? ''));
            $teks = $pesan !== '' ? $pesan : $this->pesan($l, $p);
            $k = HrisKandidat::query()->findOrFail($l->kandidat_id);
            $wa = PesanRekrutmen::waUrl((string) $k->hp, $teks);
            $this->audit->record(trim((string) ($me['name'] ?? '')), 'penawaran_dibuat', 'hris_penawaran', $p->id,
                ['lamaran_id' => $l->id, 'versi' => $version]);

            return $p->fresh();
        });

        return ['penawaran' => HrisPenawaran::bentuk($p), 'pesan' => $teks, 'wa_url' => $wa];
    }

    private function nomorSurat(string $kode): string
    {
        $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
        $year = substr($today, 0, 4);
        $count = HrisPenawaran::query()->whereNotNull('nomor_surat')
            ->where('nomor_surat', 'like', '%/'.$year)->lockForUpdate()->count();

        return SuratPenawaran::nomor($count + 1, $kode, $today);
    }

    private function validasiRincian(mixed $rincian): array
    {
        $keys = ['status_pegawai', 'training_bulan', 'waktu_kerja', 'waktu_libur', 'komponen_training',
            'kontrak_bulan', 'waktu_libur_kontrak', 'komponen_kontrak'];
        if (! is_array($rincian) || array_diff($keys, array_keys($rincian)) !== []) {
            throw new HrisError('validation_failed', 'Rincian surat penawaran tidak lengkap.', 422);
        }
        foreach (['status_pegawai', 'waktu_kerja', 'waktu_libur', 'waktu_libur_kontrak'] as $key) {
            if (! is_string($rincian[$key]) || mb_strlen($rincian[$key]) > 1000) {
                throw new HrisError('validation_failed', "Rincian {$key} tidak valid.", 422);
            }
        }
        foreach (['training_bulan', 'kontrak_bulan'] as $key) {
            if (! is_int($rincian[$key]) || $rincian[$key] < 1 || $rincian[$key] > 24) {
                throw new HrisError('validation_failed', "Rincian {$key} harus 1–24.", 422);
            }
        }
        foreach (['komponen_training', 'komponen_kontrak'] as $key) {
            $items = $rincian[$key];
            if (! is_array($items) || count($items) < 1 || count($items) > 20) {
                throw new HrisError('validation_failed', "Rincian {$key} harus berisi 1–20 komponen.", 422);
            }
            foreach ($items as $item) {
                $hasText = is_array($item) && $key === 'komponen_kontrak' && is_string($item['teks'] ?? null);
                if (! is_array($item) || ! is_string($item['nama'] ?? null) || trim($item['nama']) === ''
                    || mb_strlen($item['nama']) > 190 || (isset($item['teks']) && ! is_string($item['teks']) && $item['teks'] !== null)
                    || (! $hasText && (! is_int($item['nominal'] ?? null) || $item['nominal'] < 0))
                    || ($hasText && (array_key_exists('nominal', $item) && $item['nominal'] !== null || mb_strlen($item['teks']) > 190))
                    || ($hasText && ! array_key_exists('nominal', $item))) {
                    throw new HrisError('validation_failed', "Rincian {$key} tidak valid.", 422);
                }
            }
        }

        return $rincian;
    }

    public function pratinjau(HrisLamaran $l, array $in): array
    {
        $this->validasiTanggal($in['tanggal_mulai'] ?? '');
        $low = HrisLowongan::query()->findOrFail($l->lowongan_id);
        $nominal = (int) ($in['nominal'] ?? 0);
        if ($low->jenis_kerja === 'KARYAWAN') {
            $rincian = $this->validasiRincian($in['rincian'] ?? SuratPenawaran::rincianBawaan(
                $this->settings->get('rekrutmenSuratPenawaran')
            ));
            foreach ($rincian['komponen_training'] as $komponen) {
                if (strcasecmp($komponen['nama'], 'Gaji Pokok') === 0 && $komponen['nominal'] > 0) {
                    $nominal = $komponen['nominal'];
                    break;
                }
            }
        }
        $temporary = new HrisPenawaran(['posisi' => trim((string) ($in['posisi'] ?? $low->posisi)),
            'nominal' => $nominal, 'satuan' => strtoupper((string) $in['satuan']),
            'tanggal_mulai' => $in['tanggal_mulai'], 'catatan' => trim((string) ($in['catatan'] ?? ''))]);
        $text = trim((string) ($in['pesan'] ?? '')) ?: $this->pesan($l, $temporary);
        $candidate = HrisKandidat::query()->findOrFail($l->kandidat_id);

        return ['pesan' => $text, 'wa_url' => PesanRekrutmen::waUrl((string) $candidate->hp, $text)];
    }

    public function jawab(array $me, HrisPenawaran $p, array $in): array
    {
        return DB::connection('core')->transaction(function () use ($me, $p, $in) {
            $p = HrisPenawaran::query()->lockForUpdate()->findOrFail($p->id);
            if ($p->jawaban !== 'MENUNGGU') {
                throw new HrisError('validation_failed', 'Penawaran ini sudah dijawab.', 422);
            }
            $l = HrisLamaran::query()->lockForUpdate()->findOrFail($p->lamaran_id);
            HrisDivisiService::assertVersion($p->version, $in);
            $answer = strtoupper((string) $in['jawaban']);
            $note = trim((string) ($in['catatan'] ?? ''));
            $mapping = ['TERIMA' => 'DITERIMA', 'TOLAK' => 'DITOLAK', 'UBAH' => 'DIUBAH'];
            $p->fill(['jawaban' => $mapping[$answer], 'jawaban_catatan' => $note, 'jawaban_at' => PunchRules::ms()])->save();
            if ($answer === 'TERIMA') {
                $this->lamaran->pindahTahap($me, $l, ['tahap' => 'DITERIMA', 'lewat_kuota' => $in['lewat_kuota'] ?? false,
                    'berubah' => (int) $l->version]);
            } elseif ($answer === 'TOLAK') {
                $this->lamaran->pindahTahap($me, $l, ['tahap' => 'MUNDUR', 'catatan' => mb_substr('Menolak penawaran: '.$note, 0, 500),
                    'berubah' => (int) $l->version]);
            }
            $this->audit->record(trim((string) ($me['name'] ?? '')), 'penawaran_dijawab', 'hris_penawaran', $p->id,
                ['lamaran_id' => $l->id, 'jawaban' => $mapping[$answer]]);

            return ['penawaran' => HrisPenawaran::bentuk($p->fresh()), 'tahap' => HrisLamaran::query()->findOrFail($l->id)->tahap];
        });
    }

    /**
     * The offer letter as HTML, exactly what suratPdf renders.
     *
     * @return array{html:string,nama:string}
     */
    public function suratHtml(HrisPenawaran $p): array
    {
        $p->refresh();
        $l = HrisLamaran::query()->findOrFail($p->lamaran_id);
        $candidate = HrisKandidat::query()->findOrFail($l->kandidat_id);
        $low = HrisLowongan::query()->findOrFail($l->lowongan_id);
        if ($low->jenis_kerja === 'PEKERJA_HARIAN') {
            throw new HrisError('validation_failed', 'Pekerja Harian tidak memakai surat penawaran.', 422);
        }
        $division = HrisDivisi::query()->where('kode', $low->divisi)->value('nama') ?: (string) $low->divisi;
        $settings = $this->settings->get('rekrutmenSuratPenawaran');
        $rincian = $p->rincian ?? SuratPenawaran::rincianBawaan($settings, (int) $p->nominal);
        $training = SuratPenawaran::periodeTraining($p->tanggal_mulai->format('Y-m-d'), (int) $rincian['training_bulan']);
        $kontrak = SuratPenawaran::periodeKontrak($training['selesai'], (int) $rincian['kontrak_bulan']);
        $logoPath = resource_path('images/logo-laksamana-surat.jpg');
        $logo = 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents($logoPath));
        $html = view('hris.surat-penawaran', ['settings' => $settings, 'nomor' => $p->nomor_surat, 'nama' => $candidate->nama,
            'posisi' => $p->posisi, 'divisi' => $division, 'rincian' => $rincian, 'training' => $training, 'kontrak' => $kontrak,
            'tanggalSurat' => $p->created_at->timezone('Asia/Jakarta')->translatedFormat('j F Y'), 'logo' => $logo])->render();

        return ['html' => $html, 'nama' => (string) $candidate->nama];
    }

    public function suratPdf(HrisPenawaran $p): Response
    {
        ['html' => $html, 'nama' => $nama] = $this->suratHtml($p);
        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $pdf = new Dompdf($options);
        $pdf->setPaper('A4', 'portrait');
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->render();
        $filename = 'offering-letter-'.Str::slug($nama).'.pdf';

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private']);
    }

    private function pesan(HrisLamaran $l, HrisPenawaran $p): string
    {
        $candidate = HrisKandidat::query()->findOrFail($l->kandidat_id);
        $template = (string) ($this->settings->get('rekrutmenTemplatePesan', [])['penawaran'] ?? '');

        return PesanRekrutmen::render($template, ['nama' => (string) $candidate->nama, 'posisi' => (string) $p->posisi,
            'gaji' => PesanRekrutmen::gaji((int) $p->nominal, (string) $p->satuan), 'tanggal_mulai' => PesanRekrutmen::tanggalDenganHari($p->tanggal_mulai->format('Y-m-d')),
            'catatan' => PesanRekrutmen::catatan((string) $p->catatan)]);
    }

    private function validasiTanggal(string $date): void
    {
        $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)) || $date < $today) {
            throw new HrisError('validation_failed', 'Tanggal mulai harus hari ini atau setelahnya.', 422);
        }
    }
}
