<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Finance checks the draft (K4): the run remembers who drafted the last
 * version (so that person cannot approve it) and carries the note Finance
 * wrote when returning it to HR. Both are plain strings because the
 * columns already store display names the same way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_payroll_run', function (Blueprint $t): void {
            $t->string('disusun_oleh_id', 64)->default('')->after('disetujui_finance_oleh');
            $t->string('catatan_finance', 255)->default('')->after('disusun_oleh_id');
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('hris_payroll_run', function (Blueprint $t): void {
            $t->dropColumn(['disusun_oleh_id', 'catatan_finance']);
        });
    }
};
