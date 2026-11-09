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
            $latest = HrisPenawaran::query()->where('lamaran_id', $l->id)->orderByDesc('versi')->lockForUpdate()->first();
            $version = $latest ? (int) $latest->versi + 1 : 1;
            HrisPenawaran::query()->where('lamaran_id', $l->id)->where('jawaban', 'MENUNGGU')
                ->update(['jawaban' => 'DIUBAH', 'jawaban_at' => PunchRules::ms()]);
            $p = HrisPenawaran::query()->create([
                'lamaran_id' => $l->id, 'versi' => $version, 'posisi' => trim((string) ($in['posisi'] ?? $low->posisi)),
                'nominal' => (int) $in['nominal'], 'satuan' => strtoupper((string) $in['satuan']),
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

    public function pratinjau(HrisLamaran $l, array $in): array
    {
        $this->validasiTanggal($in['tanggal_mulai'] ?? '');
        $low = HrisLowongan::query()->findOrFail($l->lowongan_id);
        $temporary = new HrisPenawaran(['posisi' => trim((string) ($in['posisi'] ?? $low->posisi)),
            'nominal' => (int) $in['nominal'], 'satuan' => strtoupper((string) $in['satuan']),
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

    public function suratPdf(HrisPenawaran $p): Response
    {
        $p->refresh();
        $l = HrisLamaran::query()->findOrFail($p->lamaran_id);
        $candidate = HrisKandidat::query()->findOrFail($l->kandidat_id);
        $low = HrisLowongan::query()->findOrFail($l->lowongan_id);
        $division = HrisDivisi::query()->where('kode', $low->divisi)->value('nama') ?: (string) $low->divisi;
        $tanggal = $p->tanggal_mulai->format('Y-m-d');
        $jenis = $low->jenis_kerja === 'PEKERJA_HARIAN' ? 'Pekerja Harian' : 'Karyawan';
        $html = view('hris.surat-penawaran', ['nama' => $candidate->nama, 'posisi' => $p->posisi, 'divisi' => $division,
            'jenis' => $jenis, 'gaji' => PesanRekrutmen::gaji((int) $p->nominal, (string) $p->satuan),
            'tanggalMulai' => PesanRekrutmen::tanggal($tanggal), 'catatan' => (string) $p->catatan,
            'tanggalSurat' => PesanRekrutmen::tanggal((new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d'))])->render();
        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $pdf = new Dompdf($options);
        $pdf->setPaper('A4', 'portrait');
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->render();
        $filename = 'surat-penawaran-'.Str::slug((string) $candidate->nama).'.pdf';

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
