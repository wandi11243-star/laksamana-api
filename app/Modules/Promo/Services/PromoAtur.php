<?php

declare(strict_types=1);

namespace App\Modules\Promo\Services;

use App\Auth\AccountRepository;
use Illuminate\Support\Str;

/** Settings, the team and its roles, partners and special days. */
final class PromoAtur
{
    public const TIPE_MITRA = ['Komunitas', 'Event olahraga', 'Event musik', 'Kampus', 'Perusahaan', 'Instansi', 'Media', 'Lainnya'];

    public function __construct(private readonly PromoStore $store, private readonly AccountRepository $akun) {}

    public function pengaturan(array $in, array $saya): void
    {
        PromoAccess::wajib($saya, 'atur');
        $angka = fn (string $k, int $min, int $maks) => is_numeric($in[$k] ?? null) && $in[$k] >= $min && $in[$k] <= $maks
            ? (int) $in[$k]
            : throw new PromoError('validation', "Isian {$k} di luar batas.");
        $baris = [
            'batas_persen' => $angka('batasPersen', 1, 100),
            'batas_biaya' => $angka('batasBiaya', 0, 999_999_999_999),
            'sponsor_setuju' => (bool) ($in['sponsorSetuju'] ?? true),
            'ingat_hari' => $angka('ingatHari', 0, 365),
            'ingat_kuota' => $angka('ingatKuota', 0, 100),
            'rata_bill' => $angka('rataBill', 0, 999_999_999_999),
            'updated_at' => PromoStore::kini(),
        ];
        $t = $this->store->db()->table('promo_pengaturan');
        $t->updateOrInsert(['id' => 1], $baris);
    }

    /** Active Office accounts, to add to the team. */
    public function akun(array $saya): array
    {
        PromoAccess::wajib($saya, 'atur');
        $out = [];
        foreach ($this->akun->allUsers() as $u) {
            if ((int) ($u['active'] ?? 0) === 1) {
                $out[] = ['key' => (string) $u['id'], 'nama' => trim((string) $u['name'])];
            }
        }
        usort($out, fn (array $a, array $b) => strnatcasecmp($a['nama'], $b['nama']));

        return $out;
    }

    public function anggota(string $key, array $in, array $saya): void
    {
        PromoAccess::wajib($saya, 'atur');
        if (! $this->akun->userById($key)) {
            throw PromoError::notFound('Akun');
        }
        $peran = (string) ($in['peran'] ?? '');
        $div = array_values(array_intersect(PromoRules::DIVISI, (array) ($in['div'] ?? [])));
        if (! in_array($peran, PromoAccess::PERAN, true)) {
            throw new PromoError('validation', 'Pilih hak aksesnya.');
        }
        if (! $div) {
            throw new PromoError('validation', 'Pilih minimal satu divisi.');
        }
        $data = [
            'jabatan' => Str::substr(trim((string) ($in['jabatan'] ?? '')), 0, 120),
            'peran' => $peran, 'divisi' => json_encode($div),
            'updated_by_user' => $saya['key'], 'updated_at' => PromoStore::kini(),
        ];
        $db = $this->store->db();
        if ($db->table('promo_anggota')->where('user_key', $key)->exists()) {
            $db->table('promo_anggota')->where('user_key', $key)->update($data + ['version' => $db->raw('version + 1')]);

            return;
        }
        $db->table('promo_anggota')->insert($data + [
            'id' => PromoStore::id(), 'user_key' => $key, 'version' => 1,
            'created_by_user' => $saya['key'], 'created_at' => PromoStore::kini(),
        ]);
    }

    public function hapusAnggota(string $key, array $saya): void
    {
        PromoAccess::wajib($saya, 'atur');
        $this->store->db()->table('promo_anggota')->where('user_key', $key)->delete();
    }

    /** Create or change a partner; returns its id. */
    public function mitra(?string $id, array $in, array $saya): string
    {
        PromoAccess::wajib($saya, 'buat');
        $teks = fn (string $k, int $maks) => Str::substr(trim((string) ($in[$k] ?? '')), 0, $maks);
        $nama = $teks('nama', 120);
        if ($nama === '') {
            throw new PromoError('validation', 'Nama mitra belum diisi.');
        }
        $db = $this->store->db();
        if ($db->table('promo_mitra')->whereRaw('LOWER(nama) = ?', [Str::lower($nama)])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
            throw new PromoError('already_exists', 'Mitra ini sudah ada.', 409);
        }
        $data = [
            'nama' => $nama,
            'tipe' => in_array($in['tipe'] ?? '', self::TIPE_MITRA, true) ? $in['tipe'] : 'Lainnya',
            'pic' => $teks('pic', 120),
            'hp' => substr(PromoRules::hp($in['hp'] ?? ''), 0, 32),
            'catatan' => $teks('catatan', 2000),
            'updated_by_user' => $saya['key'], 'updated_at' => PromoStore::kini(),
        ];
        if ($id !== null) {
            if (! $db->table('promo_mitra')->where('id', $id)->exists()) {
                throw PromoError::notFound('Mitra');
            }
            $db->table('promo_mitra')->where('id', $id)->update($data + ['version' => $db->raw('version + 1')]);

            return $id;
        }
        $id = PromoStore::id();
        $db->table('promo_mitra')->insert($data + [
            'id' => $id, 'version' => 1, 'created_by_user' => $saya['key'], 'created_at' => PromoStore::kini(),
        ]);

        return $id;
    }

    public function hari(array $in, array $saya): void
    {
        PromoAccess::wajib($saya, 'atur');
        $nama = Str::substr(trim((string) ($in['nama'] ?? '')), 0, 120);
        $t = (string) ($in['tanggal'] ?? '');
        if ($nama === '' || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $t, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new PromoError('validation', 'Isi nama dan tanggal.');
        }
        $this->store->db()->table('promo_hari_spesial')->insert([
            'id' => PromoStore::id(), 'nama' => $nama, 'tanggal' => $t, 'tahunan' => (bool) ($in['tahunan'] ?? false),
            'created_at' => PromoStore::kini(), 'updated_at' => PromoStore::kini(),
        ]);
    }
}
