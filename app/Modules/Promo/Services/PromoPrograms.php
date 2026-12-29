<?php

declare(strict_types=1);

namespace App\Modules\Promo\Services;

use App\Support\NamedLock;
use Closure;

/**
 * Writing programs: save, approval, status, vouchers, partner benefits and
 * "I have read it". Every write runs under one module lock, in a transaction.
 */
final class PromoPrograms
{
    /** Changed fields, as the history names them. */
    private const LABEL = [
        'nama' => 'nama', 'manfaat' => 'manfaat', 'syarat' => 'syarat', 'mulai' => 'tanggal mulai',
        'selesai' => 'tanggal selesai', 'kuota' => 'kuota', 'kodeMode' => 'cara pakai kode',
        'kodeUmum' => 'kode promo', 'hpp' => 'HPP', 'div' => 'divisi', 'instr' => 'tugas divisi',
    ];

    /** A change to these asks the team to read again. */
    private const BACA_ULANG = ['manfaat', 'syarat', 'mulai', 'selesai', 'kuota', 'kodeMode', 'kodeUmum', 'instr', 'div'];

    /** A change to these needs approval again when the program is over the limits. */
    private const BERBIAYA = ['manfaat', 'syarat', 'mulai', 'selesai', 'kuota', 'kodeMode', 'hpp'];

    private const ABC = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public function __construct(private readonly PromoStore $store) {}

    private function tulis(Closure $fn): mixed
    {
        return NamedLock::run('promo', 'promo_tulis', fn () => $this->store->db()->transaction($fn));
    }

    private function periksaVersi(array $p, ?int $version): void
    {
        if ($version === null) {
            throw new PromoError('version_required', 'Sertakan versi data yang sedang diubah.', 428);
        }
        if ($version !== $p['version']) {
            throw new PromoError('conflict', 'Program ini baru saja diubah orang lain. Muat ulang lalu coba lagi.', 409, ['version' => $p['version']]);
        }
    }

    private function periksaAtauTolak(array $p, ?string $id): void
    {
        $terbagi = $id === null ? 0 : $this->store->db()->table('promo_voucher')
            ->where('promo_id', $id)->whereIn('status', ['bagi', 'pakai'])->count();
        $e = PromoRules::periksa($p, $terbagi, $this->kodeBentrok($p, $id));
        if ($p['mitra'] !== '' && ! $this->store->db()->table('promo_mitra')->where('id', $p['mitra'])->exists()) {
            $e[] = ['mitra', 'Mitra tidak ditemukan'];
        }
        if ($e) {
            throw new PromoError('validation', $e[0][1].'.', 422, ['fields' => $e]);
        }
    }

    /** Another running program with the same shared code in an overlapping period. */
    private function kodeBentrok(array $p, ?string $id): ?string
    {
        if ($p['kodeMode'] !== 'umum' || ! $p['mulai'] || ! $p['selesai']) {
            return null;
        }

        return $this->store->db()->table('promo')
            ->where('kode_mode', 'umum')->where('kode_umum', $p['kodeUmum'])->where('status', '!=', 'stop')
            ->when($id, fn ($q) => $q->where('id', '!=', $id))
            ->where('selesai', '>=', $p['mulai'])->where('mulai', '<=', $p['selesai'])
            ->value('nama');
    }

    /** @return list<string> the changed field keys */
    private static function beda(array $a, array $b): array
    {
        $norm = fn (mixed $v) => json_encode($v instanceof \stdClass ? (array) $v : $v);

        return array_values(array_filter(
            array_keys(self::LABEL),
            fn (string $k) => $norm($a[$k] ?? null) !== $norm($b[$k] ?? null)
        ));
    }

    private static function labelBeda(array $beda): string
    {
        return $beda ? implode(', ', array_map(fn (string $k) => self::LABEL[$k], $beda)) : 'info program';
    }

