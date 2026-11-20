<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Stock\Services\StockCk;
use App\Modules\Stock\Services\StockSupport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `php artisan stock:perbaiki-satuan-ck` — Central Kitchen / Gudang Bar ledger
 * rows written before their product got a satuanDasar (StockCk::qtyBelumDikonversi).
 * Without `--tulis` it only LISTS what would change and writes nothing; with
 * `--tulis` (after a confirmation) each listed row gets the converted qty and
 * a `data.satuanDiperbaiki` note {dari, ke, unit, at} so the change can be traced.
 *
 * Found on Apple Juice Diamond (Nov 2026): 7 Botol stored as 7 before the
 * master said "1 Botol = 946 ML", read back as 7 ML = 0,01 Botol. Run it on a
 * local copy first (CLAUDE.md §0); production is run by the developer on duty.
 */
final class StockPerbaikiSatuanCkCommand extends Command
{
    protected $signature = 'stock:perbaiki-satuan-ck
        {--tulis : Tulis perbaikannya. Tanpa ini hanya laporan}
        {--item= : Hanya satu barang (nama persis)}';

    protected $description = 'Laporan (dan perbaikan dengan --tulis) mutasi CK / Gudang Bar yang tersimpan sebelum satuan dasarnya diatur';

    public function handle(): int
    {
        $ck = new StockCk;
        $hanya = trim((string) $this->option('item'));
        $temuan = [];
        foreach (['ck', 'bar'] as $gudang) {
            if (StockCk::gudangTakSiap($gudang)) {
                continue;
            }
            $produk = $ck->products($gudang);
            foreach ($ck->movements('', '', null, $gudang) as $m) {
                if ($hanya !== '' && $m['item'] !== $hanya) {
                    continue;
                }
                $p = $produk[$m['item']] ?? null;
                if (! $p) {
                    continue;
                }
                $benar = StockCk::qtyBelumDikonversi((float) $m['qty'], (float) $m['qtyInput'], (string) ($m['unitInput'] ?? ''), (string) $m['packSatuan'], $p);
                if ($benar === null) {
                    continue;
                }
                $temuan[] = [
                    'gudang' => $gudang, 'id' => $m['id'], 'tanggal' => $m['tanggal'], 'item' => $m['item'], 'arah' => $m['arah'],
                    'unit' => (string) ($m['unitInput'] ?: ($m['packSatuan'] ?: $p->packSatuan)),
                    'dari' => (float) $m['qty'], 'ke' => $benar, 'dasar' => $p->satuanDasar,
                ];
            }
        }

        if (! $temuan) {
            $this->info('Tidak ada mutasi yang perlu diperbaiki.');

            return self::SUCCESS;
        }

        $this->table(
            ['Gudang', 'Tanggal', 'Barang', 'Arah', 'Tersimpan', 'Seharusnya', 'id'],
            array_map(fn ($t) => [
                $t['gudang'], $t['tanggal'], $t['item'], $t['arah'],
                $this->angka($t['dari']).' (dibaca '.$t['dasar'].', diketik '.$t['unit'].')',
                $this->angka($t['ke']).' '.$t['dasar'], $t['id'],
            ], $temuan),
        );
        $barang = count(array_unique(array_map(fn ($t) => $t['gudang'].'|'.$t['item'], $temuan)));
        $this->line(count($temuan).' mutasi di '.$barang.' barang.');

        if (! $this->option('tulis')) {
            $this->comment('Hanya laporan — belum ada yang ditulis. Ulangi dengan --tulis untuk memperbaiki.');

            return self::SUCCESS;
        }
        $db = DB::connection()->getConfig('host').'/'.DB::connection()->getDatabaseName();
        if (! $this->confirm('Tulis '.count($temuan).' perbaikan ke database '.$db.'?')) {
            $this->comment('Dibatalkan — tidak ada yang ditulis.');

            return self::SUCCESS;
        }

        $at = date('c');
        StockSupport::db()->transaction(function () use ($temuan, $at): void {
            foreach ($temuan as $t) {
                $r = StockSupport::db()->selectOne(StockSupport::q('SELECT `qty`,`data` FROM {ck_stock} WHERE {id} = ?'), [$t['id']]);
                // Changed since the report was read: skip rather than overwrite.
                if (! $r || abs((float) $r->qty - $t['dari']) > 1e-9) {
                    continue;
                }
                $d = StockSupport::obj($r->data);
                $d->satuanDiperbaiki = ['dari' => $t['dari'], 'ke' => $t['ke'], 'unit' => $t['unit'], 'at' => $at];
                StockSupport::db()->update(
                    StockSupport::q('UPDATE {ck_stock} SET `qty` = ?, `data` = ? WHERE {id} = ?'),
                    [$t['ke'], json_encode($d, JSON_UNESCAPED_UNICODE), $t['id']],
                );
            }
        });
        $this->info(count($temuan).' mutasi diperbaiki.');

        return self::SUCCESS;
    }

    private function angka(float $n): string
    {
        return rtrim(rtrim(number_format($n, 4, ',', '.'), '0'), ',');
    }
}
