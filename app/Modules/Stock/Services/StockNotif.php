<?php

namespace App\Modules\Stock\Services;

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Support\PushKirim;
use Throwable;

/**
 * Owner, 30 Nov 2026: a new order (Form Order Belanja, Gudang Bar, Central
 * Kitchen) pings the purchasing team's phones — every active user holding the
 * `purchasing` module itself (a superadmin's `*` alone does not count).
 */
class StockNotif
{
    private const JENIS = ['order' => 'Order belanja', 'gb' => 'Gudang Bar', 'ck' => 'Central Kitchen'];

    public static function orderBaru(array $hasil, array $orders): void
    {
        try {
            $jumlah = (int) ($hasil['created'] ?? 0) + (int) ($hasil['merged'] ?? 0);
            if ($jumlah < 1) {
                return;
            }
            $o = $orders[0] ?? null;
            $pic = trim(StockSupport::str(is_object($o) ? ($o->pic ?? '') : ''));
            $tgl = trim(StockSupport::str(is_object($o) ? ($o->tglDatang ?? '') : ''));
            $jenis = self::JENIS[StockPeran::halamanBatch($hasil['batchName'] ?? '')];
            $body = ($pic !== '' ? $pic.': ' : '').$jumlah.' barang'.($tgl !== '' && $tgl !== '-' ? ', datang '.$tgl : '')
                .(($hasil['batchName'] ?? '') !== '' ? ' · '.$hasil['batchName'] : '');
            PushKirim::kirim(self::timPurchasing(), 'Order baru · '.$jenis, $body, '/stock/purchasing/dashboard', 'stock-order-'.($hasil['batchId'] ?? ''));
        } catch (Throwable) {
            // a notification never breaks an order
        }
    }

    /** @return array<int,string> */
    private static function timPurchasing(): array
    {
        $akses = app(OfficeAccess::class);
        $out = [];
        foreach (app(AccountRepository::class)->allUsers() as $u) {
            if (isset($u['active']) && ! (int) $u['active']) {
                continue;
            }
            $id = (string) ($u['id'] ?? '');
            if ($id !== '' && in_array('purchasing', $akses->modules($id), true)) {
                $out[] = $id;
            }
        }

        return $out;
    }
}
