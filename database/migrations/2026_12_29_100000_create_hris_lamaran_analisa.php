<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AI reading of a CV that HR asked for on the "Analisa CV" page (Dec 2026).
 * One row per Lamaran for what the CV says, and one row per vacancy it was
 * compared with. Both go with their Lamaran, so retention deletes them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->create('hris_lamaran_analisa', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->ulid('lamaran_id')->unique();
            $t->json('hasil');
            $t->char('sidik', 64);
            $t->string('model', 60);
            $t->string('versi_prompt', 20);
            $t->string('oleh', 120);
            $t->unsignedBigInteger('waktu');
            $this->jejak($t);
            $t->foreign('lamaran_id')->references('id')->on('hris_lamaran')->cascadeOnDelete();
        });
        Schema::connection('core')->create('hris_lamaran_analisa_cocok', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->ulid('analisa_id');
            $t->ulid('lowongan_id');
            $t->string('kelompok', 16);
            $t->unsignedTinyInteger('skor');
            $t->json('kriteria');
            $t->char('sidik', 64);
            $this->jejak($t);
            $t->unique(['analisa_id', 'lowongan_id'], 'hris_analisa_cocok_unik');
            $t->index(['lowongan_id', 'skor'], 'hris_analisa_cocok_skor');
            $t->foreign('analisa_id')->references('id')->on('hris_lamaran_analisa')->cascadeOnDelete();
            $t->foreign('lowongan_id')->references('id')->on('hris_lowongan')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('core')->dropIfExists('hris_lamaran_analisa_cocok');
        Schema::connection('core')->dropIfExists('hris_lamaran_analisa');
    }

    private function jejak(Blueprint $t): void
    {
        $t->ulid('created_by')->nullable();
        $t->ulid('updated_by')->nullable();
        $t->unsignedInteger('version')->default(1);
        $t->timestamps();
    }
};
