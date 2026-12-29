<?php

declare(strict_types=1);

namespace App\Modules\Promo\Services;

use App\Support\Modules;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/** Rows ↔ the program shape the API speaks, plus the counts the rules need. */
final class PromoStore
{
    private const SET_BAWAAN = [
        'batasPersen' => 25, 'batasBiaya' => 2_000_000, 'sponsorSetuju' => true,
        'ingatHari' => 3, 'ingatKuota' => 20, 'rataBill' => 75_000,
    ];

    public function db(): ConnectionInterface
    {
        return Modules::db('promo');
    }

    public static function id(): string
    {
        return strtolower((string) Str::ulid());
    }

    public static function kini(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
    }

    /** A stored UTC instant as WIB wall clock, `2026-12-29T14:05`. */
    public static function wib(?string $utc): string
    {
        return $utc ? CarbonImmutable::parse($utc, 'UTC')->setTimezone(PromoRules::TZ)->format('Y-m-d\TH:i') : '';
    }

    private static function uang(mixed $v): ?int
    {
        return $v === null ? null : (int) $v;
    }

    /** @return array<string,mixed> */
    public function pengaturan(): array
    {
        $r = $this->db()->table('promo_pengaturan')->where('id', 1)->first();

        return $r ? [
            'batasPersen' => (int) $r->batas_persen,
            'batasBiaya' => (int) $r->batas_biaya,
            'sponsorSetuju' => (bool) $r->sponsor_setuju,
            'ingatHari' => (int) $r->ingat_hari,
            'ingatKuota' => (int) $r->ingat_kuota,
            'rataBill' => (int) $r->rata_bill,
        ] : self::SET_BAWAAN;
    }

    private function bentukBaris(object $r, array $imbalan): array
    {
        $json = fn (?string $v) => (array) json_decode((string) $v, true);

        return [
            'id' => $r->id,
            'kode' => $r->nomor,
            'nama' => $r->nama,
            'ringkas' => $r->ringkas,
            'jenis' => $r->jenis,
            'status' => $r->status,
            'versi' => (int) $r->versi_baca,
            'version' => (int) $r->version,
            'ubah' => $r->ubah,
            'manfaat' => [
                't' => $r->manfaat_tipe, 'n' => self::uang($r->manfaat_nilai), 'max' => self::uang($r->manfaat_maks),
                'item' => $r->manfaat_item, 'beli' => (int) $r->beli, 'dapat' => (int) $r->dapat,
                'qty' => (int) $r->qty, 'normal' => self::uang($r->harga_normal),
            ],
            'syarat' => [
                'min' => self::uang($r->min_belanja),
                'hari' => array_values($json($r->hari)),
                'jam' => $r->jam_mulai === null ? null : [$r->jam_mulai, (string) $r->jam_selesai],
                'kanal' => array_values($json($r->kanal)),
                'kecuali' => array_values($json($r->kecuali)),
                'ultah' => $r->ultah_hari === null ? null : (int) $r->ultah_hari,
                'bukti' => $r->bukti,
                'gabung' => (bool) $r->gabung,
                'member' => (bool) $r->khusus_member,
                'catatan' => (string) $r->catatan,
            ],
            'mulai' => (string) $r->mulai,
            'selesai' => (string) $r->selesai,
            'kuota' => [
                'total' => self::uang($r->kuota_total), 'hari' => self::uang($r->kuota_hari), 'orang' => self::uang($r->kuota_orang),
            ],
            'kodeMode' => $r->kode_mode,
            'kodeUmum' => $r->kode_umum,
            'awalan' => $r->awalan,
            'mitra' => (string) $r->mitra_id,
            'event' => ['nama' => $r->event_nama, 'tgl' => (string) $r->event_tgl, 'lokasi' => $r->event_lokasi],
            'balik' => $imbalan,
            'hpp' => self::uang($r->hpp),
            'div' => array_values($json($r->divisi)),
            'instr' => (object) $json($r->instruksi),
            'publik' => (bool) $r->publik,
            'pic' => (string) $r->pic_user,
            'oleh' => (string) $r->created_by_user,
            'dibuat' => self::wib($r->created_at),
            'setuju' => (string) $r->disetujui_user,
            'tolak' => $r->tolak_teks === null ? null : ['oleh' => (string) $r->tolak_user, 't' => $r->tolak_teks],
            'revisi' => $r->revisi === null ? null : $json($r->revisi),
        ];
    }

