<?php

namespace App\Modules\Stock\Services;

use App\Support\Gowa;
use App\Support\GowaGagal;
use Illuminate\Support\Facades\Log;
use stdClass;
use Throwable;

/**
 * Monitor Order › Order (owner, Dec 2026): send one vendor's lines for one
 * arrival date as one WhatsApp message from the Purchasing number, then move
 * them to the archive, as Purchasing did by hand. The n8n "Admin Purchasing"
 * agent watches that number's chats, so it reads the vendor's reply by itself.
 *
 * A vendor must never get the same order twice. The lines are claimed first
 * (`data.kirimWa.status = mengirim`, committed) and the message goes out
 * outside any transaction; then:
 *  - sent        → qty / vendor / pickup date saved, line archived (`terkirim`)
 *  - not sent    → the claim is taken back, the line is as before
 *  - no answer   → `ragu`: still in the queue, a resend needs `paksa`
 * A claim left behind by a crash counts as `ragu` after KLAIM_DETIK.
 */
class StockOrderWa
{
    public const KLAIM_DETIK = 180;

    public const KAFE = 'Laksamana Muda';

    /** Same text as TEMPLATE_GABUNG in office-vue `utils/wa-vendor.ts`. */
    public const TEMPLATE = "Halo {vendor},\nBerikut orderan gabungan resmi dari {cafe}:\n\n*INFO PESANAN*\n- Tgl Kedatangan: {tgl_datang}\n- PIC: {pic}\n\n*RINCIAN BARANG*\n{items_list}\n\nMohon dikonfirmasi ketersediaan barang dan total tagihannya ya. Terima kasih!";

    public function __construct(
        private readonly StockRecords $records,
        private readonly StockSettings $settings,
        private readonly StockLog $log,
    ) {}

    public static function device(): string
    {
        return (string) config('services.gowa.device_purchasing');
    }

    /**
     * `$sudahMasuk`: someone checked the phone and an unsure send did arrive, so
     * the lines are closed as sent without a second message.
     *
     * @param  list<array{nomorOrder:string,qty:float,version:string}>  $items
     * @return array{status:string, id:string, vendor:string, nomor:string, jumlah:int, teks:string, uji:bool}
     *
     * @throws StockConflict invalid | stale | sedang_dikirim | kirim_ragu
     * @throws GowaGagal the message was certainly not sent
     */
    public function kirim(string $vendor, array $items, string $tglJemput, string $oleh, bool $paksa = false, bool $pratinjau = false, bool $sudahMasuk = false): array
    {
        $v = $this->records->catalogFind('vendors', $vendor)['record'] ?? null;
        if (! $v) {
            throw new StockConflict('invalid', "Vendor \"{$vendor}\" tidak ada di Database & Vendor.");
        }
        $nomor = Gowa::nomor((string) ($v['whatsapp'] ?? ''));
        if (! preg_match('/^62\d{8,13}$/', $nomor)) {
            throw new StockConflict('invalid', "Nomor WhatsApp vendor \"{$vendor}\" belum benar. Perbaiki di Database & Vendor.");
        }

        $id = StockSupport::uid('WA');
        $klaim = StockSupport::db()->transaction(fn () => $this->klaim($id, $v, $items, $tglJemput, $oleh, $paksa || $sudahMasuk, $pratinjau, $sudahMasuk));
        $teks = $this->teks($vendor, $klaim);
        $hasil = ['id' => $id, 'vendor' => $vendor, 'nomor' => $nomor, 'jumlah' => count($klaim), 'teks' => $teks, 'uji' => Gowa::modeUji()];
        if ($pratinjau) {
            return ['status' => 'pratinjau'] + $hasil;
        }

        if ($sudahMasuk) {
            $this->tutup($id, $klaim, 'terkirim', '', $vendor, $tglJemput);
            $this->catat($oleh, 'order_wa_masuk', $vendor, $klaim, $id);

            return ['status' => 'terkirim'] + $hasil;
        }

        try {
            $pesan = Gowa::kirimDari(self::device(), $nomor, $teks);
        } catch (GowaGagal $e) {
            $this->tutup($id, $klaim, $e->ragu ? 'ragu' : 'gagal');
            $this->catat($oleh, $e->ragu ? 'order_wa_ragu' : 'order_wa_gagal', $vendor, $klaim, $id);
            if ($e->ragu) {
                return ['status' => 'ragu'] + $hasil;
            }
            throw $e;
        } catch (Throwable $e) {
            $this->tutup($id, $klaim, 'ragu');
            throw $e;
        }
        $this->tutup($id, $klaim, 'terkirim', $pesan, $vendor, $tglJemput);
        $this->catat($oleh, 'order_wa', $vendor, $klaim, $id);

        return ['status' => 'terkirim'] + $hasil;
    }

