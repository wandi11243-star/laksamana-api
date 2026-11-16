<?php

namespace App\Modules\Stock\Http\V1;

use Illuminate\Http\Request;

/**
 * Opt-in paging for Stock lists, the same contract as `GET /stock/orders`:
 * without `page`/`per_page` a list answers every row (legacy callers); with
 * either one it answers that page plus meta {total, page, per_page}. A page
 * past the end is clamped to the last one so a shrinking list never shows an
 * empty page.
 */
final class StockPage
{
    public const PER_PAGE = 25;

    public const MAX_PER_PAGE = 100;

    public static function wanted(Request $r): bool
    {
        $q = $r->query();

        return array_key_exists('page', $q) || array_key_exists('per_page', $q);
    }

    /** @return array{0:int,1:int} [page, perPage]; invalid values are a 422 (ValidationException). */
    public static function read(Request $r): array
    {
        $v = $r->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ]);

        return [(int) ($v['page'] ?? 1), (int) ($v['per_page'] ?? self::PER_PAGE)];
    }

    /** The last page that has rows (1 for an empty list). */
    public static function clamp(int $page, int $perPage, int $total): int
    {
        return max(1, min($page, (int) ceil($total / $perPage)));
    }

    /**
     * One page of an in-memory list.
     *
     * @return array{rows:array, meta:array{total:int,page:int,per_page:int}}
     */
    public static function slice(array $rows, int $page, int $perPage): array
    {
        $total = count($rows);
        $page = self::clamp($page, $perPage, $total);

        return [
            'rows' => array_slice(array_values($rows), ($page - 1) * $perPage, $perPage),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
        ];
    }

    /** Case-insensitive "does any of these strings contain $q". */
    public static function matches(string $q, array $values): bool
    {
        $q = mb_strtolower($q);
        foreach ($values as $v) {
            if (is_scalar($v) && str_contains(mb_strtolower((string) $v), $q)) {
                return true;
            }
        }

        return false;
    }
}
