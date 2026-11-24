<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Cashier › Kelola Akses: the screens a Cashier admin closed for a crew
 * member, kept as one JSON document per module (`k` = 'cashier'):
 * {officeUserId: [closed screen keys]}.
 *
 * Kompas still runs on its legacy database in production, and that database
 * has no generic settings table (no runtime DDL on legacy tables), so the
 * document lives in core whichever storage the Kompas blob is on.
 * `version` counts writes; the wire version is the hash of the document.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('core')->create('kompas_akses_halaman', function (Blueprint $t): void {
            $t->string('k', 32)->primary();
            $t->longText('v');
            $t->bigInteger('updated_at')->default(0);
            $t->unsignedInteger('version')->default(1);
        });
    }

    public function down(): void
    {
        Schema::connection('core')->dropIfExists('kompas_akses_halaman');
    }
};
