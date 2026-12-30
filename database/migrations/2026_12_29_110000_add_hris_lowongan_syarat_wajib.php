<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Must-have requirements of a vacancy, one per line, for HR only. "Analisa CV"
 * sets apart an applicant whose CV clearly fails one of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_lowongan', function (Blueprint $t): void {
            $t->text('syarat_wajib')->nullable()->after('kriteria');
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('hris_lowongan', function (Blueprint $t): void {
            $t->dropColumn('syarat_wajib');
        });
    }
};
