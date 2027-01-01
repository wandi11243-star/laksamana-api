<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the quick screening of a vacancy looks for (HrisSaringCepat): keywords,
 * lowest education, city, and whether living there is required. HR only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_lowongan', function (Blueprint $t): void {
            $t->json('saring')->nullable()->after('syarat_wajib');
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('hris_lowongan', function (Blueprint $t): void {
            $t->dropColumn('saring');
        });
    }
};
