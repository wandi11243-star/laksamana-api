<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Optional start date inside berlaku_bulan, for a package that changes mid-month
 * (training ends on the 21st, the contract starts on the 22nd). NULL keeps the
 * old meaning: the change pays in full from berlaku_bulan. Additive only; the
 * unique (user_id, berlaku_bulan) stays, so one change per person per month.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_gaji_perubahan', function (Blueprint $t): void {
            $t->date('berlaku_tanggal')->nullable()->after('berlaku_bulan');
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('hris_gaji_perubahan', function (Blueprint $t): void {
            $t->dropColumn('berlaku_tanggal');
        });
    }
};
