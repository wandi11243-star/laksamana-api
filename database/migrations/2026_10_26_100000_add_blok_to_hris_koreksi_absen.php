<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('hris_koreksi_absen', function (Blueprint $table): void {
            $table->unsignedTinyInteger('blok')->default(1)->after('arah');
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('hris_koreksi_absen', function (Blueprint $table): void {
            $table->dropColumn('blok');
        });
    }
};
