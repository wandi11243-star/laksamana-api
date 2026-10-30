<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Payroll run draft inputs (Task 5): the approved numbers must freeze
 * exactly what finance approved, so the run row carries its own canonical
 * draft inputs (per-line attendance, THR feast day). kunci recomputes from
 * these stored inputs and refuses on a sidik drift.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_payroll_run', function (Blueprint $t): void {
            $t->json('masukan')->nullable()->after('sidik_draf');
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('hris_payroll_run', function (Blueprint $t): void {
            $t->dropColumn('masukan');
        });
    }
};
