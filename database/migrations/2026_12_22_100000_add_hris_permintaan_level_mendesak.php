<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Manpower requests get a job level (CREW, STAFF, LEAD, MANAGER; null for old
 * rows) that sets the HR time target, and an urgent flag.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_permintaan_tenaga', function (Blueprint $t): void {
            $t->string('level', 16)->nullable();
            $t->boolean('mendesak')->default(false);
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('hris_permintaan_tenaga', function (Blueprint $t): void {
            $t->dropColumn(['level', 'mendesak']);
        });
    }
};
