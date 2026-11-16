<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1\Concerns;

use App\Modules\Hris\Services\HrisError;

/**
 * Who may use /hris/kelola: Pengelola (HR + Pengelola Roster) read and write
 * everything, a Kepala Divisi reads their own Divisi, crew nothing. Shared by
 * the controllers that sit under kelola/karyawan. Needs `$access`
 * (HrisBaseController), `$lingkup` and `$karyawan` on the using class.
 */
trait GerbangKelola
{
    private function pengelola(array $me): bool
    {
        return $this->lingkup->isHr($me) || $this->access->isModuleAdmin(self::s($me['id'] ?? ''), 'jadwal');
    }

    private function kepala(array $me): bool
    {
        $id = self::s($me['id'] ?? '');

        return $this->karyawan->isKepala($id) || $this->lingkup->isHead($me);
    }

    private function assertPengelola(array $me, string $apa): void
    {
        if (! $this->pengelola($me)) {
            throw new HrisError('forbidden', $apa.' hanya untuk HR dan Pengelola Roster.', 403);
        }
    }

    /** @return array<int,string>|null null = everyone (pengelola) */
    private function scopeBaca(array $me): ?array
    {
        if ($this->pengelola($me)) {
            return null;
        }
        if ($this->kepala($me)) {
            return $this->karyawan->anggotaKepala(self::s($me['id']));
        }
        throw new HrisError('forbidden', 'Data karyawan hanya untuk HR dan Kepala Divisi.', 403);
    }

    /** The reader may see this Karyawan (pengelola, or the Kepala of their Divisi). */
    private function assertBisaLihat(array $me, string $userId): void
    {
        $scope = $this->scopeBaca($me);
        if ($scope !== null && ! in_array($userId, $scope, true)) {
            throw new HrisError('forbidden', 'Tidak berhak melihat karyawan ini.', 403);
        }
    }

    private static function by(array $me): string
    {
        return self::s($me['name'] ?? '');
    }
}
