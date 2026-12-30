<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A CV can be kept on the applicant list before any vacancy exists for it.
 * Such a row is always PRASELEKSI or ARSIP; entering the pipeline sets the vacancy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_lamaran', function (Blueprint $t): void {
            $t->char('lowongan_id', 26)->nullable()->change();
        });
    }

    /** Fails while rows without a vacancy exist, rather than dropping people. */
    public function down(): void
    {
        Schema::connection('core')->table('hris_lamaran', function (Blueprint $t): void {
            $t->char('lowongan_id', 26)->nullable(false)->change();
        });
    }
};
