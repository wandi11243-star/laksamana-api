<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Overtime on a holiday date needs a dispensation. The filing carries the
 * flag so the Kepala Divisi and HR see it when they decide; approving the
 * filing is the dispensation. Existing rows are plain filings (false).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_lembur', function (Blueprint $t): void {
            $t->boolean('dispensasi')->default(false)->after('pra_setuju');
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('hris_lembur', function (Blueprint $t): void {
            $t->dropColumn('dispensasi');
        });
    }
};