    /**
     * Create or change a program.
     *
     * @return array{0:string,1:string} [program id, what happened: draft|ajukan|terbit|diubah|revisi]
     */
    public function simpan(?string $id, array $input, bool $draft, array $saya, ?int $version): array
    {
        PromoAccess::wajib($saya, 'buat');

        return $this->tulis(function () use ($id, $input, $draft, $saya, $version): array {
            $lama = $id === null ? null : $this->store->cari($id);
            if ($lama) {
                $this->periksaVersi($lama, $version);
                if ($lama['status'] === 'stop') {
                    throw new PromoError('stopped', 'Program sudah dihentikan. Duplikat untuk membuat yang baru.', 409);
                }
            }
            $jenis = $lama['jenis'] ?? ($input['jenis'] ?? '');
            if (! in_array($jenis, PromoRules::JENIS, true)) {
                throw new PromoError('validation', 'Jenis program tidak dikenal.');
            }
            $p = PromoForm::bentuk($input, $jenis);
            $p['status'] = $lama['status'] ?? 'draft';
            $terbit = $lama && in_array($lama['status'], ['terbit', 'jeda'], true);
            $set = $this->store->pengaturan();
            $mj = PromoAccess::bisa($saya, 'setuju');

            if ($draft && ! $terbit) {
                if ($p['nama'] === '') {
                    throw new PromoError('validation', 'Nama program belum diisi.', 422, ['fields' => [['nama', 'Nama program belum diisi']]]);
                }
            } else {
                $this->periksaAtauTolak($p, $id);
            }
            $alasan = PromoRules::perluSetuju($p, $set);

            if ($terbit) {
                $beda = self::beda($lama, $p);
                if ($alasan && ! $mj && array_intersect($beda, self::BERBIAYA)) {
                    $revisi = ['data' => $p, 'oleh' => $saya['key'], 'w' => PromoStore::wib(PromoStore::kini()), 'ubah' => self::labelBeda($beda)];
                    $this->perbarui($lama, ['revisi' => json_encode($revisi, JSON_UNESCAPED_UNICODE)], $saya);
                    $this->store->catat($id, $saya, 'mengajukan revisi: '.self::labelBeda($beda));

                    return [$id, 'revisi'];
                }
                $this->terapkan($lama, $p, $beda, $saya);
                $this->store->catat($id, $saya, 'mengubah '.self::labelBeda($beda));

                return [$id, 'diubah'];
            }

            $hasil = $draft ? 'draft' : ($alasan && ! $mj ? 'ajukan' : 'terbit');
            $kolom = PromoStore::kolom($p) + [
                'status' => $hasil,
                'tolak_user' => null,
                'tolak_teks' => null,
                'diajukan_at' => $hasil === 'ajukan' ? PromoStore::kini() : null,
                'disetujui_user' => $hasil === 'terbit' ? $saya['key'] : null,
                'disetujui_at' => $hasil === 'terbit' ? PromoStore::kini() : null,
            ];
            if ($lama) {
                if ($draft) {
                    // keep the reason it was sent back until it is submitted again
                    unset($kolom['tolak_user'], $kolom['tolak_teks']);
                }
                $this->perbarui($lama, $kolom, $saya);
            } else {
                $id = PromoStore::id();
                $this->store->db()->table('promo')->insert($kolom + [
                    'id' => $id, 'nomor' => $this->nomorBaru(), 'version' => 1,
                    'created_by_user' => $saya['key'], 'updated_by_user' => $saya['key'],
                    'created_at' => PromoStore::kini(), 'updated_at' => PromoStore::kini(),
                ]);
                $this->store->catat($id, $saya, 'membuat program');
            }
            $this->simpanImbalan($id, $p['balik']);
            if ($hasil === 'ajukan') {
                $this->store->catat($id, $saya, 'mengajukan ke manajemen');
            }
            if ($hasil === 'terbit') {
                $this->sesuaikanVoucher($id);
                $this->store->catat($id, $saya, 'menerbitkan program');
            }

            return [$id, $hasil];
        });
    }

    private function nomorBaru(): string
    {
        $n = (int) $this->store->db()->table('promo')->selectRaw('MAX(CAST(SUBSTRING(nomor, 5) AS UNSIGNED)) m')->value('m');

        return 'PRM-'.str_pad((string) ($n + 1), 3, '0', STR_PAD_LEFT);
    }

    private function perbarui(array $p, array $kolom, array $saya): void
    {
        $this->store->db()->table('promo')->where('id', $p['id'])->update($kolom + [
            'version' => $p['version'] + 1, 'updated_by_user' => $saya['key'], 'updated_at' => PromoStore::kini(),
        ]);
    }

    /** Replace a published program's content; it keeps its status. */
    private function terapkan(array $lama, array $p, array $beda, array $saya): void
    {
        $kolom = PromoStore::kolom($p) + ['revisi' => null];
        if (array_intersect($beda, self::BACA_ULANG)) {
            $kolom['versi_baca'] = $lama['versi'] + 1;
            $kolom['ubah'] = substr(self::labelBeda($beda), 0, 190);
        }
        $this->perbarui($lama, $kolom, $saya);
        $this->simpanImbalan($lama['id'], $p['balik']);
        $this->sesuaikanVoucher($lama['id']);
    }

