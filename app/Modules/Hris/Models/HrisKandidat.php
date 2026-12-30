<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

final class HrisKandidat extends CoreRecord
{
    protected $table = 'hris_kandidat';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['tag' => 'array', 'hapus_setelah' => 'immutable_date'];
    }

    public function lamaran(): HasMany
    {
        return $this->hasMany(HrisLamaran::class, 'kandidat_id');
    }

    public function getHpAttribute(?string $value): ?string
    {
        return $value ? Crypt::decryptString($value) : null;
    }

    public function setHpAttribute(?string $value): void
    {
        $this->attributes['hp'] = $value === null ? null : Crypt::encryptString($value);
    }

    public function getEmailAttribute(?string $value): ?string
    {
        return $value ? Crypt::decryptString($value) : null;
    }

    public function setEmailAttribute(?string $value): void
    {
        $this->attributes['email'] = $value === null ? null : Crypt::encryptString($value);
    }
}
