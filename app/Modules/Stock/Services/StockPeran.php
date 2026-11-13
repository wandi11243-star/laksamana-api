<?php

namespace App\Modules\Stock\Services;

use App\Support\Legacy\Sesi;
use stdClass;
use Throwable;

/**
 * The caller's own role inside Ordering and Purchasing, and what each screen
 * allows it (0 = Tak terlihat, 1 = Lihat, 2 = Boleh ubah).
 *
 * The old Panels resolved it in the browser (ordering/index.html:1585-1597,
 * 1688-1718; purchasing/index.html:1655-1700): the Office user is matched to
 * the Panel's crew list (by id, then by name, case-insensitive); not listed =
 * `full`; an admin of that Modul = `admin`, who may do everything. The crew
 * lists are admin-only to read, so apps ask here for their own row only.
 * The per-role matrix comes from stock_settings when that table exists,
 * else the old defaults below.
 */
class StockPeran
{
    public const ORDERING_DEFAULT = [
        'order' => ['full' => 2, 'checkin' => 0],
        'ck' => ['full' => 2, 'checkin' => 0],
        'gb' => ['full' => 2, 'checkin' => 1],
        'checkin' => ['full' => 2, 'checkin' => 2],
        'restock' => ['full' => 0, 'checkin' => 0],
        'forecast' => ['full' => 0, 'checkin' => 0],
    ];

    public const PURCHASING_DEFAULT = [
        'dashboard' => ['full' => 2, 'view' => 1],
        'jemput' => ['full' => 2, 'view' => 1],
        'ck' => ['full' => 2, 'view' => 1],
        'overview' => ['full' => 1, 'view' => 1],
        'database' => ['full' => 2, 'view' => 1],
        'users' => ['full' => 0, 'view' => 0],
    ];

    public function __construct(private readonly StockSettings $settings) {}

    /** {ordering: {role, perms}, purchasing: {role, perms}} — only for Modul the caller holds. */
    public function untuk(array $u): array
    {
        $out = [];
        foreach (['ordering' => 'ordering_users', 'purchasing' => 'users'] as $modul => $tabel) {
            if (! Sesi::hasModule($u, $modul)) {
                continue;
            }
            $role = Sesi::isModuleAdmin($u, $modul) ? 'admin' : $this->roleKru($u, $tabel);
            $out[$modul] = ['role' => $role, 'perms' => $this->perms($modul, $role)];
        }

        return $out;
    }

    /**
     * Server-side guard of an Ordering write on one screen (order | ck | gb):
     * true unless the caller's Ordering role may not edit it. Purchasing
     * holders and Modul admins always pass (Purchasing does these writes too),
     * so only a pure Ordering crew member under a narrower role is refused.
     * The old Panel guarded this in the browser only.
     */
    public function bolehUbahOrdering(?array $u, string $page): bool
    {
        if (! $u || ! Sesi::hasModule($u, 'ordering') || Sesi::hasModule($u, 'purchasing') || Sesi::isModuleAdmin($u, 'ordering')) {
            return true;
        }

        return ($this->perms('ordering', $this->roleKru($u, 'ordering_users'))[$page] ?? 0) >= 2;
    }

    /**
     * Server-side guard of a Purchasing write: true unless the caller's
     * Purchasing role (e.g. `view`) may edit none of $pages ('a|b').
     * Purchasing admins pass; so does anyone holding one of $lolos (another
     * Panel that does the same write: HPP saves products, Ordering checks in).
     */
    public function bolehUbahPurchasing(?array $u, string $pages, array $lolos = []): bool
    {
        if (! $u || ! Sesi::hasModule($u, 'purchasing') || Sesi::isModuleAdmin($u, 'purchasing')) {
            return true;
        }
        foreach ($lolos as $m) {
            if ($m !== '' && Sesi::hasModule($u, $m)) {
                return true;
            }
        }
        $perms = $this->perms('purchasing', $this->roleKru($u, 'users'));
        foreach (explode('|', $pages) as $p) {
            if (($perms[$p] ?? 0) >= 2) {
                return true;
            }
        }

        return false;
    }

    /** The screen of an Ordering batch submission, from its batch name. */
    public static function halamanBatch(mixed $batchName): string
    {
        return match (StockCk::gudangDariBatch($batchName)) {
            'ck' => 'ck',
            'bar' => 'gb',
            default => 'order',
        };
    }

    /** resolveOfficeUser(): the crew row by id, then by name; not listed = full. */
    private function roleKru(array $u, string $tabel): string
    {
        $id = (string) ($u['id'] ?? '');
        $nama = StockSupport::lower(trim((string) ($u['name'] ?? '')));
        $byName = null;
        foreach (StockSupport::db()->select(StockSupport::q("SELECT {id} AS `id`,`nama`,`role` FROM {{$tabel}}")) as $r) {
            if ($id !== '' && (string) $r->id === $id) {
                return trim((string) $r->role) ?: 'full';
            }
            if ($byName === null && $nama !== '' && StockSupport::lower(trim((string) $r->nama)) === $nama) {
                $byName = trim((string) $r->role) ?: 'full';
            }
        }

        return $byName ?? 'full';
    }

    /** page => 0|1|2 for that role: admin edits everything; unknown page or role = 0. */
    private function perms(string $modul, string $role): array
    {
        $default = $modul === 'ordering' ? self::ORDERING_DEFAULT : self::PURCHASING_DEFAULT;
        $simpan = $this->simpanan($modul);
        $out = [];
        foreach ($default as $page => $byRole) {
            if ($role === 'admin') {
                $out[$page] = 2;

                continue;
            }
            $src = isset($simpan->{$page}) && $simpan->{$page} instanceof stdClass ? (array) $simpan->{$page} : null;
            // Ordering overlays the saved row on the defaults per role; Purchasing
            // takes the saved row whole (each Panel's own pagePerm/ordPerm).
            $v = $modul === 'ordering'
                ? ($src !== null && array_key_exists($role, $src) ? $src[$role] : ($byRole[$role] ?? 0))
                : ($src !== null ? ($src[$role] ?? 0) : ($byRole[$role] ?? 0));
            $out[$page] = is_numeric($v) ? max(0, min(2, (int) $v)) : 0;
        }

        return $out;
    }

    /** The saved matrix, or an empty object while stock_settings is missing or unreadable. */
    private function simpanan(string $modul): stdClass
    {
        try {
            if (! $this->settings->available()) {
                return new stdClass;
            }
            $p = $this->settings->perms($modul);

            return isset($p->perms) && $p->perms instanceof stdClass ? $p->perms : $p;
        } catch (Throwable) {
            return new stdClass;
        }
    }
}
