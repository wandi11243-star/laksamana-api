<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The HRIS login of a Pekerja Harian (DW), issue #427 phase 1.
 *
 *   hris_dw_akun  one row per DW that can log in. A DW is NOT an Office User:
 *                 credentials live here, never in the shared `users` table the
 *                 old Office also reads. `dw_id` is the DW module's dw_pekerja
 *                 id (soft link, no FK: that table lives in the DW database and
 *                 is never altered). `login` is the DW's normalised phone
 *                 (08…), or `dw.<dwId>` when the phone is empty. `pin_hash` is a
 *                 bcrypt hash (Hash::make), never the PIN. `aktif` follows the
 *                 DW status. Sanctum tokens point at `id` (morph alias
 *                 `dw_akun`); HRIS code sees the principal as `dw:<dw_id>`.
 *                 Rows are never deleted: a removed or inactive DW is `aktif` 0.
 *
 * The staff login has no failed-attempt columns (it is rate limited per
 * IP+login in the cache), so none are added here: the DW login shares that limiter.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->create('hris_dw_akun', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('dw_id', 64)->unique();
            $t->string('login', 64)->unique();
            $t->string('pin_hash', 255);
            $t->boolean('aktif')->default(true);
            $t->string('dibuat_oleh', 120)->default('');
            $t->ulid('created_by')->nullable();
            $t->ulid('updated_by')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('core')->dropIfExists('hris_dw_akun');
    }
};
