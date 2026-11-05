<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Balance-charged days of a CUTI/PH/IZIN request: calendar days minus the
 * person's scheduled days off and office holidays. `hari` stays the calendar
 * span because cancel/approve/cell loops walk every date. NULL on legacy rows
 * means "use hari".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_pengajuan', function (Blueprint $t): void {
            $t->unsignedInteger('hari_saldo')->nullable()->after('hari');
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('hris_pengajuan', function (Blueprint $t): void {
            $t->dropColumn('hari_saldo');
        });
    }
};
