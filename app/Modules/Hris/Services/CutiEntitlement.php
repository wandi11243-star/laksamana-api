<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

/**
 * Annual leave quota (L7). When cutiBulananAktif is on, returns
 * cutiHariPerBulan × 12; otherwise jatahCuti from settings (default 12).
 * Decisions on monthly accrual and carryover are documented in
 * docs/superpowers/plans/2026-11-07-cuti-bulanan.md.
 */
interface CutiEntitlement
{
    /** Annual CUTI quota in days for one user. */
    public function jatahTahunan(string $userId): int;

    /**
     * Batch twin of jatahTahunan().
     *
     * @param  array<int,string>  $userIds
     * @return array<string,int> user id => quota
     */
    public function jatahTahunanBanyak(array $userIds): array;
}
