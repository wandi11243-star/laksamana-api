<?php

declare(strict_types=1);

namespace App\Modules\Promo\Services;

use App\Modules\Marketing\Services\MarketingSchema;
use App\Support\Modules;

/** What each reader gets: the role decides which programs and which figures. */
final class PromoView
{
    public function __construct(private readonly PromoStore $store, private readonly PromoAccess $access) {}

    private static function tanpaBiaya(array $p): array
    {
        $p['hpp'] = null;
        if ($p['revisi']) {
            $p['revisi']['data']['hpp'] = null;
        }

        return $p;
    }

    /** Everything the module's screens start from. */
    public function state(array $saya): array
    {
        $db = $this->store->db();
        $now = PromoRules::now();
        $ops = PromoRules::tanggalOps($now);
        $biaya = PromoAccess::bisa($saya, 'biaya');
        $omzet = $biaya || PromoAccess::bisa($saya, 'laporan');
        $cek = PromoAccess::bisa($saya, 'cek');
        $hitung = $this->store->hitung($ops);
        $voucher = $this->store->jumlahVoucher();

        $program = [];
        foreach ($this->store->semua() as $p) {
            $lihat = PromoAccess::lihat($saya, $p);
            // the counter needs every published program, whatever the division
            if (! $lihat && ! ($cek && in_array($p['status'], ['terbit', 'jeda', 'stop'], true))) {
                continue;
            }
            $h = $hitung[$p['id']] ?? ['n' => 0, 'hariIni' => 0, 'potong' => 0, 'hpp' => 0, 'omzet' => 0, 'orang' => 0];
            if (! $biaya) {
                $h['potong'] = $h['hpp'] = 0;
                $p = self::tanpaBiaya($p);
            }
            if (! $omzet) {
                $h['omzet'] = 0;
            }
            $program[] = $p + [
                'lihat' => $lihat,
                'hitung' => $h,
                'voucher' => $voucher[$p['id']] ?? ['siap' => 0, 'bagi' => 0, 'pakai' => 0, 'batal' => 0],
            ];
        }

        $anggota = $db->table('promo_anggota')->get()->map(fn (object $r) => [
            'key' => $r->user_key, 'nama' => $this->access->nama($r->user_key), 'jabatan' => $r->jabatan,
            'peran' => $r->peran, 'div' => array_values((array) json_decode((string) $r->divisi, true)),
        ])->filter(fn (array $a) => $a['nama'] !== '')->sortBy('nama', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        $baca = [];
        $semuaBaca = PromoAccess::bisa($saya, 'baca');
        foreach ($db->table('promo_baca')->when(! $semuaBaca, fn ($q) => $q->where('user_key', $saya['key']))->get() as $b) {
            $baca[$b->promo_id.':'.$b->user_key] = ['v' => (int) $b->versi_baca, 'w' => PromoStore::wib($b->waktu)];
        }

        $out = [
            'saya' => $saya,
            'hariOps' => $ops,
            'set' => $this->store->pengaturan(),
            'program' => $program,
            // partner contacts only for those who work with partners
            'mitra' => PromoAccess::bisa($saya, 'baca') || $saya['peran'] === 'finance'
                ? $this->mitra()
                : array_map(fn (array $m) => ['pic' => '', 'hp' => '', 'catatan' => ''] + $m, $this->mitra()),
            'hari' => $db->table('promo_hari_spesial')->orderBy('tanggal')->get()->map(fn (object $r) => [
                'id' => $r->id, 'n' => $r->nama,
                't' => $r->tahunan ? substr((string) $r->tanggal, 5) : (string) $r->tanggal,
            ])->all(),
            'anggota' => $anggota,
            'baca' => (object) $baca,
            'pakaiHariIni' => $cek || PromoAccess::bisa($saya, 'laporan')
                ? $this->store->pemakaian(fn ($q) => $q->where('p.tanggal_bisnis', $ops), $biaya)
                : [],
        ];
        if ($biaya) {
            $out['nilaiBulanIni'] = (int) $db->table('promo_pemakaian')->whereNull('batal_at')
                ->whereBetween('tanggal_bisnis', [substr($ops, 0, 7).'-01', $ops])
                ->sum($db->raw('potongan + hpp'));
        }

        return $out;
    }

    private function mitra(): array
    {
        return $this->store->db()->table('promo_mitra')->orderBy('nama')->get()->map(fn (object $r) => [
            'id' => $r->id, 'nama' => $r->nama, 'tipe' => $r->tipe, 'pic' => $r->pic, 'hp' => $r->hp,
            'catatan' => (string) $r->catatan, 'version' => (int) $r->version,
        ])->all();
    }

    /** The parts of one program the state leaves out. */
    public function program(string $id, array $saya): array
    {
        $p = $this->store->cari($id);
        if (! PromoAccess::lihat($saya, $p) && ! (PromoAccess::bisa($saya, 'cek') && ! in_array($p['status'], ['draft', 'ajukan'], true))) {
            throw PromoError::notFound();
        }
        $db = $this->store->db();

        return [
            'voucher' => PromoAccess::bisa($saya, 'bagi')
                ? $db->table('promo_voucher')->where('promo_id', $id)->orderBy('id')->get()->map(fn (object $v) => [
                    'id' => $v->id, 'kode' => $v->kode, 'st' => $v->status, 'nama' => $v->diberikan_ke, 'w' => PromoStore::wib($v->dipakai_at),
                ])->all()
                : [],
            'pakai' => PromoAccess::bisa($saya, 'catat') || PromoAccess::bisa($saya, 'laporan')
                ? $this->store->pemakaian(fn ($q) => $q->where('p.promo_id', $id), PromoAccess::bisa($saya, 'biaya'))
                : [],
            'riwayat' => PromoAccess::bisa($saya, 'baca')
                ? $db->table('promo_riwayat')->where('promo_id', $id)->orderByDesc('waktu')->orderByDesc('id')->get()->map(fn (object $r) => [
                    'nama' => $r->user_nama, 't' => $r->teks, 'w' => PromoStore::wib($r->waktu),
                ])->all()
                : [],
        ];
    }

    /** Redemptions between two operating dates, for reports and CSV. */
    public function laporan(string $dari, string $sampai, array $saya): array
    {
        PromoAccess::wajib($saya, 'laporan');

        return $this->store->pemakaian(
            fn ($q) => $q->whereBetween('p.tanggal_bisnis', [$dari, $sampai]),
            PromoAccess::bisa($saya, 'biaya')
        );
    }

    /**
     * The guest view: published programs marked public, without costs, crew
     * instructions or unique codes. Kept narrow so it can become public later.
     */
    public function tamu(): array
    {
        $now = PromoRules::now();
        $mitra = array_column($this->mitra(), 'nama', 'id');
        $out = [];
        foreach ($this->store->semua() as $p) {
            $fase = PromoRules::fase($p, $this->store->sisa($p), $now);
            if (! $p['publik'] || ! in_array($fase, ['jalan', 'jadwal'], true)) {
                continue;
            }
            $m = $p['manfaat'];
            $out[] = [
                'kode' => $p['kode'], 'nama' => $p['nama'], 'jenis' => $p['jenis'], 'ringkas' => $p['ringkas'],
                'status' => $fase === 'jalan' ? 'berjalan' : 'segera',
                'manfaat' => ['t' => $m['t'], 'n' => $m['n'], 'max' => $m['max'], 'item' => $m['item'], 'beli' => $m['beli'], 'dapat' => $m['dapat'], 'qty' => $m['qty']],
                'syarat' => $p['syarat'], 'mulai' => $p['mulai'], 'selesai' => $p['selesai'], 'kuota' => $p['kuota'],
                'kodeMode' => $p['kodeMode'], 'kodeUmum' => $p['kodeMode'] === 'umum' ? $p['kodeUmum'] : '',
                'mitra' => $mitra[$p['mitra']] ?? '',
            ];
        }
        usort($out, fn (array $a, array $b) => $a['mulai'] <=> $b['mulai']);

        return $out;
    }

    /**
     * The client on file with this phone number (Database Klien = Marketing's
     * clients), so the counter need not retype name and birthday.
     *
     * @return array{nama:string,perusahaan:string,lahir:string}|null
     */
    public function klien(string $hp): ?array
    {
        $hp = PromoRules::hp($hp);
        if (strlen($hp) < 10) {
            return null;
        }
        $db = Modules::db('marketing');
        // numbers are stored as typed (08…, +62 812-…): narrow by the last digits, then compare normalised
        $rows = $db->table(MarketingSchema::table('clients'))
            ->whereRaw("REPLACE(REPLACE(REPLACE(hp, ' ', ''), '-', ''), '.', '') LIKE ?", ['%'.substr($hp, -8)])
            ->get(['hp', 'nama', 'perusahaan', 'data']);
        foreach ($rows as $r) {
            if (PromoRules::hp($r->hp) !== $hp) {
                continue;
            }
            $data = (array) json_decode((string) $r->data, true);
            $lahir = (string) ($data['birthday'] ?? '');

            return [
                'nama' => (string) $r->nama,
                'perusahaan' => (string) $r->perusahaan,
                'lahir' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $lahir) ? $lahir : '',
            ];
        }

        return null;
    }

    /** What this phone number has redeemed, for the client card in Database Klien. */
    public function riwayatKlien(string $hp): array
    {
        $hp = PromoRules::hp($hp);
        if (strlen($hp) < 10) {
            return [];
        }

        return $this->store->db()->table('promo_pemakaian as x')->join('promo as p', 'p.id', '=', 'x.promo_id')
            ->whereNull('x.batal_at')->where('x.hp', $hp)->orderByDesc('x.waktu')->limit(20)
            ->get(['x.waktu', 'x.potongan', 'x.subtotal', 'p.nama', 'p.nomor'])
            ->map(fn (object $r) => [
                'w' => PromoStore::wib($r->waktu), 'nama' => $r->nama, 'kode' => $r->nomor,
                'potong' => (int) $r->potongan, 'sub' => (int) $r->subtotal,
            ])->all();
    }
}
