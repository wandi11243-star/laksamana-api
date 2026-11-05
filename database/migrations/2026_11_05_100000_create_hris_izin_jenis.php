<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Izin kinds HR can configure: paid or not, proof required or not. A request
 * keeps the kind it was filed under and freezes `izin_dibayar` at approval, so
 * editing a kind later never moves a past month's pay.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('core');

        $s->create('hris_izin_jenis', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('nama', 120)->unique();
            $t->boolean('dibayar')->default(false);
            $t->boolean('wajib_bukti')->default(true);
            $t->boolean('aktif')->default(true);
            $t->integer('urutan')->default(0);
            $t->ulid('created_by')->nullable();
            $t->ulid('updated_by')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        $s->getConnection()->table('hris_izin_jenis')->insert(array_map(fn (array $j) => $j + [
            'id' => (string) Str::ulid(), 'wajib_bukti' => true, 'aktif' => true, 'version' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ], [
            ['nama' => 'Sakit', 'dibayar' => true, 'urutan' => 1],
            ['nama' => 'Keperluan keluarga', 'dibayar' => false, 'urutan' => 2],
            ['nama' => 'Lainnya', 'dibayar' => false, 'urutan' => 3],
        ]));

        $s->table('hris_pengajuan', function (Blueprint $t): void {
            $t->ulid('izin_jenis_id')->nullable()->after('jenis');
            $t->string('izin_jenis_nama', 120)->default('')->after('izin_jenis_id');
            $t->boolean('izin_dibayar')->nullable()->after('izin_jenis_nama');
        });
    }

    public function down(): void
    {
        $s = Schema::connection('core');
        $s->table('hris_pengajuan', function (Blueprint $t): void {
            $t->dropColumn(['izin_jenis_id', 'izin_jenis_nama', 'izin_dibayar']);
        });
        $s->dropIfExists('hris_izin_jenis');
    }
};
