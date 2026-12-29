<?php

declare(strict_types=1);

namespace App\Modules\Promo\Services;

use App\Modules\Reservasi\Services\ReservasiMembers;
use App\Support\NamedLock;
use Illuminate\Support\Str;

/**
 * The cashier's counter: find a code, decide, record, cancel. Recording and
 * cancelling share one lock, and the decision is taken again inside it, so a
 * quota or a single-use voucher cannot be spent twice.
 */
final class PromoKasir
{
    public function __construct(
        private readonly PromoStore $store,
        private readonly ReservasiMembers $members,
    ) {}

    /** @return array<string,mixed>|null the voucher row in the shape the rules read */
    private function voucherDariKode(string $kode): ?array
    {
        $k = PromoRules::kodeNorm($kode);
        $v = $k === '' ? null : $this->store->db()->table('promo_voucher')->where('kode_norm', $k)->first();

        return $v ? ['id' => $v->id, 'pid' => $v->promo_id, 'kode' => $v->kode, 'st' => $v->status, 'w' => PromoStore::wib($v->dipakai_at)] : null;
    }

    /** Voucher code, shared code or program number → the program. */
    private function programDariKode(string $kode, ?array $voucher): ?string
    {
        if ($voucher) {
            return $voucher['pid'];
        }
        $k = PromoRules::kodeNorm($kode);
        if ($k === '') {
            return null;
        }
        $db = $this->store->db();
        $umum = $db->table('promo')->where('kode_mode', 'umum')->where('kode_umum', $k)
            ->orderByRaw("status = 'terbit' DESC")->orderByDesc('mulai')->value('id');

        return $umum ?? $db->table('promo')->whereRaw("REPLACE(nomor, '-', '') = ?", [$k])->value('id');
    }

    /**
     * Resolve the program the input points at.
     *
     * @return array{0:array<string,mixed>,1:?array<string,mixed>} [program, voucher]
     */
    private function sasaran(array $in): array
    {
        $kode = trim((string) ($in['kode'] ?? ''));
        $id = trim((string) ($in['program'] ?? ''));
        $voucher = $this->voucherDariKode($kode);
        if ($id === '') {
            if ($kode === '') {
                throw new PromoError('validation', 'Ketik kodenya dulu.');
            }
            $id = (string) $this->programDariKode($kode, $voucher);
            if ($id === '') {
                throw new PromoError('code_not_found', 'Kode "'.$kode.'" tidak ditemukan. Cek lagi hurufnya, atau tanya Marketing.', 404);
            }
            $p = $this->store->cari($id);
            if ($p['kodeMode'] === 'unik' && ! $voucher) {
                throw new PromoError('code_needed', 'Program ini memakai kode unik. Ketik kode yang ada di voucher tamu.');
            }

            return [$p, $voucher];
        }

        return [$this->store->cari($id), $voucher];
    }

    /** Whole rupiah within what the column holds. */
    private static function uang(mixed $v): int
    {
        return is_numeric($v) ? (int) max(0, min((float) $v, 999_999_999_999)) : 0;
    }

    private function masukan(array $in): array
    {
        return [
            'now' => PromoRules::now(),
            'sub' => self::uang($in['sub'] ?? 0),
            'hargaItem' => self::uang($in['hargaItem'] ?? 0),
            'hp' => Str::substr((string) ($in['hp'] ?? ''), 0, 24),
            'lahir' => (string) ($in['lahir'] ?? ''),
            'kanal' => (string) ($in['kanal'] ?? ''),
            'bukti' => (bool) ($in['bukti'] ?? false),
            'bill' => Str::upper(Str::substr(trim((string) ($in['bill'] ?? '')), 0, 40)),
        ];
    }

    private function putuskan(array $p, ?array $voucher, array $c): array
    {
        $db = $this->store->db();
        $ops = PromoRules::tanggalOps($c['now']);
        $pakai = fn () => $db->table('promo_pemakaian')->where('promo_id', $p['id'])->whereNull('batal_at');
        $hp = PromoRules::hp($c['hp']);
        $billLain = $c['bill'] === '' ? [] : $db->table('promo_pemakaian as x')->join('promo as y', 'y.id', '=', 'x.promo_id')
            ->whereNull('x.batal_at')->where('x.bill', $c['bill'])->where('x.tanggal_bisnis', $ops)
            ->get(['x.promo_id', 'y.nama', 'y.gabung'])
            ->map(fn (object $r) => ['sama' => $r->promo_id === $p['id'], 'nama' => $r->nama, 'gabung' => (bool) $r->gabung])->all();

        return PromoRules::cek($p, $c, [
            'sisa' => $this->store->sisa($p),
            'hariIni' => $pakai()->where('tanggal_bisnis', $ops)->count(),
            'pakaiHp' => $hp === '' ? 0 : $pakai()->where('hp', $hp)->count(),
            'voucher' => $voucher,
            'billLain' => $billLain,
            // the register is read only for a program that needs it
            'member' => empty($p['syarat']['member']) ? null : $this->members->label($c['hp']),
        ]);
    }

