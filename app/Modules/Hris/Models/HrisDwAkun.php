<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Laravel\Sanctum\HasApiTokens;

/**
 * A Pekerja Harian's HRIS login and the Sanctum principal behind it (#427).
 *
 * Not an Office User: it is never in `users`. HRIS code that keys on a user id
 * (faces, later punches) sees `dw:<dw_id>` (getKey()), which cannot collide
 * with a staff id (`u-…`). The token morph key stays the ULID `id` column
 * (HasApiTokens reads attributes, not getKey()), so do not use fresh()/refresh()
 * on this model: query by `id` instead.
 */
final class HrisDwAkun extends CoreRecord implements AuthenticatableContract
{
    use Authenticatable, HasApiTokens;

    public const PREFIX = 'dw:';

    protected $table = 'hris_dw_akun';

    protected $guarded = [];

    protected $hidden = ['pin_hash'];

    protected function casts(): array
    {
        return parent::casts() + ['aktif' => 'boolean'];
    }

    public static function principalId(string $dwId): string
    {
        return self::PREFIX.$dwId;
    }

    /** The DW id behind a principal id, or null when it is not a DW principal. */
    public static function dwIdDari(string $principalId): ?string
    {
        return str_starts_with($principalId, self::PREFIX) ? substr($principalId, strlen(self::PREFIX)) : null;
    }

    public function getKey(): string
    {
        return self::principalId((string) $this->getAttribute('dw_id'));
    }

    public function getAuthPasswordName(): string
    {
        return 'pin_hash';
    }

    public function getRememberTokenName(): ?string
    {
        return null;
    }
}
