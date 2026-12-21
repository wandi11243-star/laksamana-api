<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A manpower request can be paused (Dec 2026): ditunda_sejak is the moment the
 * pause began (epoch ms, null when running), jeda_hari the paused days already
 * banked. HR's clock does not run while paused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_permintaan_tenaga', function (Blueprint $t): void {
            $t->unsignedBigInteger('ditunda_sejak')->nullable();
            $t->string('ditunda_alasan', 255)->default('');
            $t->unsignedInteger('jeda_hari')->default(0);
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('hris_permintaan_tenaga', function (Blueprint $t): void {
            $t->dropColumn(['ditunda_sejak', 'ditunda_alasan', 'jeda_hari']);
        });
    }
};