    /** The decision without writing anything. */
    public function cek(array $in, array $saya): array
    {
        PromoAccess::wajib($saya, 'cek');
        [$p, $voucher] = $this->sasaran($in);
        $r = $this->putuskan($p, $voucher, $this->masukan($in));
        if (! PromoAccess::bisa($saya, 'biaya')) {
            $r['hpp'] = 0;
        }

        return ['program' => $p['id'], 'voucher' => $voucher['kode'] ?? ''] + $r;
    }

    /** @return array{id:string,potong:int,bayar:int,sisa:?int,program:string} */
    public function pakai(array $in, array $saya): array
    {
        PromoAccess::wajib($saya, 'catat');

        return NamedLock::run('promo', 'promo_catat', fn () => $this->store->db()->transaction(function () use ($in, $saya): array {
            [$p, $voucher] = $this->sasaran($in);
            $c = $this->masukan($in);
            $r = $this->putuskan($p, $voucher, $c);
            if (! $r['ok']) {
                $alasan = array_column([...$r['tolak'], ...$r['kurang']], 't');
                throw new PromoError('rejected', $alasan[0] ?? 'Promo tidak bisa dipakai.', 422, ['tolak' => $alasan]);
            }
            $db = $this->store->db();
            $id = PromoStore::id();
            if ($p['kodeMode'] === 'unik') {
                $kena = $db->table('promo_voucher')->where('id', $voucher['id'])->whereIn('status', ['siap', 'bagi'])
                    ->update(['status' => 'pakai', 'dipakai_at' => PromoStore::kini(), 'updated_at' => PromoStore::kini()]);
                if ($kena !== 1) {
                    throw new PromoError('conflict', 'Voucher ini baru saja dipakai.', 409);
                }
            }
            $db->table('promo_pemakaian')->insert([
                'id' => $id,
                'promo_id' => $p['id'],
                'voucher_id' => $p['kodeMode'] === 'unik' ? $voucher['id'] : null,
                'tanggal_bisnis' => PromoRules::tanggalOps($c['now']),
                'waktu' => PromoStore::kini(),
                'bill' => $c['bill'],
                'kanal' => $c['kanal'],
                'nama' => Str::substr(trim((string) ($in['nama'] ?? '')), 0, 120),
                'hp' => substr(PromoRules::hp($c['hp']), 0, 20),
                'subtotal' => $c['sub'],
                'potongan' => $r['potong'],
                'hpp' => $r['hpp'],
                'kasir_user' => $saya['key'],
                'kasir_nama' => $saya['nama'],
                'created_at' => PromoStore::kini(),
                'updated_at' => PromoStore::kini(),
            ]);

            return ['id' => $id, 'potong' => $r['potong'], 'bayar' => $r['bayar'], 'sisa' => $this->store->sisa($p), 'program' => $p['id']];
        }));
    }

    /** Cancel a redemption: the quota returns and a voucher can be used again. */
    public function batal(string $id, string $alasan, array $saya): void
    {
        PromoAccess::wajib($saya, 'batal');
        $alasan = Str::substr(trim($alasan), 0, 255);
        if ($alasan === '') {
            throw new PromoError('validation', 'Alasan wajib diisi.');
        }
        NamedLock::run('promo', 'promo_catat', fn () => $this->store->db()->transaction(function () use ($id, $alasan, $saya): void {
            $db = $this->store->db();
            $t = $db->table('promo_pemakaian')->where('id', $id);
            $x = (clone $t)->lockForUpdate()->first() ?? throw PromoError::notFound('Pemakaian');
            if ($x->batal_at !== null) {
                throw new PromoError('conflict', 'Pemakaian ini sudah dibatalkan.', 409);
            }
            $t->update(['batal_at' => PromoStore::kini(), 'batal_user' => $saya['key'], 'batal_alasan' => $alasan, 'updated_at' => PromoStore::kini()]);
            if ($x->voucher_id) {
                $db->table('promo_voucher')->where('id', $x->voucher_id)->where('status', 'pakai')
                    ->update(['status' => 'bagi', 'dipakai_at' => null, 'updated_at' => PromoStore::kini()]);
            }
            $this->store->catat($x->promo_id, $saya, 'membatalkan pemakaian bill '.$x->bill.': '.$alasan);
        }));
    }
}
