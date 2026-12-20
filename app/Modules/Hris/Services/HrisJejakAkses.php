<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisAudit;

/**
 * Who opened or downloaded employee personal data, when, and from which
 * device (Dec 2026, UU PDP). Rows go to the append-only hris_audit with
 * ref_tipe 'data_pribadi'; the data never holds the personal values
 * themselves, only whose record and how many.
 */
final class HrisJejakAkses
{
    public const REF = 'data_pribadi';

    /** Aksi => what the owner reads in the log. */
    public const LABEL = [
        'daftar_karyawan' => 'Membuka daftar karyawan (NIK, alamat, kontak)',
        'profil_karyawan' => 'Membuka profil karyawan',
        'struktur_gaji' => 'Membuka struktur gaji (rekening, NPWP)',
        'struktur_gaji_semua' => 'Membuka struktur gaji semua karyawan',
        'unduh_bank' => 'Mengunduh file transfer bank',
        'unduh_gaji' => 'Mengunduh rekap gaji (Excel)',
    ];

    public function __construct(private readonly HrisAuditService $audit) {}

    /** @param array<string,mixed> $me the caller (OfficeAccess profile) */
    public function catat(array $me, string $aksi, string $tentang = '', array $data = []): void
    {
        $r = request();
        $this->audit->record(
            trim((string) ($me['name'] ?? '')),
            $aksi,
            self::REF,
            $tentang,
            $data + [
                'oleh' => trim((string) ($me['id'] ?? '')),
                'ip' => (string) $r->ip(),
                'perangkat' => mb_substr((string) $r->userAgent(), 0, 160),
            ],
        );
    }

    /**
     * Newest first.
     *
     * @return array{data: array<int,array<string,mixed>>, meta: array<string,int>}
     */
    public function daftar(int $halaman, int $per, string $oleh = ''): array
    {
        $q = HrisAudit::query()->where('ref_tipe', self::REF)
            ->when($oleh !== '', fn ($q) => $q->where('aktor', $oleh));
        $total = (clone $q)->count();
        $baris = $q->orderByDesc('waktu')->forPage($halaman, $per)->get();

        return [
            'data' => $baris->map(fn (HrisAudit $a) => [
                'waktu' => (int) $a->waktu,
                'oleh' => (string) $a->aktor,
                'aksi' => (string) $a->aksi,
                'label' => self::LABEL[(string) $a->aksi] ?? (string) $a->aksi,
                'tentang' => (string) $a->ref_id,
                'tentang_nama' => (string) $a->ref_id === '' ? '' : app(HrisKaryawanService::class)->nama((string) $a->ref_id),
                'jumlah' => isset($a->data['jumlah']) ? (int) $a->data['jumlah'] : null,
                'bulan' => isset($a->data['bulan']) ? (string) $a->data['bulan'] : null,
                'ip' => (string) ($a->data['ip'] ?? ''),
                'perangkat' => (string) ($a->data['perangkat'] ?? ''),
            ])->values()->all(),
            'meta' => ['page' => $halaman, 'per_page' => $per, 'total' => $total],
        ];
    }
}
