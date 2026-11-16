<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisDelegasi;
use App\Modules\Hris\Models\HrisPengajuan;

/**
 * Whether the Kepala of a Divisi can take the Kepala step right now (F12).
 * Stateless and model-only, so HrisLingkup (Jadwal division codes) and
 * HrisDivisiService (HrisDivisi ids) share one rule.
 *
 * A Divisi has an available Kepala when it has at least one head AND either
 * some head is not on an approved leave covering today, or HR named a wakil
 * whose window covers today. Otherwise HR takes the step, like a Divisi with
 * no head.
 */
final class HrisKetersediaanKepala
{
    /**
     * Approved CUTI/PH/IZIN rows of these users that overlap [$dari, $sampai].
     *
     * @param  array<int,string>  $userIds
     * @return array<int,array{user_id:string,jenis:string,dari:string,sampai:string}>
     */
    public static function cutiDisetujui(array $userIds, string $dari, string $sampai): array
    {
        if ($userIds === []) {
            return [];
        }
        $rows = HrisPengajuan::query()->whereIn('user_id', array_values($userIds))
            ->where('status', HrisPengajuan::DISETUJUI)
            ->whereIn('jenis', ['CUTI', 'PH', 'IZIN'])
            ->where('tgl_mulai', '<=', $sampai)->where('tgl_selesai', '>=', $dari)
            ->orderBy('tgl_mulai')->get(['user_id', 'jenis', 'tgl_mulai', 'tgl_selesai']);

        return $rows->map(fn ($r) => ['user_id' => (string) $r->user_id, 'jenis' => (string) $r->jenis,
            'dari' => $r->tgl_mulai->format('Y-m-d'), 'sampai' => $r->tgl_selesai->format('Y-m-d')])->all();
    }

    /**
     * @param  array<int,string>  $userIds
     * @return array<int,string> the ones on approved leave covering $today
     */
    public static function sedangCuti(array $userIds, string $today): array
    {
        return array_values(array_unique(array_map(
            fn (array $r) => $r['user_id'], self::cutiDisetujui($userIds, $today, $today))));
    }

    /**
     * @param  array<int,string>  $kepalaIds  every head of the Divisi
     * @param  string  $kode  Divisi kode (the key a delegation is stored under)
     */
    public static function tersedia(array $kepalaIds, string $kode, string $today): bool
    {
        if ($kepalaIds === []) {
            return false;
        }
        if (array_diff($kepalaIds, self::sedangCuti($kepalaIds, $today)) !== []) {
            return true;
        }

        return HrisDelegasi::aktif($today)->where('divisi', $kode)->exists();
    }
}
