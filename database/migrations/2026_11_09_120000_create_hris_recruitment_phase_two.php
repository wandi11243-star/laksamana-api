<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recruitment Phase 2 (ADR-0013): Kandidat is one person, Lamaran is that
 * person applying to one Lowongan. hris_pelamar stays untouched and unused.
 * Rows are hard-deleted on retention or request, so there is no soft delete.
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

        $s->create('hris_kandidat', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->string('nama', 120)->index();
            $t->text('hp');
            // Shared phone numbers are allowed (owner, 2026-11-09), so not unique.
            $t->char('hp_hash', 64)->index();
            $t->text('email')->nullable();
            $t->string('domisili', 120)->nullable();
            $t->string('catatan', 1000)->default('');
            $t->json('tag')->nullable();
            $t->string('sumber_awal', 16);
            $t->unsignedBigInteger('terakhir_aktif_at')->default(0)->index();
            $t->date('hapus_setelah')->nullable()->index();
            $tech($t);
        });

        $s->create('hris_lamaran', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->ulid('kandidat_id');
            $t->ulid('lowongan_id');
            $t->string('tahap', 16)->default('BARU');
            $t->string('sumber', 16);
            $t->string('catatan', 1000)->default('');
            $t->string('alasan_tolak', 120)->nullable();
            $t->string('alasan_catatan', 500)->default('');
            $t->string('cv_path', 190)->nullable();
            $t->string('cv_nama', 190)->nullable();
            $t->longText('teks_cv')->nullable();
            $t->unsignedBigInteger('diputus_at')->nullable();
            $tech($t);
            $t->unique(['kandidat_id', 'lowongan_id']);
            $t->index(['lowongan_id', 'tahap']);
            $t->foreign('kandidat_id')->references('id')->on('hris_kandidat')->restrictOnDelete();
            $t->foreign('lowongan_id')->references('id')->on('hris_lowongan')->restrictOnDelete();
        });

        $s->create('hris_lamaran_riwayat', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->ulid('lamaran_id');
            $t->string('dari', 16)->default('');
            $t->string('ke', 16);
            $t->string('alasan', 120)->default('');
            $t->string('catatan', 500)->default('');
            $t->string('oleh', 120);
            $t->unsignedBigInteger('waktu');
            $tech($t);
            $t->index(['lamaran_id', 'waktu']);
            $t->foreign('lamaran_id')->references('id')->on('hris_lamaran')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        $s = Schema::connection('core');
        $s->dropIfExists('hris_lamaran_riwayat');
        $s->dropIfExists('hris_lamaran');
        $s->dropIfExists('hris_kandidat');
    }
};