    /**
     * Lock and check the lines, then mark them as being sent.
     *
     * @return list<array{o:stdClass, kirim:float, total:float, lama:mixed}>
     */
    private function klaim(string $id, array $vendor, array $items, string $tglJemput, string $oleh, bool $paksa, bool $pratinjau, bool $sudahMasuk): array
    {
        // One lock order for everybody, whatever order the caller lists them in.
        $urut = $items;
        usort($urut, fn ($a, $b) => strcmp($a['nomorOrder'], $b['nomorOrder']));
        $per = [];
        foreach ($urut as $it) {
            $cur = $this->records->orderFind($it['nomorOrder'], true);
            $o = $cur['record'] ?? null;
            if (! $o || $o->status !== 'Aktif' || (string) $o->kedatangan !== '' || ! hash_equals($cur['version'], $it['version'])) {
                throw new StockConflict('stale', $o);
            }
            if (StockCk::gudangDariBatch($o->batchName) !== '') {
                throw new StockConflict('invalid', "{$o->item} adalah permintaan gudang sendiri, tidak diorder ke vendor.");
            }
            $lama = $o->kirimWa ?? null;
            $st = (string) ($lama->status ?? '');
            if ($st === 'mengirim' && strtotime((string) ($lama->at ?? '')) > strtotime(StockSupport::now()) - self::KLAIM_DETIK) {
                throw new StockConflict('sedang_dikirim', $o);
            }
            if (in_array($st, ['mengirim', 'ragu'], true) && ! $paksa && ! $pratinjau) {
                throw new StockConflict('kirim_ragu', $o);
            }
            if ($sudahMasuk && ! in_array($st, ['mengirim', 'ragu'], true)) {
                throw new StockConflict('invalid', "{$o->item} belum pernah dikirim ke vendor.");
            }
            if (! empty($vendor['perluJadwalJemput']) && $tglJemput === '' && (string) $o->tglJemput === '' && ! $pratinjau) {
                throw new StockConflict('invalid', "Isi tanggal jemput untuk {$vendor['nama']} dulu.");
            }
            $per[$it['nomorOrder']] = ['o' => $o, 'kirim' => $it['qty'], 'total' => self::sudah($o) + $it['qty'], 'lama' => $lama];
        }
        $baris = array_map(fn ($it) => $per[$it['nomorOrder']], $items);
        if (count(array_unique(array_map(fn ($b) => (string) $b['o']->tglDatang, $baris))) > 1) {
            throw new StockConflict('invalid', 'Satu pesan hanya untuk satu tanggal kedatangan.');
        }
        if (! $pratinjau) {
            foreach ($baris as $b) {
                $this->tulis($b['o']->nomorOrder, ['kirimWa' => ['id' => $id, 'status' => 'mengirim', 'vendor' => $vendor['nama'],
                    'qty' => $b['total'], 'dasar' => $b['total'] - $b['kirim'], 'unit' => $b['o']->unit, 'oleh' => $oleh, 'at' => StockSupport::now()]]);
            }
        }

        return $baris;
    }

    /**
     * What an earlier message already ordered of this line: only when the crew
     * raised the quantity afterwards. A line merely restored from the archive
     * is ordered afresh (another vendor, or a corrected quantity).
     */
    public static function sudah(stdClass $o): float
    {
        $w = $o->kirimWa ?? null;
        if (! is_object($w) || ($w->unit ?? '') !== $o->unit) {
            return 0.0;
        }
        // An unsure send does not count itself, only what was surely ordered before it (`dasar`).
        $q = (float) (($w->status ?? '') === 'terkirim' ? ($w->qty ?? 0) : ($w->dasar ?? 0));

        return $q > 0 && (float) $o->qty > $q ? $q : 0.0;
    }

