<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

/**
 * Opt-in paging for HRIS lists that are built as one array (names come from
 * another database, totals cover every row). Without `page`/`per_page` the
 * endpoint keeps returning the whole list, which pickers and exports use.
 */
final class HrisHalaman
{
    public const PER_BAWAAN = 20;

    public const PER_MAKS = 100;

    public const ATURAN = [
        'page' => ['nullable', 'integer', 'min:1'],
        'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::PER_MAKS],
    ];

    /** @param array<string,mixed> $input validated request data */
    public static function diminta(array $input): bool
    {
        return isset($input['page']) || isset($input['per_page']);
    }

    /**
     * @param  array<int,mixed>  $rows  already filtered and sorted
     * @param  array<string,mixed>  $input
     * @return array{data:array<int,mixed>,meta:array{total:int,page:int,per_page:int}}
     */
    public static function potong(array $rows, array $input): array
    {
        $page = max(1, (int) ($input['page'] ?? 1));
        $per = min(self::PER_MAKS, max(1, (int) ($input['per_page'] ?? self::PER_BAWAAN)));

        return [
            'data' => array_slice($rows, ($page - 1) * $per, $per),
            'meta' => ['total' => count($rows), 'page' => $page, 'per_page' => $per],
        ];
    }
}
