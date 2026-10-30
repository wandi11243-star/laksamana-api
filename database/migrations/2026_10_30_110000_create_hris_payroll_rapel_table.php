<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Payroll rapel (Task 5): post-lock corrections of month N that pay out in
 * month N+1. One row per correction (multiple rows per user sum up); the
 * draft of the target month folds them into hadir['rapel']. A correction
 * whose target run is already TERKUNCI is refused — history is never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('core');

        $s->create('hris_payroll_rapel', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->char('bulan', 7); // target run month (YYYY-MM): the month AFTER the corrected one
            $t->string('user_id', 64);
            $t->decimal('selisih', 15, 0)->default(0); // signed rupiah: negative lowers the payout
            $t->string('alasan', 255)->default('');
            $t->ulid('created_by')->nullable();
            $t->ulid('updated_by')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['bulan', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('core')->dropIfExists('hris_payroll_rapel');
    }
};
