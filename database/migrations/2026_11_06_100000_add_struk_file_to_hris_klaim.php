<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The receipt photo of a claim, on the private disk under hris-struk/. NULL on
 * rows filed before this column: only a file name was kept for those.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_klaim', function (Blueprint $t): void {
            $t->string('struk_path', 64)->nullable()->after('struk_nama');
            $t->string('struk_mime', 32)->nullable()->after('struk_path');
            $t->char('struk_sha256', 64)->nullable()->after('struk_mime');
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('hris_klaim', function (Blueprint $t): void {
            $t->dropColumn(['struk_path', 'struk_mime', 'struk_sha256']);
        });
    }
};
