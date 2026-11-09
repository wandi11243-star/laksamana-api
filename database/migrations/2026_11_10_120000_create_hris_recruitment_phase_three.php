<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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
        $s->create('hris_wawancara', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->ulid('lamaran_id');
            $t->string('jenis', 16);
            $t->unsignedBigInteger('mulai_at');
            $t->string('lokasi', 190);
            $t->string('yang_dibawa', 190)->default('');
            $t->string('status', 20)->default('TERJADWAL');
            $t->unsignedBigInteger('wa_dibuka_at')->nullable();
            $t->json('kriteria')->nullable();
            $t->string('catatan', 1000)->default('');
            $t->string('kesimpulan', 16)->nullable();
            $t->string('dinilai_oleh', 120)->nullable();
            $t->unsignedBigInteger('dinilai_at')->nullable();
            $t->string('batal_catatan', 500)->default('');
            $tech($t);
            $t->index(['lamaran_id', 'mulai_at']);
            $t->index(['status', 'mulai_at']);
            // Child recruitment records must not block candidate retention cleanup.
            $t->foreign('lamaran_id')->references('id')->on('hris_lamaran')->cascadeOnDelete();
        });
        $s->create('hris_penawaran', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->ulid('lamaran_id');
            $t->unsignedInteger('versi');
            $t->string('posisi', 120);
            $t->string('nomor_surat', 40)->nullable()->unique();
            $t->json('rincian')->nullable();
            $t->unsignedBigInteger('nominal');
            $t->string('satuan', 12);
            $t->date('tanggal_mulai');
            $t->string('catatan', 1000)->default('');
            $t->string('jawaban', 16)->default('MENUNGGU');
            $t->string('jawaban_catatan', 500)->default('');
            $t->unsignedBigInteger('jawaban_at')->nullable();
            $tech($t);
            $t->unique(['lamaran_id', 'versi']);
            // Child recruitment records must not block candidate retention cleanup.
            $t->foreign('lamaran_id')->references('id')->on('hris_lamaran')->cascadeOnDelete();
        });
        $s->table('hris_lamaran', function (Blueprint $t): void {
            $t->string('konversi', 24)->default('BELUM');
            $t->string('user_id', 64)->nullable();
            $t->ulid('onboarding_id')->nullable();
            $t->string('dw_pekerja_id', 64)->nullable();
            $t->json('konversi_langkah')->nullable();
        });
    }

    public function down(): void
    {
        $s = Schema::connection('core');
        $s->table('hris_lamaran', function (Blueprint $t): void {
            $t->dropColumn(['konversi', 'user_id', 'onboarding_id', 'dw_pekerja_id', 'konversi_langkah']);
        });
        $s->dropIfExists('hris_penawaran');
        $s->dropIfExists('hris_wawancara');
    }
};
