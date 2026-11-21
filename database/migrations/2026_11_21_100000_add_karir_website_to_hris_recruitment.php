<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recruitment Phase 4: the public career website. Public copy on Divisi and
 * Lowongan, the form snapshot and idempotency key on Lamaran, and two new
 * tables: personal invitations and the consent trail. Consent and invitation
 * rows follow the Kandidat/Lamaran they belong to when retention deletes them.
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

        $s->table('hris_divisi', function (Blueprint $t): void {
            $t->string('karir_ringkas', 200)->nullable();
            $t->text('karir_deskripsi')->nullable();
        });

        $s->table('hris_lowongan', function (Blueprint $t): void {
            $t->string('slug', 140)->nullable()->unique();
            $t->string('kode_link', 12)->nullable();
            $t->string('tampil', 10)->default('WEBSITE');
            $t->text('tentang_peran')->nullable();
            $t->text('tanggung_jawab')->nullable();
            $t->text('kualifikasi_publik')->nullable();
            $t->json('waktu_kerja')->nullable();
            $t->unsignedTinyInteger('usia_min')->nullable();
        });

        $s->table('hris_lamaran', function (Blueprint $t): void {
            $t->string('asal', 30)->nullable();
            // No foreign key: the invitation row points back at the Lamaran (cascade), not the other way round.
            $t->ulid('undangan_id')->nullable()->index();
            $t->json('formulir')->nullable();
            $t->string('kunci_kirim', 64)->nullable()->unique();
            $t->boolean('nomor_sama')->default(false);
            $t->string('nomor_bukti', 12)->nullable()->unique();
        });

        $s->create('hris_karir_undangan', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->ulid('kandidat_id');
            $t->ulid('lowongan_id')->nullable();
            $t->ulid('lamaran_id')->nullable();
            $t->string('tujuan', 10);
            $t->char('token_hash', 64)->unique();
            $t->string('status', 10)->default('MENUNGGU');
            $t->string('dibuat_oleh', 120);
            $t->unsignedBigInteger('terpakai_at')->nullable();
            $t->unsignedBigInteger('dicabut_at')->nullable();
            $tech($t);
            $t->index(['kandidat_id', 'status']);
            $t->foreign('kandidat_id')->references('id')->on('hris_kandidat')->cascadeOnDelete();
            $t->foreign('lamaran_id')->references('id')->on('hris_lamaran')->cascadeOnDelete();
        });

        $s->create('hris_karir_persetujuan', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->ulid('lamaran_id');
            $t->ulid('kandidat_id');
            $t->string('jenis', 20);
            $t->unsignedInteger('versi');
            $t->text('teks');
            $t->boolean('setuju');
            $t->char('cv_sha256', 64)->nullable();
            $t->unsignedBigInteger('waktu');
            $t->char('ip_hash', 64)->nullable();
            $tech($t);
            $t->index(['lamaran_id', 'jenis']);
            $t->index(['kandidat_id', 'jenis', 'waktu']);
            $t->foreign('lamaran_id')->references('id')->on('hris_lamaran')->cascadeOnDelete();
            $t->foreign('kandidat_id')->references('id')->on('hris_kandidat')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        $s = Schema::connection('core');
        $s->dropIfExists('hris_karir_persetujuan');
        $s->dropIfExists('hris_karir_undangan');

        $s->table('hris_lamaran', function (Blueprint $t): void {
            $t->dropUnique(['nomor_bukti']);
            $t->dropUnique(['kunci_kirim']);
            $t->dropIndex(['undangan_id']);
            $t->dropColumn(['asal', 'undangan_id', 'formulir', 'kunci_kirim', 'nomor_sama', 'nomor_bukti']);
        });
        $s->table('hris_lowongan', function (Blueprint $t): void {
            $t->dropUnique(['slug']);
            $t->dropColumn(['slug', 'kode_link', 'tampil', 'tentang_peran', 'tanggung_jawab',
                'kualifikasi_publik', 'waktu_kerja', 'usia_min']);
        });
        $s->table('hris_divisi', function (Blueprint $t): void {
            $t->dropColumn(['karir_ringkas', 'karir_deskripsi']);
        });
    }
};
