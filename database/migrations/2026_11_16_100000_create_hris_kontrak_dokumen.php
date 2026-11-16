<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Employee contracts and the personal document archive (F13).
 *
 *   hris_kontrak   one row per contract period of a Karyawan. Never deleted:
 *                  a wrong row is cancelled (dibatalkan_*) and stays visible.
 *                  The current row drives status_kerja / akhir_kontrak /
 *                  akhir_percobaan on hris_karyawan (synced by the service).
 *   hris_dokumen   KTP, KK, NPWP, ... files with an optional expiry date;
 *                  removal is soft (dihapus_*), the file stays on the disk.
 *
 * Files live on the private disk (hris-kontrak/, hris-dokumen/) under random
 * names; only the original name, type, size and sha256 are kept here.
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

        $s->create('hris_kontrak', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->string('user_id', 64);
            $t->string('jenis', 12); // PROBATION | PKWT | PKWTT | MAGANG
            $t->date('mulai');
            $t->date('akhir')->nullable(); // NULL only for PKWTT
            $t->string('keputusan', 12)->nullable(); // DIPERPANJANG | DIANGKAT | DIAKHIRI
            $t->dateTime('diputus_at')->nullable();
            $t->string('diputus_oleh', 120)->nullable();
            $t->text('catatan')->nullable(); // HR only
            $t->string('berkas_path', 64)->nullable();
            $t->string('berkas_nama', 255)->nullable();
            $t->string('berkas_mime', 32)->nullable();
            $t->char('berkas_sha256', 64)->nullable();
            $t->unsignedInteger('berkas_ukuran')->nullable();
            $t->string('dibuat_oleh', 120)->default('');
            $t->dateTime('dibatalkan_at')->nullable();
            $t->string('dibatalkan_oleh', 120)->nullable();
            $t->string('alasan_batal', 255)->nullable();
            $tech($t);
            $t->index(['user_id', 'mulai']);
        });

        $s->create('hris_dokumen', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->string('user_id', 64);
            $t->string('kategori', 12); // KTP | KK | NPWP | BPJS | IJAZAH | SERTIFIKAT | LAINNYA
            $t->string('judul', 120);
            $t->date('berlaku_sampai')->nullable();
            $t->text('catatan')->nullable();
            $t->string('berkas_path', 64);
            $t->string('berkas_nama', 255);
            $t->string('berkas_mime', 32);
            $t->char('berkas_sha256', 64);
            $t->unsignedInteger('berkas_ukuran');
            $t->string('diunggah_oleh', 120)->default('');
            $t->dateTime('dihapus_at')->nullable();
            $t->string('dihapus_oleh', 120)->nullable();
            $tech($t);
            $t->index('user_id');
            $t->index('berlaku_sampai');
        });
    }

    public function down(): void
    {
        $s = Schema::connection('core');
        $s->dropIfExists('hris_dokumen');
        $s->dropIfExists('hris_kontrak');
    }
};
