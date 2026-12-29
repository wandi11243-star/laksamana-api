<?php

declare(strict_types=1);

namespace App\Modules\Promo\Services;

use Carbon\CarbonImmutable;

/**
 * The promo rules, pure (port of `LMInti` in the owner's Promo & Voucher
 * prototype). The Office has a TypeScript twin for previews
 * (app/utils/promo.ts); what is decided here is what counts.
 *
 * A program is the same array the API sends:
 * {nama, jenis, manfaat{t,n,max,item,beli,dapat,qty,normal}, syarat{min,hari,jam,
 *  kanal,kecuali,ultah,bukti,gabung,member,catatan}, mulai, selesai, kuota{total,hari,
 *  orang}, kodeMode, kodeUmum, mitra, hpp, div, status}.
 *
 * Every time here is WIB. The operating day ends at 04.00.
 */
final class PromoRules
{
    public const TZ = 'Asia/Jakarta';

    public const GANTI_HARI = 4;

    public const HARI = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

    private const HARI3 = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];

    private const BULAN3 = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    public const KANAL = ['dine' => 'Dine-in', 'take' => 'Take away', 'reservasi' => 'Reservasi', 'event' => 'Event'];

    public const JENIS = ['promo', 'ultah', 'hari', 'voucher', 'sponsor', 'partner', 'loyalty'];

    public const MANFAAT = ['persen', 'potong', 'gratis', 'bxgy', 'paket', 'poin'];

    public const DIVISI = ['manajemen', 'marketing', 'kasir', 'host', 'floor', 'bar', 'kitchen', 'event', 'konten', 'finance'];

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TZ);
    }

    /** The operating date a moment belongs to, YYYY-MM-DD. */
    public static function tanggalOps(CarbonImmutable $now): string
    {
        return $now->setTimezone(self::TZ)->subHours(self::GANTI_HARI)->toDateString();
    }

    public static function rp(int|float|null $n): string
    {
        return 'Rp'.number_format((float) ($n ?? 0), 0, ',', '.');
    }

    private static function angka(int|float $n): string
    {
        return number_format((float) $n, 0, ',', '.');
    }

    public static function tanggal(?string $d): string
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $d, $m)) {
            return '—';
        }

        return ((int) $m[3]).' '.self::BULAN3[(int) $m[2] - 1].' '.$m[1];
    }

    private static function jamT(string $s): string
    {
        return str_replace(':', '.', $s);
    }

    /** 0812… / 812… / +62812… → 62812…; '' when there is no digit. */
    public static function hp(mixed $s): string
    {
        $x = preg_replace('/\D/', '', (string) $s) ?? '';
        if ($x === '') {
            return '';
        }
        if ($x[0] === '0') {
            return '62'.substr($x, 1);
        }

        return $x[0] === '8' ? '62'.$x : $x;
    }

    public static function kodeNorm(mixed $s): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $s)) ?? '';
    }

    public static function hariTeks(array $h): string
    {
        if ($h === [] || count($h) === 7) {
            return 'Setiap hari';
        }
        usort($h, fn (int $a, int $b) => ($a ?: 7) <=> ($b ?: 7));
        $k = implode('', $h);
        $rentang = ['12345' => 'Senin–Jumat', '60' => 'Sabtu–Minggu', '560' => 'Jumat–Minggu', '1234' => 'Senin–Kamis'];
        if (isset($rentang[$k])) {
            return $rentang[$k];
        }

        return implode(', ', array_map(fn (int $x) => count($h) > 2 ? self::HARI3[$x] : self::HARI[$x], $h));
    }

    private static function jamRentang(array $p): string
    {
        $jam = $p['syarat']['jam'] ?? null;

        return $jam ? self::jamT($jam[0]).'–'.self::jamT($jam[1]) : 'Sepanjang jam buka';
    }

    /** Status everyone sees. `$sisa` null = no total quota. */
    public static function fase(array $p, ?int $sisa, CarbonImmutable $now): string
    {
        if ($p['status'] !== 'terbit') {
            return $p['status'];
        }
        $t = self::tanggalOps($now);
        if ($t > $p['selesai']) {
            return 'berakhir';
        }
        if ($sisa === 0) {
            return 'habis';
        }

        return $t < $p['mulai'] ? 'jadwal' : 'jalan';
    }

    /** Do today and this hour fit? @return array{ok:bool,m?:string,nanti?:bool} */
    public static function waktu(array $p, CarbonImmutable $now): array
    {
        $now = $now->setTimezone(self::TZ);
        $s = $p['syarat'];
        $t = self::tanggalOps($now);
        $hari = (int) CarbonImmutable::parse($t, self::TZ)->dayOfWeek;
        if ($t < $p['mulai']) {
            return ['ok' => false, 'm' => 'Promo baru mulai '.self::tanggal($p['mulai']).'.'];
        }
        if ($t > $p['selesai']) {
            return ['ok' => false, 'm' => 'Promo sudah berakhir '.self::tanggal($p['selesai']).'.'];
        }
        if (in_array($t, $s['kecuali'] ?? [], true)) {
            return ['ok' => false, 'm' => 'Tanggal ini dikecualikan dari promo.'];
        }
        if (! empty($s['hari']) && ! in_array($hari, $s['hari'], true)) {
            return ['ok' => false, 'm' => 'Hanya berlaku '.self::hariTeks($s['hari']).', sekarang '.self::HARI[$hari].'.'];
        }
        if (! empty($s['jam'])) {
            $menit = fn (string $x) => ((int) substr($x, 0, 2)) * 60 + (int) substr($x, 3, 2);
            $a = $menit($s['jam'][0]);
            $b = $menit($s['jam'][1]);
            if ($b <= $a) {
                $b += 1440;
            }
            $m = $now->hour * 60 + $now->minute + ($now->hour < self::GANTI_HARI ? 1440 : 0);
            if ($m < $a) {
                return ['ok' => false, 'nanti' => true, 'm' => 'Baru berlaku mulai pukul '.self::jamT($s['jam'][0]).'.'];
            }
            if ($m >= $b) {
                return ['ok' => false, 'm' => 'Jam promo sudah lewat ('.self::jamRentang($p).').'];
            }
        }

        return ['ok' => true];
    }

    /** Days from `$t` to the nearest birthday; negative when it has passed. */
    public static function jarakUltah(string $lahir, string $t): ?int
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $lahir, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $hari = CarbonImmutable::parse($t, 'UTC');
        $best = null;
        foreach ([-1, 0, 1] as $y) {
            $tahun = $hari->year + $y;
            // 29 Feb is celebrated on 28 Feb in an ordinary year
            $d = checkdate((int) $m[2], (int) $m[3], $tahun) ? (int) $m[3] : 28;
            $k = (int) round($hari->diffInDays(CarbonImmutable::create($tahun, (int) $m[2], $d, 0, 0, 0, 'UTC'), false));
            if ($best === null || abs($k) < abs($best)) {
                $best = $k;
            }
        }

        return $best;
    }

    /**
     * The cashier's decision.
     *
     * @param  array{now:CarbonImmutable,sub:int,hargaItem:int,hp:string,lahir:string,kanal:string,bukti:bool,bill:string}  $c
     * @param  array{sisa:?int,hariIni:int,pakaiHp:int,member:?string,voucher:?array,billLain:list<array{sama:bool,nama:string,gabung:bool}>}  $f
     *                                                                                                                                             facts read from the database: what is used already, the voucher typed, and the other uses of this bill
     * @return array{ok:bool,tolak:list<array>,kurang:list<array>,cek:list<array>,potong:int,hpp:int,bayar:int}
     */
    public static function cek(array $p, array $c, array $f): array
    {
        $now = $c['now'];
        $s = $p['syarat'];
        $m = $p['manfaat'];
        $q = $p['kuota'];
        $L = [];
        // isi = true: not filled in yet, not a refusal
        $add = function (bool $ok, string $t, bool $isi = false) use (&$L): void {
            $L[] = ['ok' => $ok, 't' => $t, 'isi' => $isi];
        };

        $fase = self::fase($p, $f['sisa'], $now);
        $ditolak = [
            'draft' => 'Program masih draft, belum boleh dipakai.',
            'ajukan' => 'Program masih menunggu persetujuan.',
            'jeda' => 'Program sedang dijeda.',
            'stop' => 'Program sudah dihentikan.',
            'habis' => 'Kuota sudah habis.',
        ];
        if (isset($ditolak[$fase])) {
            $add(false, $ditolak[$fase]);
        } else {
            $w = self::waktu($p, $now);
            $add($w['ok'], $w['ok'] ? 'Periode, hari, dan jam cocok' : $w['m']);
        }

        if ($p['kodeMode'] !== 'unik' && $f['voucher']) {
            $add(false, 'Voucher '.$f['voucher']['kode'].' sudah tidak berlaku.');
        }
        if ($p['kodeMode'] === 'unik') {
            $v = $f['voucher'];
            if (! $v) {
                $add(false, 'Masukkan kode voucher tamu', true);
            } elseif ($v['pid'] !== $p['id']) {
                $add(false, 'Kode voucher bukan untuk promo ini.');
            } elseif ($v['st'] === 'pakai') {
                $pada = $v['w'] ? ' '.self::tanggal($v['w']).' pukul '.self::jamT(substr($v['w'], 11, 5)) : '';
                $add(false, 'Voucher '.$v['kode'].' sudah dipakai'.$pada.'.');
            } elseif ($v['st'] === 'batal') {
                $add(false, 'Voucher '.$v['kode'].' sudah dibatalkan.');
            } else {
                $add(true, 'Voucher '.$v['kode'].' asli dan belum dipakai');
            }
        }

        if ($q['hari']) {
            $n = $f['hariIni'];
            $add($n < $q['hari'], $n < $q['hari'] ? 'Kuota hari ini masih '.($q['hari'] - $n) : 'Kuota hari ini sudah habis ('.$q['hari'].').');
        }

        $sub = $c['sub'];
        $harga = $c['hargaItem'];
        if ($s['min']) {
            if (! $sub) {
                $add(false, 'Isi subtotal, minimum '.self::rp($s['min']), true);
            } else {
                $add($sub >= $s['min'], $sub >= $s['min'] ? 'Minimum belanja terpenuhi' : 'Kurang '.self::rp($s['min'] - $sub).' lagi dari minimum '.self::rp($s['min']).'.');
            }
        } elseif (in_array($m['t'], ['persen', 'potong', 'paket'], true) && ! $sub) {
            $add(false, 'Isi subtotal bill', true);
        }

        if ($m['t'] === 'paket') {
            if (! $harga) {
                $add(false, 'Isi harga normal paket', true);
            } elseif ($harga < $m['n']) {
                $add(false, 'Harga normal lebih murah dari harga promo.');
            } elseif ($sub && $harga > $sub) {
                $add(false, 'Harga normal paket melebihi subtotal.');
            }
        }
        if (in_array($m['t'], ['persen', 'potong'], true) && trim((string) $m['item']) !== '') {
            if (! $harga) {
                $add(false, 'Isi harga '.$m['item'], true);
            } elseif ($sub && $harga > $sub) {
                $add(false, 'Harga item melebihi subtotal.');
            }
        }

        if (! empty($s['kanal'])) {
            $kanal = $c['kanal'];
            if (! isset(self::KANAL[$kanal])) {
                $add(false, 'Pilih jenis pesanan', true);
            } else {
                $ok = in_array($kanal, $s['kanal'], true);
                $add($ok, $ok ? self::KANAL[$kanal].' termasuk' : 'Tidak berlaku untuk '.strtolower(self::KANAL[$kanal]).'.');
            }
        }

        if ($s['ultah'] !== null) {
            $j = $c['lahir'] === '' ? null : self::jarakUltah($c['lahir'], self::tanggalOps($now));
            if ($j === null) {
                $add(false, 'Isi tanggal lahir dari identitas tamu', true);
            } else {
                $ok = abs($j) <= $s['ultah'];
                $teks = $j === 0 ? 'Hari ini ulang tahunnya' : ($j > 0 ? "Ulang tahun {$j} hari lagi" : 'Ulang tahun '.(-$j).' hari lalu');
                $add($ok, $ok ? $teks : 'Di luar masa ulang tahun, selisih '.abs($j).' hari.');
            }
        }

        if (! empty($s['member'])) {
            if (strlen(self::hp($c['hp'])) < 10) {
                $add(false, 'Isi nomor HP tamu untuk cek member', true);
            } else {
                $siapa = $f['member'] ?? null;
                // the name is shown so the counter can match it with the guest, not just the number
                $add($siapa !== null, $siapa !== null ? 'Member '.$siapa.', cocokkan namanya' : 'Khusus member. Nomor HP ini belum terdaftar.');
            }
        }

        if ($q['orang']) {
            if (strlen(self::hp($c['hp'])) < 10) {
                $add(false, 'Isi nomor HP tamu untuk cek jatah', true);
            } else {
                $n = $f['pakaiHp'];
                $add($n < $q['orang'], $n < $q['orang'] ? 'Jatah tamu ini masih ada' : "Tamu ini sudah memakai {$n} kali, batasnya {$q['orang']}.");
            }
        }

        if ($s['bukti'] !== '') {
            $add($c['bukti'], $c['bukti'] ? 'Bukti sudah dicek' : 'Cek '.$s['bukti'], ! $c['bukti']);
        }

        $bill = strtoupper(trim($c['bill']));
        if ($bill === '') {
            $add(false, 'Isi nomor bill', true);
        } elseif ($p['kodeMode'] !== 'unik' && array_filter($f['billLain'], fn (array $x) => $x['sama'])) {
            $add(false, "Promo ini sudah dipakai di bill {$bill}.");
        } else {
            foreach ($f['billLain'] as $lain) {
                if (! $lain['sama'] && (! $lain['gabung'] || ! $s['gabung'])) {
                    $add(false, "Bill ini sudah memakai {$lain['nama']}, tidak bisa digabung.");
                    break;
                }
            }
        }

        $tolak = array_values(array_filter($L, fn (array $x) => ! $x['ok'] && ! $x['isi']));
        $kurang = array_values(array_filter($L, fn (array $x) => ! $x['ok'] && $x['isi']));

        return ['ok' => ! $tolak && ! $kurang, 'tolak' => $tolak, 'kurang' => $kurang, 'cek' => $L, ...self::nilai($p, $sub, $harga)];
    }

    /** @return array{potong:int,hpp:int,bayar:int} */
    public static function nilai(array $p, int $sub, int $hargaItem): array
    {
        $m = $p['manfaat'];
        $khusus = trim((string) $m['item']) !== '' && in_array($m['t'], ['persen', 'potong'], true);
        $dasar = $khusus ? $hargaItem : $sub;
        $potong = 0;
        $hpp = 0;
        switch ($m['t']) {
            case 'persen':
                $potong = (int) floor($dasar * ((int) $m['n']) / 100);
                if ($m['max']) {
                    $potong = min($potong, (int) $m['max']);
                }
                break;
            case 'potong':
                $potong = min((int) $m['n'], $dasar);
                break;
            case 'paket':
                $potong = max(0, $hargaItem - (int) $m['n']);
                break;
            default:
                $hpp = (int) ($p['hpp'] ?? 0);
        }

        return ['potong' => $potong, 'hpp' => $hpp, 'bayar' => max(0, $sub - $potong)];
    }

    /** Cost when the whole quota is used. @return array{per:int,kali:?int,maks:?int} */
    public static function risiko(array $p, array $set): array
    {
        $m = $p['manfaat'];
        $q = $p['kuota'];
        $per = match ($m['t']) {
            'persen' => (int) ($m['max'] ?: round(max($set['rataBill'], (int) ($p['syarat']['min'] ?? 0)) * ((int) $m['n']) / 100)),
            'potong' => (int) $m['n'],
            'paket' => max(0, (int) $m['normal'] - (int) $m['n']),
            default => (int) ($p['hpp'] ?? 0),
        };
        $kali = $q['total'] ?: null;
        if (! $kali && $q['hari'] && $p['mulai'] && $p['selesai'] && $p['selesai'] >= $p['mulai']) {
            $hari = $p['syarat']['hari'] ?? [];
            $d = CarbonImmutable::parse($p['mulai'], 'UTC');
            $n = 0;
            for ($i = 0; $i < 1100 && $d->toDateString() <= $p['selesai']; $i++, $d = $d->addDay()) {
                if (! $hari || in_array($d->dayOfWeek, $hari, true)) {
                    $n++;
                }
            }
            $kali = $q['hari'] * $n;
        }

        return ['per' => $per, 'kali' => $kali, 'maks' => $kali ? $per * $kali : null];
    }

    /** Why Manajemen must approve; empty = may be published right away. @return list<string> */
    public static function perluSetuju(array $p, array $set): array
    {
        $o = [];
        $m = $p['manfaat'];
        $r = self::risiko($p, $set);
        if ($m['t'] === 'persen' && $m['n'] >= $set['batasPersen']) {
            $o[] = "Diskon {$m['n']}%, batasnya di bawah {$set['batasPersen']}%";
        }
        if ($r['maks'] === null) {
            $o[] = 'Tanpa batas kuota, biayanya tidak bisa dihitung';
        } elseif ($r['maks'] > $set['batasBiaya']) {
            $o[] = 'Biaya maksimal '.self::rp($r['maks']).', batasnya '.self::rp($set['batasBiaya']);
        }
        if ($p['jenis'] === 'sponsor' && $set['sponsorSetuju']) {
            $o[] = 'Sponsor membawa nama Laksamana Muda ke luar';
        }

        return $o;
    }

    /**
     * Check before saving or publishing.
     *
     * @param  int  $voucherTerbagi  vouchers already given out or used
     * @param  ?string  $bentrok  the name of another program using the same shared code in this period
     * @return list<array{0:string,1:string}> [field, message]
     */
    public static function periksa(array $p, int $voucherTerbagi = 0, ?string $bentrok = null): array
    {
        $e = [];
        $m = $p['manfaat'];
        $q = $p['kuota'];
        $s = $p['syarat'];
        if (trim((string) $p['nama']) === '') {
            $e[] = ['nama', 'Nama program belum diisi'];
        }
        if (! $p['mulai'] || ! $p['selesai']) {
            $e[] = ['mulai', 'Tanggal mulai dan selesai wajib diisi'];
        } elseif ($p['selesai'] < $p['mulai']) {
            $e[] = ['selesai', 'Tanggal selesai lebih awal dari tanggal mulai'];
        }
        if ($m['t'] === 'persen' && ! ($m['n'] > 0 && $m['n'] <= 100)) {
            $e[] = ['manfaat.n', 'Diskon harus 1 sampai 100 persen'];
        }
        if (in_array($m['t'], ['potong', 'paket', 'poin'], true) && ! ($m['n'] > 0)) {
            $e[] = ['manfaat.n', 'Nilai manfaat belum diisi'];
        }
        if (in_array($m['t'], ['gratis', 'bxgy', 'paket', 'poin'], true) && trim((string) $m['item']) === '') {
            $e[] = ['manfaat.item', 'Nama item atau hadiah belum diisi'];
        }
        if (in_array($m['t'], ['gratis', 'bxgy', 'poin'], true) && ! ($p['hpp'] > 0)) {
            $e[] = ['hpp', 'HPP per item belum diisi, biaya promo tidak bisa dihitung'];
        }
        if ($m['t'] === 'paket' && ! ($m['normal'] > $m['n'])) {
            $e[] = ['manfaat.normal', 'Harga normal harus lebih tinggi dari harga promo'];
        }
        if ($s['jam'] !== null && (! ($s['jam'][0] ?? '') || ! ($s['jam'][1] ?? ''))) {
            $e[] = ['syarat.jam.0', 'Jam mulai dan jam selesai belum lengkap'];
        }
        if (empty($s['hari'])) {
            $e[] = ['hari', 'Pilih minimal satu hari'];
        }
        if (empty($s['kanal'])) {
            $e[] = ['kanal', 'Pilih minimal satu jenis pesanan'];
        }
        if ($p['kodeMode'] === 'unik') {
            if (! ($q['total'] > 0)) {
                $e[] = ['kuota.total', 'Voucher kode unik butuh jumlah kuota'];
            } elseif ($q['total'] > 2000) {
                $e[] = ['kuota.total', 'Maksimal 2.000 voucher per program'];
            } elseif ($q['total'] < $voucherTerbagi) {
                $e[] = ['kuota.total', 'Kuota lebih kecil dari voucher yang sudah dibagikan'];
            }
        }
        if ($p['kodeMode'] !== 'unik' && $voucherTerbagi > 0) {
            $e[] = ['kodeMode', 'Voucher sudah dibagikan, cara kodenya tidak bisa diganti'];
        }
        if ($p['kodeMode'] === 'umum') {
            if (strlen(self::kodeNorm($p['kodeUmum'])) < 3) {
                $e[] = ['kodeUmum', 'Kode promo minimal 3 huruf atau angka'];
            } elseif ($bentrok !== null) {
                $e[] = ['kodeUmum', 'Kode ini sedang dipakai oleh '.$bentrok];
            }
        }
        if (in_array($p['jenis'], ['sponsor', 'partner'], true) && ! $p['mitra']) {
            $e[] = ['mitra', 'Pilih mitra atau komunitasnya'];
        }
        if (empty($p['div'])) {
            $e[] = ['div', 'Pilih minimal satu divisi yang harus tahu'];
        }

        return $e;
    }
}
