<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent cast for personal data: plain text in PHP, ciphertext in the
 * database once the column is wide enough (see DataRahasia).
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final class DataRahasiaCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : DataRahasia::buka((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        // Encryption is randomised: re-saving the same value must not make the row dirty
        // (and bump its version), so the stored form is kept when it still opens to this value.
        $asli = $model->getRawOriginal($key);
        if (is_string($asli) && DataRahasia::buka($asli) === (string) $value) {
            return $asli;
        }

        return DataRahasia::kunci($model, $key, (string) $value);
    }
}
