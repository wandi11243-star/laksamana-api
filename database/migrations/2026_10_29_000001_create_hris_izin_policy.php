<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Per-division leave policy: one policy row per (divisi × jenis), ordered
 * tahap rows, and the frozen per-request snapshot (hris_pengajuan_tahap).
 * Snapshots keep running requests on the old chain when the policy changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('core');

        $tech = function (Blueprint $t): void {
            $t->ulid('created_by')->nullable();
            $t->ulid('updated_by')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        };

        $s->create('hris_izin_policy', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->string('divisi_id', 64)->nullable(); // null = default for every division
            $t->string('jenis', 8); // CUTI | PH | IZIN
            $t->string('nama', 120)->default('');
            $t->boolean('aktif')->default(true);
            $t->integer('prioritas')->default(0);
            $tech($t);
            $t->index(['jenis', 'aktif']);
            $t->index(['divisi_id', 'jenis']);
        });

        $s->create('hris_izin_tahap', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->ulid('policy_id');
            $t->integer('urutan')->default(1);
            $t->string('peran', 24); // ATASAN_LANGSUNG | KEPALA_DIVISI | HR | FINANCE | ORANG_TERTENTU
            $t->string('aturan', 24)->default('SATU_CUKUP'); // SATU_CUKUP | SEMUA_HARUS_SETUJU
            $t->integer('min_hari')->nullable(); // null = every length; else applies when hari >= min_hari
            $t->string('orang_user_id', 64)->nullable(); // only for ORANG_TERTENTU
            $tech($t);
            $t->foreign('policy_id')->references('id')->on('hris_izin_policy')->cascadeOnDelete();
            $t->index(['policy_id', 'urutan']);
        });

        $s->create('hris_pengajuan_tahap', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->ulid('pengajuan_id');
            $t->integer('urutan')->default(1);
            $t->string('peran', 24);
            $t->string('aturan', 24)->default('SATU_CUKUP');
            $t->string('status', 16)->default('MENUNGGU'); // MENUNGGU | DISETUJUI | DITOLAK
            $t->string('oleh_id', 64)->default('');
            $t->string('nota', 255)->default('');
            $t->string('orang_user_id', 64)->nullable(); // frozen decider for ORANG_TERTENTU
            $t->bigInteger('diputus_at')->default(0);
            $tech($t);
            $t->foreign('pengajuan_id')->references('id')->on('hris_pengajuan')->cascadeOnDelete();
            $t->index(['pengajuan_id', 'urutan']);
        });
    }

    public function down(): void
    {
        $s = Schema::connection('core');
        foreach (['hris_pengajuan_tahap', 'hris_izin_tahap', 'hris_izin_policy'] as $table) {
            $s->dropIfExists($table);
        }
    }
};
