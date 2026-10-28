<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Idempotency keys for CUTI/PH/IZIN requests: a retried POST replays the
 * first row instead of filing a duplicate. The key is optional (old
 * clients send none) and scoped per filer: UNIQUE(user_id, idempotency_key).
 * MySQL treats NULLs as distinct in a UNIQUE index, so unkeyed rows never
 * collide with each other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_pengajuan', function (Blueprint $t): void {
            $t->string('idempotency_key', 64)->nullable()->after('hrd_nota');
            $t->unique(['user_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('hris_pengajuan', function (Blueprint $t): void {
            $t->dropUnique(['user_id', 'idempotency_key']);
            $t->dropColumn('idempotency_key');
        });
    }
};
