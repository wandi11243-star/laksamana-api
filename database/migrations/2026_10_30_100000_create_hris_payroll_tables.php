<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * HRIS payroll on core (P4): salary structures, overtime, claims, monthly
 * runs with frozen slips, and yearly tax/BPJS rate rows.
 *
 * Greenfield — docs/modules/hris.md (Payroll P1–P2). Money is whole rupiah
 * (ADR-0007: DECIMAL(15,0)); rupiah floors and 0–100 percent caps are
 * enforced in the service, not the DB. Idempotency keys follow the
 * hris_pengajuan precedent: optional, scoped per filer, NULLs never
 * collide. Run/slip rows are append-only; HrisPeriodeKunci guards the
 * locked month.
 *
 *   hris_payroll_pengaturan  versioned payroll settings (UMP, calendar, …)
 *   hris_gaji_struktur       one salary structure per user
 *   hris_lembur              overtime filings (kepala → HR approval stages)
 *   hris_klaim               reimbursement claims
 *   hris_payroll_run         one draft/review/locked run per month
 *   hris_payroll_slip        frozen per-user snapshot rows of a run
 *   hris_pajak_ter           yearly PPh-21 TER bracket rows (DJP)
 *   hris_bpjs_tarif          yearly BPJS contribution rate rows
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('core');

        $tech = function (Blueprint $t): void {
            $t->ulid('created_by')->nullable();
            $t->ulid('updated_by')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        };
        // Whole rupiah, never floats (ADR-0007).
        $rp = fn (Blueprint $t, string $col) => $t->decimal($col, 15, 0)->default(0);

        $s->create('hris_payroll_pengaturan', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->unsignedInteger('versi')->unique();
            $t->json('isi'); // versioned settings document
            $tech($t);
        });

        $s->create('hris_gaji_struktur', function (Blueprint $t) use ($tech, $rp): void {
            $t->ulid('id')->primary();
            $t->string('user_id', 64)->unique();
            $rp($t, 'pokok');
            $t->json('tunjangan')->nullable(); // [{nama, nominal, kena_pajak, kena_bpjs}]
            $t->string('bank_nama', 64)->default('');
            $t->string('bank_no', 64)->default('');
            $t->string('npwp', 32)->default('');
            $t->string('ptkp', 8)->default('TK/0');
            $t->boolean('probation')->default(false);
            $tech($t);
        });

        $s->create('hris_lembur', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->string('user_id', 64);
            $t->date('tanggal');
            $t->string('mulai', 5)->default(''); // HH:MM
            $t->string('selesai', 5)->default(''); // HH:MM
            $t->decimal('jam', 5, 2)->default(0);
            $t->string('alasan', 255)->default('');
            $t->boolean('pra_setuju')->default(false);
            $t->string('status', 24)->default('DIAJUKAN'); // DIAJUKAN | DISETUJUI_KEPALA | DISETUJUI_HR | DITOLAK
            $t->string('disetujui_kepala_oleh', 120)->default('');
            $t->string('disetujui_hr_oleh', 120)->default('');
            $t->string('idempotency_key', 64)->nullable();
            $tech($t);
            $t->unique(['user_id', 'idempotency_key']);
            $t->index(['user_id', 'tanggal']);
        });

        $s->create('hris_klaim', function (Blueprint $t) use ($tech, $rp): void {
            $t->ulid('id')->primary();
            $t->string('user_id', 64);
            $t->string('kategori', 64)->default('');
            $rp($t, 'nominal');
            $t->string('struk_nama', 255)->default('');
            $t->date('tanggal');
            $t->string('status', 16)->default('DIAJUKAN'); // DIAJUKAN | DISETUJUI | DITOLAK
            $t->string('idempotency_key', 64)->nullable();
            $tech($t);
            $t->unique(['user_id', 'idempotency_key']);
            $t->index(['user_id', 'tanggal']);
        });

        $s->create('hris_payroll_run', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->char('bulan', 7)->unique(); // YYYY-MM
            $t->string('status', 16)->default('DRAF'); // DRAF | REVIEW | TERKUNCI
            $t->string('sidik_draf', 64)->default(''); // draft fingerprint
            $t->boolean('setuju_finance')->default(false);
            $t->string('disetujui_finance_oleh', 120)->default('');
            $t->string('kunci_oleh', 120)->default('');
            $tech($t);
        });

        $s->create('hris_payroll_slip', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('run_id')->constrained('hris_payroll_run')->cascadeOnDelete();
            $t->string('user_id', 64);
            $t->json('isi'); // frozen slip snapshot
            $tech($t);
            $t->unique(['run_id', 'user_id']);
            $t->index(['user_id']);
        });

        $s->create('hris_pajak_ter', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->unsignedSmallInteger('tahun')->unique();
            $t->json('baris'); // TER bracket rows for the year
            $tech($t);
        });

        $s->create('hris_bpjs_tarif', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->unsignedSmallInteger('tahun')->unique();
            $t->json('baris'); // contribution rate rows for the year
            $tech($t);
        });
    }

    public function down(): void
    {
        $s = Schema::connection('core');
        foreach (['hris_bpjs_tarif', 'hris_pajak_ter', 'hris_payroll_slip', 'hris_payroll_run',
            'hris_klaim', 'hris_lembur', 'hris_gaji_struktur', 'hris_payroll_pengaturan'] as $table) {
            $s->dropIfExists($table);
        }
    }
};
