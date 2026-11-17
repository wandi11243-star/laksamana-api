<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

/**
 * Annual leave quota: when cutiBulananAktif is on, cutiHariPerBulan × 12;
 * otherwise jatahCuti from settings (default 12). Same quota for everyone
 * (K1 in docs/superpowers/plans/2026-11-07-cuti-bulanan.md).
 */
final class DefaultCutiEntitlement implements CutiEntitlement
{
    public function __construct(private readonly HrisSettingsService $settings) {}

    public function jatahTahunan(string $userId): int
    {
        if ((bool) $this->settings->get('cutiBulananAktif', false)) {
            $hariPerBulan = (int) $this->settings->get('cutiHariPerBulan', 1);

            return max(0, $hariPerBulan * 12);
        }

        return max(0, (int) $this->settings->get('jatahCuti', 12));
    }

    public function jatahTahunanBanyak(array $userIds): array
    {
        // The quota is the same for everyone: resolve it once.
        $out = [];
        $jatah = null;
        foreach ($userIds as $uid) {
            $out[(string) $uid] = $jatah ??= $this->jatahTahunan((string) $uid);
        }

        return $out;
    }
}
