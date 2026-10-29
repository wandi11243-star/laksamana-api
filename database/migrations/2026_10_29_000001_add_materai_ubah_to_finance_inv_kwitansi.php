<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Invoice vertical slice: the `materai` flag (Finance is asked at issue time
 * whether the sheet needs a materai — a stamped sheet prints plain, with a
 * materai box and no digital signatures or stamp) and the `ubah` JSON
 * (Marketing's text overrides — Kepada, U.P, per-row Keterangan — on its
 * issued invoice). Port of finance-mysql/lib_invoice.php inv_pastikan_kolom
 * lines; the service also creates them from code for installs the migration
 * never reaches.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('core');
        $s->table('finance_inv_kwitansi', function (Blueprint $t): void {
            $t->boolean('materai')->default(false);
            $t->text('ubah')->nullable();
        });
    }

    public function down(): void
    {
        $s = Schema::connection('core');
        $s->table('finance_inv_kwitansi', function (Blueprint $t): void {
            $t->dropColumn(['materai', 'ubah']);
        });
    }
};
