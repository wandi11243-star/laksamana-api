<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKaryawanRiwayat;

/** Resolves the authoritative shift Divisi on a work date from HRIS history. */
final class HrisPenempatanTanggal
{
    /** Resolve a date range with bounded reads for roster and importer previews. */
    public function rentang(array $userIds, array $dates): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('strval', $userIds), fn ($id) => ! str_starts_with($id, 'dw:'))));
        if ($userIds === [] || $dates === []) {
            return [];
        }
        $employees = HrisKaryawan::query()->whereIn('user_id', $userIds)->get()->keyBy('user_id');
        $histories = HrisKaryawanRiwayat::query()->whereIn('karyawan_id', $employees->pluck('id'))
            ->where('kolom', 'divisi')->orderBy('berlaku_dari')->orderBy('created_at')->get()->groupBy('karyawan_id');
        $divisions = HrisDivisi::query()->get(['id', 'kode'])->flatMap(fn ($d) => [
            (string) $d->id => (string) $d->kode, (string) $d->kode => (string) $d->kode,
        ])->all();
        $result = [];
        foreach ($employees as $userId => $employee) {
            $history = ($histories[$employee->id] ?? collect())->values();
            $previous = $history->isEmpty() ? null : (string) $history->first()->nilai_lama;
            $complete = $previous !== null;
            foreach ($history as $item) {
                if ((string) $item->nilai_lama !== $previous) {
                    $complete = false;
                    break;
                }
                $previous = (string) $item->nilai_baru;
            }
            $complete = $complete && $previous === (string) $employee->divisi_id;
            foreach ($dates as $date) {
                $date = (string) $date;
                $value = null;
                if ($employee->divisi_id
                    && (! $employee->tanggal_gabung || $employee->tanggal_gabung->format('Y-m-d') <= $date)
                    && (! $employee->tanggal_keluar || $employee->tanggal_keluar->format('Y-m-d') >= $date)
                    && $complete) {
                    $effective = $history->isEmpty() ? (string) $employee->divisi_id : (string) $history->first()->nilai_lama;
                    foreach ($history as $item) {
                        if ($item->berlaku_dari->format('Y-m-d') <= $date) {
                            $effective = (string) $item->nilai_baru;
                        }
                    }
                    $value = $divisions[$effective] ?? null;
                }
                $result[$userId][$date] = ['divisi' => $value, 'riwayat_lengkap' => $complete];
            }
        }

        return $result;
    }

    public function historyComplete(string $userId, string $date): bool
    {
        if (str_starts_with($userId, 'dw:')) {
            return false;
        }
        $employee = HrisKaryawan::query()->where('user_id', $userId)->first();
        if (! $employee || ! $employee->divisi_id) {
            return false;
        }
        if (($employee->tanggal_gabung && $employee->tanggal_gabung->format('Y-m-d') > $date)
            || ($employee->tanggal_keluar && $employee->tanggal_keluar->format('Y-m-d') < $date)) {
            return true;
        }
        $history = HrisKaryawanRiwayat::query()->where('karyawan_id', $employee->id)->where('kolom', 'divisi')->orderBy('berlaku_dari')->get();
        if ($history->isEmpty()) {
            return false;
        }
        $ordered = $history->sortBy(fn ($item) => $item->berlaku_dari->format('Y-m-d').'|'.$item->created_at?->format('Y-m-d H:i:s.u'))->values();
        $previous = (string) $ordered->first()->nilai_lama;
        foreach ($ordered as $item) {
            if ((string) $item->nilai_lama !== $previous) {
                return false;
            }
            $previous = (string) $item->nilai_baru;
        }

        return $previous === (string) $employee->divisi_id;
    }

    public function divisiOn(string $userId, string $date): ?string
    {
        if (str_starts_with($userId, 'dw:')) {
            return null;
        }
        $employee = HrisKaryawan::query()->where('user_id', $userId)->first();
        if (! $employee || ! $employee->divisi_id || ($employee->tanggal_gabung && $employee->tanggal_gabung->format('Y-m-d') > $date)
            || ($employee->tanggal_keluar && $employee->tanggal_keluar->format('Y-m-d') < $date)) {
            return null;
        }
        $history = HrisKaryawanRiwayat::query()->where('karyawan_id', $employee->id)->where('kolom', 'divisi')->orderBy('berlaku_dari')->get();
        if ($history->isEmpty()) {
            return null;
        }
        $ordered = $history->sortBy(fn ($item) => $item->berlaku_dari->format('Y-m-d').'|'.$item->created_at?->format('Y-m-d H:i:s.u'))->values();
        $previous = (string) $ordered->first()->nilai_lama;
        foreach ($ordered as $item) {
            if ((string) $item->nilai_lama !== $previous) {
                return null;
            }
            $previous = (string) $item->nilai_baru;
        }
        if ($previous !== (string) $employee->divisi_id) {
            return null;
        }
        $effective = $ordered->first()->nilai_lama;
        foreach ($ordered as $item) {
            if ($item->berlaku_dari->format('Y-m-d') <= $date) {
                $effective = $item->nilai_baru;
            }
        }
        if ($effective === null) {
            return null;
        }

        return HrisDivisi::query()->where(fn ($query) => $query->whereKey($effective)->orWhere('kode', $effective))->value('kode');
    }
}
