<?php

declare(strict_types=1);

namespace App\Modules\Promo\Services;

use App\Auth\OfficeAccess;
use App\Support\Modules;

/**
 * Who is who inside Promo & Voucher. The Office decides who may open the
 * module; the module decides each person's role and divisions (table
 * promo_anggota). A module admin (or superadmin) is always Manajemen, so
 * someone can set the others up. A holder nobody set up is plain crew.
 */
final class PromoAccess
{
    public const PERAN = ['manajemen', 'marketing', 'spv', 'kasir', 'host', 'finance', 'kru'];

    private const BISA = [
        'buat' => ['manajemen', 'marketing'],
        'setuju' => ['manajemen'],
        'cek' => ['manajemen', 'marketing', 'spv', 'kasir', 'host'],
        'catat' => ['manajemen', 'spv', 'kasir'],
        'batal' => ['manajemen', 'spv', 'finance'],
        'laporan' => ['manajemen', 'marketing', 'spv', 'finance'],
        'bagi' => ['manajemen', 'marketing', 'host'],
        'biaya' => ['manajemen', 'marketing', 'finance'],
        'baca' => ['manajemen', 'marketing', 'spv'],
        'atur' => ['manajemen'],
    ];

    public function __construct(private readonly OfficeAccess $office) {}

    public function nama(string $key): string
    {
        return trim((string) ($this->office->userById($key)['name'] ?? ''));
    }

    /** @return array{key:string,nama:string,peran:string,div:list<string>} */
    public function saya(string $key): array
    {
        $row = Modules::db('promo')->table('promo_anggota')->where('user_key', $key)->first();
        $div = $row ? array_values((array) json_decode((string) $row->divisi, true)) : [];
        $peran = $row->peran ?? 'kru';
        if ($this->office->isModuleAdmin($key, 'promo')) {
            $peran = 'manajemen';
            $div = $div ?: ['manajemen'];
        }

        return ['key' => $key, 'nama' => $this->nama($key), 'peran' => $peran, 'div' => $div];
    }

    public function bolehMarketing(string $key): bool
    {
        return $this->office->hasModule($key, 'marketing');
    }

    public static function bisa(array $saya, string $aksi): bool
    {
        return in_array($saya['peran'], self::BISA[$aksi], true);
    }

    public static function wajib(array $saya, string ...$salahSatu): void
    {
        foreach ($salahSatu as $aksi) {
            if (self::bisa($saya, $aksi)) {
                return;
            }
        }
        throw PromoError::forbidden();
    }

    /** May this person see the program in lists and open it? */
    public static function lihat(array $saya, array $p): bool
    {
        if (in_array($saya['peran'], ['manajemen', 'marketing', 'spv', 'finance'], true)) {
            return true;
        }

        return ! in_array($p['status'], ['draft', 'ajukan'], true) && array_intersect($saya['div'], $p['div']) !== [];
    }
}
