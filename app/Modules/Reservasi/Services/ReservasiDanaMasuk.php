<?php

namespace App\Modules\Reservasi\Services;

/**
 * The Dana Masuk (DP) table, one row per TRANSFER, for server-side paging.
 *
 * Paging reservations cannot page this table: a page of 10 bookings holds an
 * unpredictable number of transfers, and the filters work on the transfer. So
 * the window of bookings is flattened, filtered, sorted and summed here, and
 * only the requested page travels to the screen.
 *
 * Twins of laksamana-office-vue app/utils/dp-reservasi.ts (txSemua,
 * saringDanaMasuk, ringkasDanaMasuk) and DanaMasukPanel.vue (the two "Total
 * DP" cards, the fallback-date banner, the demo rows). Change both together.
 *
 * Pure and READ-ONLY: it takes the stored records and writes nothing.
 */
final class ReservasiDanaMasuk
{
    /** The built-in demo guests; their phone is 08(1234500000 + i * 11111). */
    private const DEMO_NAMA = ['Budi Santoso', 'Sarah Wijaya', 'Andre Kurniawan', 'Melati Putri',
        'PT Nusantara Jaya', 'Rian Hidayat', 'Keluarga Tanjung', 'Fitri Amelia'];

    /**
     * @param  array  $reservasi  stored records of the booking-date window, in list order
     * @param  array{from?: ?string, to?: ?string, basis?: ?string, bank?: ?string, status?: ?string, q?: ?string, tab?: ?string}  $f
     * @return array{rows: array, ringkas: array, perReservasi: array, perMasuk: array, cadangan: array, bank: array, belumPindai: int, demo: array}
     *                                                                                                                                               `rows` is every match of the tab, newest transfer first: `{ke, dari, r}`, uncut
     */
    public static function susun(array $reservasi, array $f): array
    {
        $semua = self::transfer($reservasi);
        $basis = ($f['basis'] ?? null) === 'masuk' ? 'masuk' : 'reservasi';

        // Range + bank + scan state + search, before the tab: the summary cards.
        $daftar = self::saring($semua, $f, $basis);
        $tab = $f['tab'] ?? 'perlu';
        $rows = array_values(array_filter($daftar, fn ($x) => self::diTab($x, $tab)));

        // The two Total DP cards use the same filters, one per date basis;
        // rejected money never came in.
        $masuk = fn (array $list) => array_values(array_filter($list, fn ($x) => $x['status'] !== 'rejected'));
        $perRes = $masuk($basis === 'reservasi' ? $daftar : self::saring($semua, $f, 'reservasi'));
        $perMasuk = $masuk($basis === 'masuk' ? $daftar : self::saring($semua, $f, 'masuk'));

        // On the 'masuk' basis, rows whose transfer date is still unread ride on the booking date.
        $cadangan = $basis === 'masuk' ? array_values(array_filter($daftar, fn ($x) => $x['tfTgl'] === '')) : [];

        $bank = array_values(array_unique(array_filter(array_column($semua, 'bank'), fn ($b) => $b !== '')));
        sort($bank, SORT_STRING);

        return [
            'rows' => array_map(fn ($x) => ['ke' => $x['ke'], 'dari' => $x['dari'], 'r' => $x['r']], $rows),
            'ringkas' => self::ringkas($daftar),
            'perReservasi' => ['jumlah' => count($perRes), 'total' => self::jumlah($perRes)],
            'perMasuk' => ['jumlah' => count($perMasuk), 'total' => self::jumlah($perMasuk),
                'tanpaTglTf' => count(array_filter($perMasuk, fn ($x) => $x['tfTgl'] === ''))],
            'cadangan' => ['jumlah' => count($cadangan), 'total' => self::jumlah($cadangan)],
            'bank' => $bank,
            'belumPindai' => count(array_filter($semua, fn ($x) => ! $x['sudahScan'] && $x['buktiGambar'])),
            'demo' => array_values(array_filter($reservasi, fn ($r) => is_array($r) && self::demo($r))),
        ];
    }