    private function simpanImbalan(string $id, array $balik): void
    {
        $t = $this->store->db()->table('promo_imbalan');
        $t->where('promo_id', $id)->delete();
        foreach ($balik as $i => $b) {
            $this->store->db()->table('promo_imbalan')->insert([
                'id' => PromoStore::id(), 'promo_id' => $id, 'teks' => $b['t'], 'diterima' => $b['ok'], 'urutan' => $i,
            ]);
        }
    }

    /** A published unique-code program holds exactly one live voucher per quota. */
    private function sesuaikanVoucher(string $id): void
    {
        $p = $this->store->cari($id);
        if ($p['kodeMode'] !== 'unik') {
            return;
        }
        $db = $this->store->db();
        $hidup = $db->table('promo_voucher')->where('promo_id', $id)->where('status', '!=', 'batal')->count();
        $kurang = (int) $p['kuota']['total'] - $hidup;
        if ($kurang < 0) {
            $buang = $db->table('promo_voucher')->where('promo_id', $id)->where('status', 'siap')
                ->orderByDesc('id')->limit(-$kurang)->pluck('id')->all();
            $db->table('promo_voucher')->whereIn('id', $buang)->delete();

            return;
        }
        $awalan = $p['awalan'] ?: 'LM';
        while ($kurang > 0) {
            $acak = '';
            for ($i = 0; $i < 6; $i++) {
                $acak .= self::ABC[random_int(0, strlen(self::ABC) - 1)];
            }
            $kurang -= $db->table('promo_voucher')->insertOrIgnore([
                'id' => PromoStore::id(), 'promo_id' => $id, 'kode' => $awalan.'-'.$acak, 'kode_norm' => $awalan.$acak,
                'status' => 'siap', 'created_at' => PromoStore::kini(), 'updated_at' => PromoStore::kini(),
            ]);
        }
    }

    public function setuju(string $id, array $saya, ?int $version): string
    {
        PromoAccess::wajib($saya, 'setuju');

        return $this->tulis(function () use ($id, $saya, $version): string {
            $p = $this->store->cari($id);
            $this->periksaVersi($p, $version);
            if ($p['revisi']) {
                $data = PromoForm::bentuk($p['revisi']['data'], $p['jenis']);
                $data['status'] = $p['status'];
                $this->periksaAtauTolak($data, $id);
                $this->terapkan($p, $data, self::beda($p, $data), $saya);
                $this->store->catat($id, $saya, 'menyetujui revisi');

                return 'revisi';
            }
            if ($p['status'] !== 'ajukan') {
                throw new PromoError('not_pending', 'Program ini tidak sedang menunggu persetujuan.', 409);
            }
            $this->periksaAtauTolak(PromoForm::bentuk($this->sebagaiInput($p), $p['jenis']), $id);
            $this->perbarui($p, [
                'status' => 'terbit', 'disetujui_user' => $saya['key'], 'disetujui_at' => PromoStore::kini(),
                'tolak_user' => null, 'tolak_teks' => null,
            ], $saya);
            $this->sesuaikanVoucher($id);
            $this->store->catat($id, $saya, 'menyetujui program');

            return 'terbit';
        });
    }

    private function sebagaiInput(array $p): array
    {
        $p['instr'] = (array) $p['instr'];

        return $p;
    }

    public function kembalikan(string $id, string $alasan, array $saya, ?int $version): void
    {
        PromoAccess::wajib($saya, 'setuju');
        $alasan = trim($alasan);
        if ($alasan === '') {
            throw new PromoError('validation', 'Tulis alasannya supaya pembuat tahu.');
        }
        $this->tulis(function () use ($id, $alasan, $saya, $version): void {
            $p = $this->store->cari($id);
            $this->periksaVersi($p, $version);
            if ($p['revisi']) {
                $this->perbarui($p, ['revisi' => null], $saya);
                $this->store->catat($id, $saya, 'mengembalikan revisi: '.$alasan);

                return;
            }
            if ($p['status'] !== 'ajukan') {
                throw new PromoError('not_pending', 'Program ini tidak sedang menunggu persetujuan.', 409);
            }
            $this->perbarui($p, ['status' => 'draft', 'tolak_user' => $saya['key'], 'tolak_teks' => substr($alasan, 0, 500)], $saya);
            $this->store->catat($id, $saya, 'mengembalikan program: '.$alasan);
        });
    }

    /** jeda | lanjut | stop */
    public function status(string $id, string $aksi, array $saya): void
    {
        PromoAccess::wajib($saya, 'buat');
        $aturan = [
            'jeda' => [['terbit'], 'jeda', 'menjeda program'],
            'lanjut' => [['jeda'], 'terbit', 'melanjutkan program'],
            'stop' => [['terbit', 'jeda'], 'stop', 'menghentikan program'],
        ];
        [$dari, $ke, $teks] = $aturan[$aksi] ?? throw new PromoError('validation', 'Aksi tidak dikenal.');
        $this->tulis(function () use ($id, $dari, $ke, $teks, $saya): void {
            $p = $this->store->cari($id);
            if (! in_array($p['status'], $dari, true)) {
                throw new PromoError('conflict', 'Status program sudah berubah. Muat ulang.', 409);
            }
            $this->perbarui($p, ['status' => $ke], $saya);
            $this->store->catat($id, $saya, $teks);
        });
    }

