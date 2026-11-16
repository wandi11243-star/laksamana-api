<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Approval delegation while a Kepala Divisi is away (F12).
 *
 *   hris_delegasi  HR names a wakil for one Divisi and one Kepala for a date
 *                  window (WIB dates, inclusive). Never deleted: ending early
 *                  or a wrong row is a cancellation (dibatalkan_*).
 *                  `divisi` is the Divisi kode (the Jadwal code of a shift
 *                  Divisi, the same key HrisLingkup::headDivisi() returns);
 *                  `divisi_id` is the HrisDivisi id used by the single-step
 *                  flows (koreksi absen, ubah shift). Names are snapshots so
 *                  the trail stays readable after a rename.
 *   hris_pengajuan_tahap.mewakili*  who a wakil represented when they
 *                  decided a Kepala step of a CUTI/PH/IZIN request.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('core');

        $s->create('hris_delegasi', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('divisi', 64);
            $t->string('divisi_id', 26)->nullable();
            $t->string('divisi_nama', 120)->default('');
            $t->string('kepala_user_id', 64);
            $t->string('kepala_nama', 120)->default('');
            $t->string('wakil_user_id', 64);
            $t->string('wakil_nama', 120)->default('');
            $t->date('mulai');
            $t->date('sampai'); // inclusive
            $t->string('alasan', 200);
            $t->string('dibuat_oleh', 120)->default('');
            $t->dateTime('dibatalkan_at')->nullable();
            $t->string('dibatalkan_oleh', 120)->nullable();
            $t->string('alasan_batal', 200)->nullable();
            $t->ulid('created_by')->nullable();
            $t->ulid('updated_by')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['wakil_user_id', 'mulai', 'sampai']);
            $t->index(['divisi', 'mulai', 'sampai']);
        });

        $s->table('hris_pengajuan_tahap', function (Blueprint $t): void {
            $t->string('mewakili_id', 64)->nullable();
            $t->string('mewakili', 120)->nullable();
        });
    }

    public function down(): void
    {
        $s = Schema::connection('core');
        $s->table('hris_pengajuan_tahap', function (Blueprint $t): void {
            $t->dropColumn(['mewakili_id', 'mewakili']);
        });
        $s->dropIfExists('hris_delegasi');
    }
};