    /** Close the claim. Only rows that still carry this claim are touched. */
    private function tutup(string $id, array $klaim, string $status, string $pesan = '', string $vendor = '', string $tglJemput = ''): void
    {
        StockSupport::db()->transaction(function () use ($id, $klaim, $status, $pesan, $vendor, $tglJemput) {
            usort($klaim, fn ($a, $b) => strcmp($a['o']->nomorOrder, $b['o']->nomorOrder));
            foreach ($klaim as $b) {
                $o = $this->records->orderFind($b['o']->nomorOrder, true)['record'] ?? null;
                if (! $o || ($o->kirimWa->id ?? '') !== $id) {
                    continue;
                }
                if ($status === 'gagal') {
                    $this->tulis($o->nomorOrder, ['kirimWa' => $b['lama']]);

                    continue;
                }
                $o->kirimWa->status = $status;
                $o->kirimWa->at = StockSupport::now();
                if ($status === 'ragu') {
                    $this->tulis($o->nomorOrder, ['kirimWa' => $o->kirimWa]);

                    continue;
                }
                $o->kirimWa->pesan = $pesan;
                // The crew added to this line while the message was going out: keep
                // the addition, and leave the line in the queue so it gets ordered too.
                $tambah = max(0.0, (float) $o->qty - (float) $b['o']->qty);
                $this->tulis($o->nomorOrder, ['kirimWa' => $o->kirimWa, 'vendor' => $vendor]
                    + ($tglJemput !== '' ? ['tglJemput' => $tglJemput] : []), $b['total'] + $tambah, $tambah > 0 ? 'Aktif' : 'Arsip');
            }
        });
    }

    /** Merge fields into `data` (null removes one), with the qty / status columns kept in step. */
    private function tulis(string $nomor, array $isi, ?float $qty = null, ?string $status = null): void
    {
        $r = StockSupport::db()->selectOne(StockSupport::q('SELECT `qty`,`status`,`data` FROM {orders} WHERE `nomor_order` = ?'), [$nomor]);
        $d = StockSupport::obj($r->data);
        foreach ($isi as $k => $x) {
            if ($x === null) {
                unset($d->$k);
            } else {
                $d->$k = $x;
            }
        }
        $d->qty = $qty ?? (float) $r->qty;
        $d->status = $status ?? $r->status;
        StockSupport::db()->update(StockSupport::q('UPDATE {orders} SET `qty` = ?, `status` = ?, `data` = ? WHERE `nomor_order` = ?'),
            [$d->qty, $d->status, StockSupport::enc($d), $nomor]);
    }

    /** The message, from Database › Format chat (gabungan) or the built-in template. */
    private function teks(string $vendor, array $klaim): string
    {
        $templat = '';
        try {
            $templat = trim(StockSupport::str($this->settings->readV1('purchasing')['record']->templates->gabungan ?? ''));
        } catch (Throwable $e) {
            Log::warning('[stock/vendor-wa] format chat tidak terbaca: '.$e->getMessage());
        }
        $baris = [];
        foreach ($klaim as $i => $b) {
            $note = trim(StockSupport::str($b['o']->note ?? ''));
            $baris[] = ($i + 1).". {$b['o']->item} — ".self::angka($b['kirim']).rtrim(' '.$b['o']->unit)
                .($note !== '' && $note !== '-' ? "\n   Catatan: {$note}" : '');
        }
        $o = $klaim[0]['o'];
        $note = trim(StockSupport::str($o->note ?? ''));
        $nilai = [
            'vendor' => $vendor,
            'cafe' => self::KAFE,
            'no_order' => '-',
            'tgl_datang' => self::tanggal((string) $o->tglDatang),
            'pic' => implode(', ', array_unique(array_filter(array_map(fn ($b) => (string) $b['o']->pic, $klaim)))) ?: '-',
            'jam_datang' => '-',
            'items_list' => implode("\n", $baris),
            'item' => $o->item,
            'qty' => self::angka($klaim[0]['kirim']),
            'unit' => $o->unit,
            'note' => $note !== '' ? $note : '-',
        ];

        // One pass: a value that happens to contain "{pic}" is not filled again.
        return preg_replace_callback('/\{(\w+)\}/', fn ($m) => $nilai[$m[1]] ?? $m[0], $templat !== '' ? $templat : self::TEMPLATE);
    }

