<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->create('hris_roster_impor', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('operation_id', 64)->unique();
            $t->char('payload_hash', 64);
            $t->string('actor_id', 64);
            $t->string('actor_name', 120);
            $t->date('tanggal_dari');
            $t->date('tanggal_sampai');
            $t->string('status', 24)->default('PREVIEW');
            $t->json('source_rows');
            $t->json('mappings')->nullable();
            $t->json('issues')->nullable();
            $t->unsignedInteger('preview_version')->default(1);
            $t->char('preview_token', 64)->nullable();
            $t->json('receipt')->nullable();
            $t->ulid('simpan_id')->nullable();
            $t->ulid('undo_simpan_id')->nullable();
            $t->string('needs_review_reason', 255)->nullable();
            $t->ulid('created_by')->nullable();
            $t->ulid('updated_by')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['actor_id', 'created_at']);
            $t->index(['status', 'tanggal_dari', 'tanggal_sampai']);
        });

        Schema::connection('core')->create('hris_roster_impor_sel', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('impor_id')->constrained('hris_roster_impor')->cascadeOnDelete();
            $t->string('user_id', 64);
            $t->date('tanggal');
            $t->char('expected_hash', 64);
            $t->json('before_cell')->nullable();
            $t->json('target_cell');
            $t->string('divisi', 32)->default('');
            $t->string('sumber_kode', 32)->default('');
            $t->ulid('created_by')->nullable();
            $t->ulid('updated_by')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['impor_id', 'user_id', 'tanggal']);
            $t->index(['user_id', 'tanggal']);
        });

        Schema::connection('core')->create('hris_roster_impor_pemetaan', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('jenis', 12); // KARYAWAN | SHIFT
            $t->string('kunci_sumber', 64);
            $t->string('nilai_target', 64);
            $t->unsignedInteger('version')->default(1);
            $t->string('aktor_user_id', 64);
            $t->ulid('created_by')->nullable();
            $t->ulid('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['jenis', 'kunci_sumber']);
        });
    }

    public function down(): void
    {
        Schema::connection('core')->dropIfExists('hris_roster_impor_sel');
        Schema::connection('core')->dropIfExists('hris_roster_impor_pemetaan');
        Schema::connection('core')->dropIfExists('hris_roster_impor');
    }
};