    /** The form shape as column values (identity, status and history columns excluded). */
    public static function kolom(array $p): array
    {
        $m = $p['manfaat'];
        $s = $p['syarat'];
        $j = fn (mixed $v) => json_encode($v, JSON_UNESCAPED_UNICODE);

        return [
            'nama' => $p['nama'], 'ringkas' => $p['ringkas'], 'jenis' => $p['jenis'],
            'manfaat_tipe' => $m['t'], 'manfaat_nilai' => $m['n'], 'manfaat_maks' => $m['max'], 'manfaat_item' => $m['item'],
            'beli' => $m['beli'], 'dapat' => $m['dapat'], 'qty' => $m['qty'], 'harga_normal' => $m['normal'], 'hpp' => $p['hpp'],
            'mulai' => $p['mulai'] ?: null, 'selesai' => $p['selesai'] ?: null,
            'min_belanja' => $s['min'],
            'jam_mulai' => $s['jam'][0] ?? null, 'jam_selesai' => $s['jam'][1] ?? null,
            'ultah_hari' => $s['ultah'], 'bukti' => $s['bukti'], 'gabung' => $s['gabung'], 'khusus_member' => $s['member'] ?? false, 'catatan' => $s['catatan'],
            'hari' => $j($s['hari']), 'kanal' => $j($s['kanal']), 'kecuali' => $j($s['kecuali']),
            'divisi' => $j($p['div']), 'instruksi' => $j((object) $p['instr']),
            'kuota_total' => $p['kuota']['total'], 'kuota_hari' => $p['kuota']['hari'], 'kuota_orang' => $p['kuota']['orang'],
            'kode_mode' => $p['kodeMode'], 'kode_umum' => $p['kodeUmum'], 'awalan' => $p['awalan'],
            'mitra_id' => $p['mitra'] ?: null,
            'event_nama' => $p['event']['nama'], 'event_tgl' => $p['event']['tgl'] ?: null, 'event_lokasi' => $p['event']['lokasi'],
            'publik' => $p['publik'], 'pic_user' => $p['pic'] ?: null,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function semua(?string $id = null): array
    {
        $rows = $this->db()->table('promo')->when($id, fn ($q) => $q->where('id', $id))->orderBy('nomor')->get();
        $imbalan = [];
        foreach ($this->db()->table('promo_imbalan')->when($id, fn ($q) => $q->where('promo_id', $id))->orderBy('urutan')->get() as $b) {
            $imbalan[$b->promo_id][] = ['id' => $b->id, 't' => $b->teks, 'ok' => (bool) $b->diterima];
        }

        return $rows->map(fn (object $r) => $this->bentukBaris($r, $imbalan[$r->id] ?? []))->all();
    }

    /** @return array<string,mixed> */
    public function cari(string $id): array
    {
        return $this->semua($id)[0] ?? throw PromoError::notFound();
    }

    /**
     * Valid (not cancelled) redemptions per program.
     *
     * @return array<string,array{n:int,hariIni:int,potong:int,hpp:int,omzet:int,orang:int}>
     */
    public function hitung(string $hariOps, ?string $id = null): array
    {
        $rows = $this->db()->table('promo_pemakaian')
            ->whereNull('batal_at')
            ->when($id, fn ($q) => $q->where('promo_id', $id))
            ->groupBy('promo_id')
            ->selectRaw('promo_id, COUNT(*) n, SUM(tanggal_bisnis = ?) hari_ini, SUM(potongan) potong, SUM(hpp) hpp, SUM(subtotal) omzet, COUNT(DISTINCT NULLIF(hp, \'\')) orang', [$hariOps])
            ->get();
        $out = [];
        foreach ($rows as $r) {
            $out[$r->promo_id] = [
                'n' => (int) $r->n, 'hariIni' => (int) $r->hari_ini, 'potong' => (int) $r->potong,
                'hpp' => (int) $r->hpp, 'omzet' => (int) $r->omzet, 'orang' => (int) $r->orang,
            ];
        }

        return $out;
    }

    /** Total quota left; null when the program has no total quota. */
    public function sisa(array $p): ?int
    {
        if (! $p['kuota']['total']) {
            return null;
        }
        $n = $this->db()->table('promo_pemakaian')->where('promo_id', $p['id'])->whereNull('batal_at')->count();

        return max(0, $p['kuota']['total'] - $n);
    }

    /** @return array<string,array{siap:int,bagi:int,pakai:int,batal:int}> */
    public function jumlahVoucher(): array
    {
        $out = [];
        foreach ($this->db()->table('promo_voucher')->groupBy('promo_id', 'status')->selectRaw('promo_id, status, COUNT(*) n')->get() as $r) {
            $out[$r->promo_id] ??= ['siap' => 0, 'bagi' => 0, 'pakai' => 0, 'batal' => 0];
            $out[$r->promo_id][$r->status] = (int) $r->n;
        }

        return $out;
    }

    /**
     * Redemption rows, newest first. `$f` narrows the query.
     *
     * @return list<array<string,mixed>>
     */
    public function pemakaian(callable $f, bool $biaya): array
    {
        $q = $this->db()->table('promo_pemakaian as p')
            ->leftJoin('promo_voucher as v', 'v.id', '=', 'p.voucher_id')
            ->select('p.*', 'v.kode as voucher_kode');
        $f($q);

        return $q->orderByDesc('p.waktu')->orderByDesc('p.id')->get()->map(fn (object $r) => [
            'id' => $r->id,
            'pid' => $r->promo_id,
            'w' => self::wib($r->waktu),
            'ops' => (string) $r->tanggal_bisnis,
            'bill' => $r->bill,
            'kanal' => $r->kanal,
            'nama' => $r->nama,
            'hp' => $r->hp,
            'sub' => (int) $r->subtotal,
            'potong' => (int) $r->potongan,
            'hpp' => $biaya ? (int) $r->hpp : 0,
            'kasir' => $r->kasir_nama,
            'v' => (string) $r->voucher_kode,
            'batal' => $r->batal_at !== null,
            'alasan' => (string) $r->batal_alasan,
        ])->all();
    }

    public function catat(string $promoId, array $saya, string $teks): void
    {
        $this->db()->table('promo_riwayat')->insert([
            'id' => self::id(), 'promo_id' => $promoId, 'user_key' => $saya['key'],
            'user_nama' => $saya['nama'], 'teks' => Str::substr($teks, 0, 500), 'waktu' => self::kini(),
        ]);
    }
}
