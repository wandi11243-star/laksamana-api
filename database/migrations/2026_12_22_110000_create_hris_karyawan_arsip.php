<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Last known name of a deleted employee. Slips, attendance and requests keep
 * the user id only, and the name lived on the Office User that the delete
 * removes, so history screens read the name from here instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->create('hris_karyawan_arsip', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('user_id', 64)->unique();
            $t->string('nama', 120);
            $t->string('divisi', 80)->nullable();
            $t->string('jabatan', 120)->nullable();
            $t->date('tanggal_keluar')->nullable();
            $t->string('alasan_keluar', 16)->nullable();
            $t->string('dihapus_oleh', 120)->default('');
            $t->ulid('created_by')->nullable();
            $t->ulid('updated_by')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('core')->dropIfExists('hris_karyawan_arsip');
    }
};
