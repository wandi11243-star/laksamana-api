<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Parallel payroll approval: HR, Finance and the owner each approve the
 * current draft in any order and the third approval locks the run. Finance
 * already has setuju_finance / disetujui_finance_oleh (kept as is, so an
 * in-flight REVIEW run keeps its approval); HR and the owner get the same
 * pair of "who" + "when". All nullable: an empty column means "not approved".
 * Times are plain timestamps like the table's created_at/updated_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_payroll_run', function (Blueprint $t): void {
            $t->timestamp('setuju_finance_at')->nullable()->after('disetujui_finance_oleh');
            $t->string('setuju_hr_oleh', 120)->nullable()->after('setuju_finance_at');
            $t->timestamp('setuju_hr_at')->nullable()->after('setuju_hr_oleh');
            $t->string('setuju_owner_oleh', 120)->nullable()->after('setuju_hr_at');
            $t->timestamp('setuju_owner_at')->nullable()->after('setuju_owner_oleh');
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('hris_payroll_run', function (Blueprint $t): void {
            $t->dropColumn(['setuju_finance_at', 'setuju_hr_oleh', 'setuju_hr_at',
                'setuju_owner_oleh', 'setuju_owner_at']);
        });
    }
};
