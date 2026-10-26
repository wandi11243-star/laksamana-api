<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->create('hris_roster_status', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->char('bulan', 7);
            $table->ulid('divisi_id');
            $table->unsignedBigInteger('selesai_at')->nullable();
            $table->string('selesai_oleh_id', 64)->nullable();
            $table->string('selesai_oleh', 120)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['bulan', 'divisi_id']);
            $table->index('divisi_id');
        });
    }

    public function down(): void
    {
        Schema::connection('core')->dropIfExists('hris_roster_status');
    }
};
