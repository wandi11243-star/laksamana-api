<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Tiket Sistem: labels on a card (owner request, Dec 2026), a list of
 * BdTiket::LABEL values. Run it before deploying the code that writes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('bd_tiket', function (Blueprint $t): void {
            $t->json('label')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('bd_tiket', function (Blueprint $t): void {
            $t->dropColumn('label');
        });
    }
};
