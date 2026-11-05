<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Salary changes that start in a given month. A run reads the newest row whose
 * month has come, otherwise hris_gaji_struktur, so a raise never rewrites an
 * earlier month. Frozen slips keep their own figures either way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->create('hris_gaji_perubahan', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('user_id', 64);
            $t->char('berlaku_bulan', 7); // YYYY-MM
            $t->decimal('pokok', 15, 0)->default(0);
            $t->json('tunjangan')->nullable(); // same rows as hris_gaji_struktur
            $t->string('alasan', 255)->default('');
            $t->string('oleh', 120)->default('');
            $t->ulid('created_by')->nullable();
            $t->ulid('updated_by')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['user_id', 'berlaku_bulan']);
        });
    }

    public function down(): void
    {
        Schema::connection('core')->dropIfExists('hris_gaji_perubahan');
    }
};
