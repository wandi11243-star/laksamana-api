<?php

namespace App\Modules\Stock\Services;

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Jadwal\Services\HeadDirectory;
use App\Support\PushKirim;
use Throwable;

/**
 * Owner, 30 Nov 2026: a new order (Form Order Belanja, Gudang Bar, Central
 * Kitchen) pings the purchasing team's phones — every active user holding the
 * `purchasing` module itself (a superadmin's `*` alone does not count).
 * Owner, Dec 2026: an order still waiting for ACC Head pings that head instead.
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

    /**
     * Owner, Dec 2026: a member's shopping order held for ACC Head pings the
     * head(s) of that division — Purchasing hears nothing yet; it gets the
     * usual "Order baru" once the head approves (putus -> batchOrder -> orderBaru).
     *
     * @param  array<int,string>  $divisi  kitchen / bar / floor
     * @param  array<int,array<string,mixed>>  $orders
     */
    public static function accMenunggu(array $pemohon, array $divisi, string $accId, array $orders): void
    {
        try {
            $heads = self::headUntuk(app(HeadDirectory::class)->map(), $divisi, (string) ($pemohon['id'] ?? ''));
            if (! $heads) {
                return;
            }
            $nama = trim((string) ($pemohon['name'] ?? ''));
            $tgl = trim((string) ($orders[0]['tglDatang'] ?? ''));
            $body = ($nama !== '' ? $nama.': ' : '').count($orders).' barang'.($tgl !== '' && $tgl !== '-' ? ', datang '.$tgl : '')
                .' — buka untuk setujui / tolak';
            $judul = 'Order menunggu ACC · '.implode('/', array_map('ucfirst', $divisi));
            PushKirim::kirim($heads, $judul, $body, '/stock/ordering/acc', 'stock-acc-'.$accId);
        } catch (Throwable) {
            // a notification never breaks an order
        }
    }

    /**
     * The heads of any of these divisions, the requester left out.
     *
     * @param  array<string,array<int,string>>  $peta  HeadDirectory map: userId => [divisi]
     * @param  array<int,string>  $divisi
     * @return array<int,string>
     */
    public static function headUntuk(array $peta, array $divisi, string $kecuali = ''): array
    {
        $divisi = array_map('strtolower', $divisi);
        $out = [];
        foreach ($peta as $uid => $ds) {
            $uid = (string) $uid;
            if ($uid === '' || $uid === $kecuali) {
                continue;
            }
            if (array_intersect(array_map(fn ($d) => strtolower((string) $d), (array) $ds), $divisi)) {
                $out[] = $uid;
            }
        }

        return $out;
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
