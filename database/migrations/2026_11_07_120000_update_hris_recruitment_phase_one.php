<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('core');
        $s->table('hris_permintaan_tenaga', function (Blueprint $t): void {
            $t->string('jenis_kerja', 20)->default('KARYAWAN');
            $t->unsignedInteger('jumlah_final')->nullable();
            $t->string('alasan_ubah', 255)->default('');
            $t->unsignedBigInteger('biaya_per_orang')->nullable();
        });
        $s->table('hris_lowongan', function (Blueprint $t): void {
            $t->string('divisi', 64)->default('');
            $t->string('jenis_kerja', 20)->default('KARYAWAN');
            $t->unsignedInteger('jumlah')->default(1);
            $t->unsignedBigInteger('biaya_per_orang')->nullable();
            $t->text('deskripsi')->nullable();
            $t->date('tutup_tgl')->nullable();
            $t->dateTime('terbit_at')->nullable();
            $t->string('terbit_oleh', 120)->default('');
        });
        DB::connection('core')->table('hris_permintaan_tenaga')
            ->where('status', 'MENUNGGU_OWNER')->update(['status' => 'MENUNGGU_SETUJU']);
    }

    public function down(): void
    {
        DB::connection('core')->table('hris_permintaan_tenaga')
            ->where('status', 'MENUNGGU_SETUJU')->update(['status' => 'MENUNGGU_OWNER']);
        $s = Schema::connection('core');
        $s->table('hris_lowongan', function (Blueprint $t): void {
            $t->dropColumn(['divisi', 'jenis_kerja', 'jumlah', 'biaya_per_orang', 'deskripsi', 'tutup_tgl', 'terbit_at', 'terbit_oleh']);
        });
        $s->table('hris_permintaan_tenaga', function (Blueprint $t): void {
            $t->dropColumn(['jenis_kerja', 'jumlah_final', 'alasan_ubah', 'biaya_per_orang']);
        });
    }
};