    /** "62" + the rest, from any way of writing an Indonesian number. */
    private static function telepon(string $p): string
    {
        $x = (string) preg_replace('/\D/', '', $p);
        if (str_starts_with($x, '0')) {
            return '62'.substr($x, 1);
        }

        return $x === '' || str_starts_with($x, '62') ? $x : '62'.$x;
    }

    private static function demo(array $r): bool
    {
        if (! in_array(trim(self::s($r, 'name')), self::DEMO_NAMA, true)) {
            return false;
        }
        $hp = self::telepon(self::s($r, 'phone'));
        foreach (array_keys(self::DEMO_NAMA) as $i) {
            if ($hp === self::telepon('08'.(1234500000 + $i * 11111))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The instalments of one booking. A flat deposit never lifted into `dps[]`
     * shows as a first instalment (twin of dpsTampilan(); nothing is saved).
     */
    private static function cicilan(array $r): array
    {
        if (isset($r['dps']) && is_array($r['dps']) && $r['dps'] !== []) {
            return array_values($r['dps']);
        }
        $nominal = self::angka($r['dpAmount'] ?? null);
        $bukti = self::s($r, 'dpProofData');
        if (self::s($r, 'dpStatus') !== 'Sudah' || ($nominal <= 0 && $bukti === '')) {
            return [];
        }

        return [['amount' => $nominal, 'method' => self::s($r, 'dpMethod'),
            'proofData' => $bukti, 'proofName' => self::s($r, 'dpProofName')]];
    }

    /** Every transfer with money behind it (an amount or a proof). */
    private static function transfer(array $reservasi): array
    {
        $out = [];
        foreach ($reservasi as $r) {
            if (! is_array($r)) {
                continue;
            }
            $daftar = self::cicilan($r);
            foreach ($daftar as $i => $p) {
                if (! is_array($p)) {
                    continue;
                }
                $diketik = self::angka($p['amount'] ?? null);
                $bukti = self::s($p, 'proofData');
                if ($diketik == 0 && $bukti === '') {
                    continue;
                }
                $diBukti = self::angka($p['tfAmount'] ?? null);
                $tfTgl = self::s($p, 'tfDate');
                $out[] = [
                    'r' => $r, 'ke' => $i + 1, 'dari' => count($daftar),
                    'resTgl' => self::s($r, 'date'),
                    'tfTgl' => $tfTgl,
                    'tanggal' => $tfTgl !== '' ? $tfTgl : self::s($r, 'date'),
                    'jam' => self::s($p, 'tfTime'),
                    'bank' => self::namaBank(self::s($p, 'tfBank'), self::s($p, 'method')),
                    'pengirim' => self::s($p, 'tfName'),
                    'status' => self::s($p, 'tfStatus'),
                    'nominal' => $diBukti > 0 ? $diBukti : $diketik,
                    'adaBukti' => $bukti !== '',
                    'buktiGambar' => self::gambar($bukti, self::s($p, 'proofName')),
                    'sudahScan' => ! empty($p['tfOcrAt']) || $tfTgl !== '' || self::s($p, 'tfTime') !== '',
                    'selisih' => $diBukti > 0 && $diketik > 0 && $diBukti != $diketik,
                ];
            }
        }

        return $out;
    }

    /** The AI agent records its payments as `QR_CODE`; the screens call that "QR Agent". */
    private static function labelBank(string $v): string
    {
        return preg_match('/^qr[_\s]?code$/i', trim($v)) ? 'QR Agent' : $v;
    }

    /** The scanned bank, or the guess from the method ("Transfer BCA" -> "BCA"). */
    private static function namaBank(string $tfBank, string $metode): string
    {
        if ($tfBank !== '') {
            return self::labelBank($tfBank);
        }

        return self::labelBank(trim((string) preg_replace('/^transfer\s+/i', '', $metode)));
    }

    private static function gambar(string $data, string $nama): bool
    {
        if (str_starts_with($data, '@f:')) {
            return ! preg_match('/\.pdf$/i', $nama);
        }

        return str_starts_with($data, 'data:image');
    }

    /** Date range on the chosen basis, bank, scan state and search; newest transfer first. */
    private static function saring(array $semua, array $f, string $basis): array
    {
        $from = (string) ($f['from'] ?? '');
        $to = (string) ($f['to'] ?? '');
        $bank = (string) ($f['bank'] ?? '');
        $status = (string) ($f['status'] ?? '');
        $q = mb_strtolower(trim((string) ($f['q'] ?? '')), 'UTF-8');

        $out = array_values(array_filter($semua, function ($x) use ($from, $to, $bank, $status, $q, $basis) {
            $d = $basis === 'masuk' ? $x['tanggal'] : $x['resTgl'];
            if ($d === '' || ($from !== '' && $d < $from) || ($to !== '' && $d > $to)) {
                return false;
            }
            if (($bank !== '' && $x['bank'] !== $bank)
                || ($status === 'belumScan' && $x['sudahScan'])
                || ($status === 'selisih' && ! $x['selisih'])) {
                return false;
            }

            return $q === ''
                || str_contains(mb_strtolower(self::s($x['r'], 'name'), 'UTF-8'), $q)
                || str_contains(self::s($x['r'], 'phone'), $q)
                || str_contains(mb_strtolower($x['bank'], 'UTF-8'), $q)
                || str_contains(mb_strtolower($x['pengirim'], 'UTF-8'), $q);
        }));
        // usort is stable: equal timestamps keep list order, so pages never swap rows.
        usort($out, fn ($a, $b) => strcmp($b['tanggal'].$b['jam'], $a['tanggal'].$a['jam']));

        return $out;
    }

    private static function diTab(array $x, string $tab): bool
    {
        return match ($tab) {
            'sudah' => $x['status'] === 'verified',
            'tolak' => $x['status'] === 'rejected',
            default => $x['status'] !== 'verified' && $x['status'] !== 'rejected',
        };
    }

    private static function jumlah(array $list): int|float
    {
        return array_sum(array_column($list, 'nominal'));
    }

    private static function ringkas(array $daftar): array
    {
        $pilih = fn (callable $uji) => array_values(array_filter($daftar, $uji));
        $terverifikasi = $pilih(fn ($x) => $x['status'] === 'verified');
        $ditolak = $pilih(fn ($x) => $x['status'] === 'rejected');
        $belum = $pilih(fn ($x) => $x['status'] === '');

        // Per bank over the whole filtered range, rejected included (old recap).
        $perBank = [];
        foreach ($daftar as $x) {
            $b = $x['bank'] !== '' ? $x['bank'] : '(tanpa bank)';
            $perBank[$b] ??= ['bank' => $b, 'n' => 0, 'sum' => 0];
            $perBank[$b]['n']++;
            $perBank[$b]['sum'] += $x['nominal'];
        }
        $perBank = array_values($perBank);
        usort($perBank, fn ($a, $b) => $b['sum'] <=> $a['sum']);

        return [
            'jumlah' => count($daftar),
            'total' => self::jumlah($pilih(fn ($x) => $x['status'] !== 'rejected')),
            'terverifikasi' => self::jumlah($terverifikasi),
            'belum' => self::jumlah($belum),
            'ditolak' => self::jumlah($ditolak),
            'tanpaBukti' => count($pilih(fn ($x) => ! $x['adaBukti'])),
            'belumScan' => count($pilih(fn ($x) => ! $x['sudahScan'] && $x['buktiGambar'])),
            'selisih' => count($pilih(fn ($x) => $x['selisih'])),
            'cicilan' => count($pilih(fn ($x) => $x['dari'] > 1)),
            'perlu' => count($belum),
            'sudah' => count($terverifikasi),
            'tolak' => count($ditolak),
            'perBank' => $perBank,
        ];
    }

    /** JS Number(): anything non-numeric counts as 0; whole values stay integers. */
    private static function angka(mixed $v): int|float
    {
        return is_numeric($v) ? $v + 0 : 0;
    }

    private static function s(array $r, string $k): string
    {
        return isset($r[$k]) && is_scalar($r[$k]) ? (string) $r[$k] : '';
    }
}
