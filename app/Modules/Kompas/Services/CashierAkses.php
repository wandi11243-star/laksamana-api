<?php

namespace App\Modules\Kompas\Services;

use App\Support\JsonDoc;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Cashier › Kelola Akses: screens a Cashier admin closed for a crew member.
 * One document {officeUserId: [closed screen keys]}; a person with nothing
 * closed is simply absent. `akses` (Kelola Akses itself) can never be closed
 * through this document: it is admin-only on its own.
 */
class CashierAkses
{
    private const KEY = 'cashier';

    /** Screens a Cashier admin may close (the keys of utils/layar/cashier.ts, minus `akses`). */
    public const HALAMAN = ['report', 'piutang', 'compliment', 'voidb', 'rokok', 'rokokrekap', 'kasir', 'dp', 'bri', 'rokokset'];

    private function db(): ConnectionInterface
    {
        return DB::connection('core');
    }

    public static function version(mixed $doc): string
    {
        return substr(sha1(JsonDoc::encode($doc)), 0, 16);
    }

    /** @return array{value:stdClass,version:string} */
    public function document(): array
    {
        $row = $this->db()->selectOne('SELECT `v` FROM `kompas_akses_halaman` WHERE `k`=?', [self::KEY]);
        $doc = $this->clean($row ? JsonDoc::decode((string) $row->v) : new stdClass);

        return ['value' => $doc, 'version' => self::version($doc)];
    }

    /**
     * Replace the document. Throws CashierAksesConflict when $base is not the stored version.
     *
     * @return array{value:stdClass,version:string}
     */
    public function put(mixed $value, string $base): array
    {
        return $this->db()->transaction(function () use ($value, $base) {
            $this->db()->select('SELECT `k` FROM `kompas_akses_halaman` WHERE `k`=? FOR UPDATE', [self::KEY]);
            $cur = $this->document();
            if (! hash_equals($cur['version'], $base)) {
                throw new CashierAksesConflict($cur);
            }
            $doc = $this->clean($value);
            $this->db()->statement(
                'INSERT INTO `kompas_akses_halaman` (`k`,`v`,`updated_at`,`version`) VALUES (?,?,?,1)
                 ON DUPLICATE KEY UPDATE `v`=VALUES(`v`), `updated_at`=VALUES(`updated_at`), `version`=`version`+1',
                [self::KEY, JsonDoc::encode($doc), (int) round(microtime(true) * 1000)]
            );

            return $this->document();
        });
    }

    /** Keep known screen keys only (in canonical order); drop people with nothing closed. Always an OBJECT. */
    private function clean(mixed $value): stdClass
    {
        $out = new stdClass;
        foreach (JsonDoc::toArray($value) as $uid => $keys) {
            if (! is_array($keys) || (string) $uid === '') {
                continue;
            }
            $tutup = array_values(array_filter(self::HALAMAN, fn ($k) => in_array($k, $keys, true)));
            if ($tutup) {
                $out->{(string) $uid} = $tutup;
            }
        }

        return $out;
    }
}