    public function hapus(string $id, array $saya, ?int $version): void
    {
        PromoAccess::wajib($saya, 'buat');
        $this->tulis(function () use ($id, $version): void {
            $p = $this->store->cari($id);
            $this->periksaVersi($p, $version);
            if ($p['status'] !== 'draft') {
                throw new PromoError('not_draft', 'Hanya draft yang bisa dihapus.', 409);
            }
            $this->store->db()->table('promo')->where('id', $id)->delete();
        });
    }

    public function baca(string $id, array $saya): void
    {
        $this->tulis(function () use ($id, $saya): void {
            $p = $this->store->cari($id);
            if (! PromoAccess::lihat($saya, $p)) {
                throw PromoError::notFound();
            }
            $this->store->db()->table('promo_baca')->upsert(
                [['id' => PromoStore::id(), 'promo_id' => $id, 'user_key' => $saya['key'], 'versi_baca' => $p['versi'], 'waktu' => PromoStore::kini()]],
                ['promo_id', 'user_key'],
                ['versi_baca', 'waktu']
            );
        });
    }

    public function imbalan(string $id, string $imbalanId, bool $diterima, array $saya): void
    {
        PromoAccess::wajib($saya, 'buat');
        $this->tulis(function () use ($id, $imbalanId, $diterima, $saya): void {
            $t = $this->store->db()->table('promo_imbalan')->where('id', $imbalanId)->where('promo_id', $id);
            $b = $t->first() ?? throw PromoError::notFound('Imbalan');
            $t->update(['diterima' => $diterima]);
            $this->store->catat($id, $saya, ($diterima ? 'menandai diterima: ' : 'membatalkan tanda: ').$b->teks);
        });
    }

    /** Mark `$jumlah` unused vouchers as handed out. */
    public function bagikan(string $id, int $jumlah, string $ke, array $saya): void
    {
        PromoAccess::wajib($saya, 'bagi');
        $ke = substr(trim($ke), 0, 120);
        $this->tulis(function () use ($id, $jumlah, $ke, $saya): void {
            $this->store->cari($id);
            $siap = $this->store->db()->table('promo_voucher')->where('promo_id', $id)->where('status', 'siap')->orderBy('id')->pluck('id')->all();
            if ($jumlah < 1 || $jumlah > count($siap)) {
                throw new PromoError('validation', 'Isi jumlah 1 sampai '.count($siap).'.');
            }
            $this->store->db()->table('promo_voucher')->whereIn('id', array_slice($siap, 0, $jumlah))
                ->update(['status' => 'bagi', 'diberikan_ke' => $ke, 'updated_at' => PromoStore::kini()]);
            $this->store->catat($id, $saya, "membagikan {$jumlah} voucher".($ke !== '' ? " ke {$ke}" : ''));
        });
    }

    /** One voucher: hand it out (bagi) or cancel it (batal; a replacement code is made). */
    public function voucher(string $voucherId, string $aksi, string $ke, array $saya): void
    {
        PromoAccess::wajib($saya, 'bagi');
        if (! in_array($aksi, ['bagi', 'batal'], true)) {
            throw new PromoError('validation', 'Aksi tidak dikenal.');
        }
        $this->tulis(function () use ($voucherId, $aksi, $ke, $saya): void {
            $t = $this->store->db()->table('promo_voucher')->where('id', $voucherId);
            $v = (clone $t)->lockForUpdate()->first() ?? throw PromoError::notFound('Voucher');
            if (! in_array($v->status, ['siap', 'bagi'], true)) {
                throw new PromoError('conflict', 'Voucher ini sudah terpakai atau dibatalkan.', 409);
            }
            if ($aksi === 'bagi') {
                $t->update(['status' => 'bagi', 'diberikan_ke' => substr(trim($ke), 0, 120), 'updated_at' => PromoStore::kini()]);
                $this->store->catat($v->promo_id, $saya, 'membagikan voucher '.$v->kode);

                return;
            }
            $t->update(['status' => 'batal', 'updated_at' => PromoStore::kini()]);
            $this->store->catat($v->promo_id, $saya, 'membatalkan voucher '.$v->kode);
            $this->sesuaikanVoucher($v->promo_id);
        });
    }
}
