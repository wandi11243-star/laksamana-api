<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Extra personal fields of a Karyawan that Talenta keeps (owner, Dec 2026):
 * birth place, religion, marital status, blood group, ID-card address and the
 * two BPJS numbers. All nullable; the API checks for the first column before
 * it reads or writes them, so deploying the code before this runs is safe.
 * Religion, marital status and blood group hold the codes of
 * HrisProfilTambahan (validated there, not by a CHECK).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_karyawan', function (Blueprint $t): void {
            $t->string('tempat_lahir', 80)->nullable()->after('tanggal_lahir');
            $t->string('agama', 16)->nullable()->after('tempat_lahir');
            $t->string('status_nikah', 16)->nullable()->after('agama');
            $t->string('golongan_darah', 2)->nullable()->after('status_nikah');
            $t->string('alamat_ktp', 500)->nullable()->after('alamat');
            $t->string('bpjs_tk', 20)->nullable()->after('alamat_ktp');
            $t->string('bpjs_kes', 20)->nullable()->after('bpjs_tk');
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('hris_karyawan', function (Blueprint $t): void {
            $t->dropColumn(['tempat_lahir', 'agama', 'status_nikah', 'golongan_darah', 'alamat_ktp', 'bpjs_tk', 'bpjs_kes']);
        });
    }
};