    /**
     * Tell the Purchasing group who ordered what: ONE message for every vendor
     * of one press of the button. Built from the stored sends, only the
     * caller's own, and each send is reported once. Answers how many sends
     * were reported (0 = nothing new, or no group set).
     *
     * @param  list<string>  $ids
     *
     * @throws GowaGagal
     */
    public function laporan(array $ids, string $oleh): int
    {
        $grup = (string) config('services.gowa.grup_purchasing');
        if ($grup === '') {
            return 0;
        }
        $kirim = StockSupport::db()->transaction(function () use ($ids, $oleh) {
            $per = [];
            $tanya = implode(',', array_fill(0, count($ids), '?'));
            foreach (StockSupport::rows(StockSupport::db()->select(StockSupport::q('SELECT {*orders} FROM {orders}')
                ." WHERE JSON_VALID(`data`) AND JSON_UNQUOTE(JSON_EXTRACT(`data`, '$.kirimWa.id')) IN ($tanya) ORDER BY `row_index` FOR UPDATE", $ids)) as $r) {
                $o = StockOrders::fromRow($r);
                $w = $o->kirimWa;
                if (($w->oleh ?? '') !== $oleh || ! empty($w->lapor) || ! in_array($w->status, ['terkirim', 'ragu'], true)) {
                    continue;
                }
                $w->lapor = StockSupport::now();
                $this->tulis($o->nomorOrder, ['kirimWa' => $w]);
                $per[$w->id][] = $o;
            }

            return $per;
        });
        if (! $kirim) {
            return 0;
        }
        try {
            Gowa::kirimDari(self::device(), $grup, self::teksLaporan($kirim, $oleh));
        } catch (GowaGagal $e) {
            if (! $e->ragu) {
                StockSupport::db()->transaction(function () use ($kirim) {
                    foreach (array_merge(...array_values($kirim)) as $x) {
                        $o = $this->records->orderFind($x->nomorOrder, true)['record'] ?? null;
                        if ($o && ($o->kirimWa->id ?? '') === $x->kirimWa->id) {
                            unset($o->kirimWa->lapor);
                            $this->tulis($o->nomorOrder, ['kirimWa' => $o->kirimWa]);
                        }
                    }
                });
            }
            throw $e;
        }

        return count($kirim);
    }

    /** @param  array<string, list<stdClass>>  $kirim */
    private static function teksLaporan(array $kirim, string $oleh): string
    {
        $bagian = ['terkirim' => [], 'ragu' => []];
        foreach ($kirim as $rows) {
            $w = $rows[0]->kirimWa;
            $baris = array_map(fn ($o, $i) => ($i + 1).". {$o->item} — "
                .self::angka((float) $o->kirimWa->qty - (float) ($o->kirimWa->dasar ?? 0)).rtrim(' '.$o->unit), $rows, array_keys($rows));
            $bagian[$w->status][] = "*{$w->vendor}*\nDatang ".self::tanggal((string) $rows[0]->tglDatang)."\n".implode("\n", $baris);
        }
        $teks = "*ORDER KE VENDOR*\nDikirim oleh: *{$oleh}*\nWaktu: ".self::tanggal(StockSupport::now('Y-m-d')).' jam '.StockSupport::now('H.i');
        if ($bagian['terkirim']) {
            $teks .= "\n\n".implode("\n\n", $bagian['terkirim']);
        }
        if ($bagian['ragu']) {
            $teks .= "\n\n⚠️ *BELUM PASTI TERKIRIM, mohon cek HP Purchasing:*\n\n".implode("\n\n", $bagian['ragu']);
        }

        return $teks;
    }

    private static function angka(float $q): string
    {
        return str_replace('.', ',', (string) round($q, 3));
    }

    /** "Rabu, 2 Des 2026". */
    private static function tanggal(string $tgl): string
    {
        $t = preg_match('/^\d{4}-\d{2}-\d{2}/', $tgl) ? strtotime(substr($tgl, 0, 10)) : false;
        if ($t === false) {
            return '-';
        }
        $hari = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        $bulan = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

        return $hari[(int) date('w', $t)].', '.date('j', $t).' '.$bulan[(int) date('n', $t) - 1].' '.date('Y', $t);
    }

    private function catat(string $oleh, string $aksi, string $vendor, array $klaim, string $id): void
    {
        $this->log->write([(object) ['modul' => 'purchasing', 'aksi' => $aksi, 'aktor' => $oleh,
            'ringkas' => "WhatsApp ke {$vendor}: ".implode(', ', array_map(fn ($b) => $b['o']->item.' '.self::angka($b['kirim']).' '.$b['o']->unit, $klaim)),
            'data' => ['id' => $id, 'vendor' => $vendor, 'orders' => array_map(fn ($b) => ['nomorOrder' => $b['o']->nomorOrder,
                'diminta' => (float) $b['o']->qty, 'dikirim' => $b['kirim']], $klaim)]]]);
    }
}
