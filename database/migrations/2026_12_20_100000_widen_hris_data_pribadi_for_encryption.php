<?php

declare(strict_types=1);

use App\Support\DataRahasia;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Room for encrypted personal data (Dec 2026, see App\Support\DataRahasia):
 * NIK, address and ID-card address on hris_karyawan, bank account number and
 * NPWP on hris_gaji_struktur. Ciphertext is far longer than the value, and
 * random, so the unique index moves from nik to nik_hash (a keyed hash).
 *
 * Production gets the same change from docs/db/sql/enkripsi-data-pribadi-hris.sql;
 * the code checks the column width before it encrypts, so either order is safe.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('core');
        $s->table('hris_karyawan', function (Blueprint $t): void {
            $t->dropUnique(['nik']);
        });
        $s->table('hris_karyawan', function (Blueprint $t) use ($s): void {
            $t->text('nik')->nullable()->change();
            $t->char('nik_hash', 64)->nullable()->unique()->after('nik');
            $t->text('alamat')->nullable()->change();
            if ($s->hasColumn('hris_karyawan', 'alamat_ktp')) {
                $t->text('alamat_ktp')->nullable()->change();
            }
        });
        // Rows that already hold a NIK get their hash now; encryption itself is the daily job's work.
        DB::connection('core')->table('hris_karyawan')->whereNotNull('nik')->orderBy('id')
            ->each(function (object $r): void {
                DB::connection('core')->table('hris_karyawan')->where('id', $r->id)
                    ->update(['nik_hash' => DataRahasia::sidikNik(DataRahasia::buka($r->nik))]);
            });

        $s->table('hris_gaji_struktur', function (Blueprint $t): void {
            $t->string('bank_no', 512)->default('')->change();
            $t->string('npwp', 512)->default('')->change();
        });
        DataRahasia::lupakan();
    }

    public function down(): void
    {
        // Decrypt first, so shrinking the columns cannot cut ciphertext in half.
        $db = DB::connection('core');
        $s = Schema::connection('core');
        $kolomKaryawan = array_values(array_filter(['nik', 'alamat', 'alamat_ktp'],
            fn (string $k): bool => $s->hasColumn('hris_karyawan', $k)));
        foreach ([['hris_karyawan', $kolomKaryawan], ['hris_gaji_struktur', ['bank_no', 'npwp']]] as [$tabel, $kolom]) {
            $db->table($tabel)->orderBy('id')->each(function (object $r) use ($db, $tabel, $kolom): void {
                $isi = [];
                foreach ($kolom as $k) {
                    if (DataRahasia::terenkripsi($r->{$k})) {
                        $isi[$k] = DataRahasia::buka($r->{$k});
                    }
                }
                if ($isi !== []) {
                    $db->table($tabel)->where('id', $r->id)->update($isi);
                }
            });
        }

        $s->table('hris_gaji_struktur', function (Blueprint $t): void {
            $t->string('bank_no', 64)->default('')->change();
            $t->string('npwp', 32)->default('')->change();
        });
        $s->table('hris_karyawan', function (Blueprint $t): void {
            $t->dropUnique(['nik_hash']);
            $t->dropColumn('nik_hash');
        });
        $s->table('hris_karyawan', function (Blueprint $t) use ($s): void {
            $t->string('nik', 16)->nullable()->unique()->change();
            $t->string('alamat', 500)->nullable()->change();
            if ($s->hasColumn('hris_karyawan', 'alamat_ktp')) {
                $t->string('alamat_ktp', 500)->nullable()->change();
            }
        });
        DataRahasia::lupakan();
    }
};
