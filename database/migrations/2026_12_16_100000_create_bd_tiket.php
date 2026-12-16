<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Task Management › Tiket Sistem: complaints and change requests about the
 * system itself (owner request, Dec 2026). Greenfield, so it lives in core
 * whichever storage BD is on. `pelapor_id` is the office user id (no FK: the
 * account module may still run on its legacy database). Attachments are
 * references to BdFiles: [{key, name, mime, size}].
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->create('bd_tiket', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('judul', 160);
            $t->text('deskripsi')->nullable();
            $t->string('status', 20)->default('Baru');
            $t->json('files')->nullable();
            $t->string('pelapor_id', 64);
            $t->string('pelapor_nama', 120)->default('');
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['pelapor_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::connection('core')->dropIfExists('bd_tiket');
    }
};
