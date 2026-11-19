<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Issue #347: configurable rules per izin kind (batas_dibayar_hari, tanpa_kepala,
 * bukti_rahasia, bukti_galeri, mundur_koreksi), frozen limit on pengajuan,
 * and Sakit defaults.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('core');

        $s->table('hris_izin_jenis', function (Blueprint $t): void {
            $t->unsignedInteger('batas_dibayar_hari')->nullable()->after('dibayar');
            $t->boolean('tanpa_kepala')->default(false)->after('batas_dibayar_hari');
            $t->boolean('bukti_rahasia')->default(false)->after('tanpa_kepala');
            $t->boolean('bukti_galeri')->default(false)->after('bukti_rahasia');
            $t->boolean('mundur_koreksi')->default(false)->after('bukti_galeri');
        });

        $s->table('hris_pengajuan', function (Blueprint $t): void {
            $t->unsignedInteger('izin_batas_dibayar_hari')->nullable()->after('izin_dibayar');
        });

        $s->getConnection()->table('hris_izin_jenis')
            ->where('nama', 'Sakit')
            ->update([
                'tanpa_kepala' => true,
                'bukti_rahasia' => true,
                'bukti_galeri' => true,
                'mundur_koreksi' => true,
                'wajib_bukti' => true,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        $s = Schema::connection('core');

        $s->table('hris_pengajuan', function (Blueprint $t): void {
            $t->dropColumn(['izin_batas_dibayar_hari']);
        });

        $s->table('hris_izin_jenis', function (Blueprint $t): void {
            $t->dropColumn([
                'batas_dibayar_hari',
                'tanpa_kepala',
                'bukti_rahasia',
                'bukti_galeri',
                'mundur_koreksi',
            ]);
        });
    }
};
