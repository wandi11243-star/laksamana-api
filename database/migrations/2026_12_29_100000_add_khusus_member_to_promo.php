<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* A program may be for reservation members only (docs/api/promo.md). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->table('promo', function (Blueprint $t): void {
            $t->boolean('khusus_member')->default(false)->after('gabung');
        });
    }

    public function down(): void
    {
        Schema::connection('core')->table('promo', function (Blueprint $t): void {
            $t->dropColumn('khusus_member');
        });
    }
};
