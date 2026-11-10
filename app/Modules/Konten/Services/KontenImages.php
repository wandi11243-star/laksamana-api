<?php

namespace App\Modules\Konten\Services;

use App\Modules\Marketing\Services\DesignRefs;

final class KontenImages
{
    public const STUB = 'dipangkas';

    public static function trimContent(array $rows): array
    {
        return DesignRefs::trimRows($rows);
    }

    public static function trimKols(array $rows): array
    {
        foreach ($rows as $i => $row) {
            if (! is_array($row) || ! is_string($row['rateImage'] ?? null)
                || $row['rateImage'] === '' || ! str_starts_with($row['rateImage'], 'data:')) {
                continue;
            }
            $rows[$i]['rateImage'] = '';
            $rows[$i]['rateImageDipangkas'] = true;
        }

        return $rows;
    }

    public static function restoreContent(array $next, ?array $cur): array
    {
        return DesignRefs::restore($next, $cur);
    }

    public static function restoreKol(array $next, ?array $cur): array
    {
        if (! empty($next['rateImageDipangkas'])) {
            $next['rateImage'] = is_string($cur['rateImage'] ?? null) ? $cur['rateImage'] : '';
        }
        unset($next['rateImageDipangkas']);

        return $next;
    }
}
