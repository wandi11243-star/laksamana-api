<?php

declare(strict_types=1);

namespace App\Modules\Automation\Maps;

use App\Modules\Automation\Support\ReadDb;
use Throwable;

/**
 * Venue plans sourced from the Office master blob (Editor Denah).
 *
 * The Office screen stores custom layouts in `master.layouts`, per-date
 * overrides in `master.layoutOverrides` / `layoutOverrides2` and full
 * per-date maps in `master.layoutTanggal`. This reader replicates the
 * Office resolution (`dayTypeLayoutLt` + `getLayout` in
 * deploy/reservasi/index.html) so the public denah always follows the
 * editor — no more code-copy drift (e.g. phantom table 16).
 *
 * Any failure (no master, bad shape, unreadable DB) falls back to the
 * built-in plans in VenueLayouts, so the denah never renders empty.
 */
final class VenueMaster
{
    /** Floor config mirror of LT_CFG in deploy/reservasi/index.html. */
    private const FLOORS = [
        1 => ['ov' => 'layoutOverrides', 'wd' => 'weekday', 'we' => 'weekend'],
        2 => ['ov' => 'layoutOverrides2', 'wd' => 'lantai2', 'we' => 'lantai2_weekend'],
    ];

    /**
     * Effective plans for a date: ['lt1' => plan, 'lt2' => plan].
     * Each plan is ['name' => string, 'fixed' => list, 'tables' => list].
     */
    public static function plansFor(string $date): array
    {
        $built = VenueLayouts::all();

        try {
            $master = self::readMaster();
        } catch (Throwable) {
            return self::builtinFor($date, $built);
        }

        try {
            return [
                'lt1' => self::planForFloor($master, $built, $date, 1),
                'lt2' => self::planForFloor($master, $built, $date, 2),
            ];
        } catch (Throwable) {
            return self::builtinFor($date, $built);
        }
    }

    /** All table ids (both floors) for a date — for existence checks. */
    public static function tableIds(string $date): array
    {
        $plans = self::plansFor($date);
        $out = [];
        foreach (['lt1', 'lt2'] as $lt) {
            foreach ($plans[$lt]['tables'] ?? [] as $t) {
                $id = is_array($t) ? (string) ($t['id'] ?? '') : '';
                if ($id !== '') {
                    $out[$id] = true;
                }
            }
        }

        return array_keys($out);
    }

    /**
     * Pure resolution (no IO) so tests can cover it with fixture masters.
     *
     * @param  array{layouts?:mixed,layoutTanggal?:mixed,layoutOverrides?:mixed,layoutOverrides2?:mixed}  $master
     */
    public static function resolve(array $master, string $date, array $built): array
    {
        return [
            'lt1' => self::planForFloor($master, $built, $date, 1),
            'lt2' => self::planForFloor($master, $built, $date, 2),
        ];
    }

    // ── internals ──

    /** @return array{lt1:array,lt2:array} */
    private static function builtinFor(string $date, array $built): array
    {
        $weekend = self::isWeekend($date);

        return [
            'lt1' => $built[$weekend ? 'weekend' : 'weekday'],
            'lt2' => $built[$weekend ? 'lantai2_weekend' : 'lantai2'],
        ];
    }

    private static function planForFloor(array $master, array $built, string $date, int $lt): array
    {
        $cfg = self::FLOORS[$lt];
        $tkey = 'tgl:'.$date.':'.$lt;

        $perDate = self::obj($master['layoutTanggal'] ?? null);
        if (isset($perDate[$tkey]) && self::validPlan($perDate[$tkey])) {
            return self::normPlan($perDate[$tkey]);
        }

        $ov = self::obj($master[$cfg['ov']] ?? null);
        $ovKey = $ov[$date] ?? null;
        if (is_string($ovKey) && $ovKey !== '') {
            $p = self::getLayout($master, $built, $ovKey);
            if ($p !== null) {
                return $p;
            }
        }

        $def = $cfg[self::isWeekend($date) ? 'we' : 'wd'];
        $p = self::getLayout($master, $built, $def);

        return $p ?? $built[$def];
    }

    /** Mirror of getLayout(): per-date map > custom edit > built-in. */
    private static function getLayout(array $master, array $built, string $key): ?array
    {
        if (preg_match('/^tgl:\d{4}-\d{2}-\d{2}:[12]$/', $key)) {
            $perDate = self::obj($master['layoutTanggal'] ?? null);
            $p = $perDate[$key] ?? null;

            return self::validPlan($p) ? self::normPlan($p) : null;
        }

        $custom = self::obj($master['layouts'] ?? null);
        if (isset($custom[$key]) && self::validPlan($custom[$key])) {
            return self::normPlan($custom[$key]);
        }

        $p = $built[$key] ?? null;

        return self::validPlan($p) ? self::normPlan($p) : null;
    }

    /** A plan is usable when it carries a table list (fixed objects optional). */
    private static function validPlan(mixed $p): bool
    {
        return is_array($p) && isset($p['tables']) && is_array($p['tables']);
    }

    private static function normPlan(array $p): array
    {
        return [
            'name' => (string) ($p['name'] ?? ''),
            'fixed' => isset($p['fixed']) && is_array($p['fixed']) ? array_values($p['fixed']) : [],
            'tables' => array_values($p['tables']),
        ];
    }

    /**
     * JSON `{}` decodes to `[]` in PHP — treat empty arrays as absent so a
     * fresh master (all sections `[]`) behaves like "no overrides".
     */
    private static function obj(mixed $v): array
    {
        if (! is_array($v) || $v === []) {
            return [];
        }

        return $v;
    }

    private static function isWeekend(string $date): bool
    {
        $dow = (int) (new \DateTimeImmutable($date.'T00:00:00'))->format('w');

        return $dow === 0 || $dow === 5 || $dow === 6;
    }

    /** The master sections a seat picker needs to draw the plan; nothing else leaves. */
    public const PUBLIC_SECTIONS = ['layouts', 'layoutOverrides', 'layoutOverrides2', 'layoutTanggal', 'hariWeekend', 'layoutHari', 'dineEstMin', 'clashLeadMin'];

    /**
     * The plan sections of the master (PUBLIC_SECTIONS only — no perms,
     * prices or closures), for the guest seat picker. Empty when the master
     * cannot be read: the picker then falls back to its built-in plans.
     *
     * @return array<string, mixed>
     */
    public static function publicSections(): array
    {
        try {
            $master = self::readMaster();
        } catch (Throwable) {
            return [];
        }

        return array_intersect_key($master, array_flip(self::PUBLIC_SECTIONS));
    }

    /** Master blob from the reservasi settings row (plain JSON, see ReservasiState::enc). */
    private static function readMaster(): array
    {
        $db = ReadDb::for('reservasi');

        foreach (['reservasi_pengaturan', 'settings'] as $table) {
            try {
                $row = $db->selectOne("SELECT v FROM `{$table}` WHERE k = 'master' LIMIT 1");
            } catch (Throwable) {
                continue;
            }
            if ($row === null || $row === false) {
                continue;
            }
            $v = is_object($row) ? ($row->v ?? null) : null;
            if (! is_string($v) || $v === '') {
                continue;
            }
            $m = json_decode($v, true);
            if (is_array($m) && $m !== []) {
                return $m;
            }
        }

        throw new \RuntimeException('reservasi master not readable');
    }
}
