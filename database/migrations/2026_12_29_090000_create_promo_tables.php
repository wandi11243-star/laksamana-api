<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Promo & Voucher in core (docs/api/promo.md). Greenfield: no legacy backend,
 * no importer. Follows ADR-0007 (whole rupiah, UTC instants, one `version`).
 *
 * One rule is broken on purpose: people are stored as the Office user key
 * (`*_user`, the key auth:sanctum returns) with no foreign key to `user`,
 * because identity is not on core everywhere yet and a voucher record must
 * always say who did it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('core');

        $tech = function (Blueprint $t): void {
            $t->string('created_by_user', 64)->nullable();
            $t->string('updated_by_user', 64)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        };

        $s->create('promo_mitra', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->string('nama', 120)->unique();
            $t->string('tipe', 40);
            $t->string('pic', 120)->default('');
            $t->string('hp', 32)->default('');
            $t->text('catatan')->nullable();
            $tech($t);
        });

        $s->create('promo', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->string('nomor', 20)->unique();
            $t->string('nama', 190);
            $t->string('ringkas', 255)->default('');
            $t->string('jenis', 16);
            $t->string('status', 16)->index();
            // bumped when a change the team must read again is applied
            $t->unsignedInteger('versi_baca')->default(1);
            $t->string('ubah', 190)->default('');

            $t->string('manfaat_tipe', 16);
            $t->decimal('manfaat_nilai', 15, 0)->nullable();
            $t->decimal('manfaat_maks', 15, 0)->nullable();
            $t->string('manfaat_item', 190)->default('');
            $t->unsignedInteger('beli')->default(1);
            $t->unsignedInteger('dapat')->default(1);
            $t->unsignedInteger('qty')->default(1);
            $t->decimal('harga_normal', 15, 0)->nullable();
            $t->decimal('hpp', 15, 0)->nullable();

            $t->date('mulai')->nullable();
            $t->date('selesai')->nullable();
            $t->decimal('min_belanja', 15, 0)->nullable();
            $t->string('jam_mulai', 5)->nullable();
            $t->string('jam_selesai', 5)->nullable();
            $t->unsignedSmallInteger('ultah_hari')->nullable();
            $t->string('bukti', 190)->default('');
            $t->boolean('gabung')->default(false);
            $t->text('catatan')->nullable();
            // small open lists, never filtered or joined in SQL
            $t->json('hari');
            $t->json('kanal');
            $t->json('kecuali');
            $t->json('divisi');
            $t->json('instruksi');

            $t->unsignedInteger('kuota_total')->nullable();
            $t->unsignedInteger('kuota_hari')->nullable();
            $t->unsignedInteger('kuota_orang')->nullable();
            $t->string('kode_mode', 8);
            $t->string('kode_umum', 40)->default('')->index();
            $t->string('awalan', 8)->default('');

            $t->foreignUlid('mitra_id')->nullable()->constrained('promo_mitra')->restrictOnDelete();
            $t->string('event_nama', 190)->default('');
            $t->date('event_tgl')->nullable();
            $t->string('event_lokasi', 190)->default('');
            $t->boolean('publik')->default(true);
            $t->string('pic_user', 64)->nullable();

            // a change waiting for Manajemen: the whole proposed form, applied or dropped as one
            $t->json('revisi')->nullable();
            $t->string('tolak_user', 64)->nullable();
            $t->string('tolak_teks', 500)->nullable();
            $t->string('disetujui_user', 64)->nullable();
            $t->timestamp('diajukan_at')->nullable();
            $t->timestamp('disetujui_at')->nullable();
            $tech($t);
        });

        $s->create('promo_imbalan', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('promo_id')->constrained('promo')->cascadeOnDelete();
            $t->string('teks', 255);
            $t->boolean('diterima')->default(false);
            $t->unsignedInteger('urutan')->default(0);
        });

        $s->create('promo_voucher', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('promo_id')->constrained('promo')->cascadeOnDelete();
            $t->string('kode', 20);
            $t->string('kode_norm', 20)->unique();
            $t->string('status', 8)->default('siap');
            $t->string('diberikan_ke', 120)->default('');
            $t->timestamp('dipakai_at')->nullable();
            $t->timestamps();
            $t->index(['promo_id', 'status']);
        });

        $s->create('promo_pemakaian', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('promo_id')->constrained('promo')->restrictOnDelete();
            $t->foreignUlid('voucher_id')->nullable()->constrained('promo_voucher')->restrictOnDelete();
            $t->date('tanggal_bisnis')->index();
            $t->timestamp('waktu');
            $t->string('bill', 40);
            $t->string('kanal', 12);
            $t->string('nama', 120)->default('');
            $t->string('hp', 20)->default('')->index();
            $t->decimal('subtotal', 15, 0)->default(0);
            $t->decimal('potongan', 15, 0)->default(0);
            $t->decimal('hpp', 15, 0)->default(0);
            $t->string('kasir_user', 64);
            $t->string('kasir_nama', 120);
            $t->timestamp('batal_at')->nullable();
            $t->string('batal_user', 64)->nullable();
            $t->string('batal_alasan', 255)->nullable();
            $t->timestamps();
            $t->index(['promo_id', 'batal_at']);
            $t->index(['bill', 'tanggal_bisnis']);
        });

        $s->create('promo_baca', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('promo_id')->constrained('promo')->cascadeOnDelete();
            $t->string('user_key', 64);
            $t->unsignedInteger('versi_baca');
            $t->timestamp('waktu');
            $t->unique(['promo_id', 'user_key']);
        });

        $s->create('promo_riwayat', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('promo_id')->constrained('promo')->cascadeOnDelete();
            $t->string('user_key', 64);
            $t->string('user_nama', 120);
            $t->string('teks', 500);
            $t->timestamp('waktu');
            $t->index(['promo_id', 'waktu']);
        });

        $s->create('promo_anggota', function (Blueprint $t) use ($tech): void {
            $t->ulid('id')->primary();
            $t->string('user_key', 64)->unique();
            $t->string('jabatan', 120)->default('');
            $t->string('peran', 12);
            $t->json('divisi');
            $tech($t);
        });

        $s->create('promo_hari_spesial', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('nama', 120);
            $t->date('tanggal');
            $t->boolean('tahunan')->default(false);
            $t->timestamps();
        });

        // one row, id 1
        $s->create('promo_pengaturan', function (Blueprint $t): void {
            $t->unsignedTinyInteger('id')->primary();
            $t->unsignedSmallInteger('batas_persen')->default(25);
            $t->decimal('batas_biaya', 15, 0)->default(2000000);
            $t->boolean('sponsor_setuju')->default(true);
            $t->unsignedSmallInteger('ingat_hari')->default(3);
            $t->unsignedSmallInteger('ingat_kuota')->default(20);
            $t->decimal('rata_bill', 15, 0)->default(75000);
            $t->timestamps();
        });

        $db = DB::connection('core');
        foreach ([
            'promo' => [
                "jenis IN ('promo','ultah','hari','voucher','sponsor','partner','loyalty')",
                "status IN ('draft','ajukan','terbit','jeda','stop')",
                "manfaat_tipe IN ('persen','potong','gratis','bxgy','paket','poin')",
                "kode_mode IN ('tanpa','umum','unik')",
            ],
            'promo_voucher' => ["status IN ('siap','bagi','pakai','batal')"],
            'promo_anggota' => ["peran IN ('manajemen','marketing','spv','kasir','host','finance','kru')"],
        ] as $table => $checks) {
            foreach ($checks as $i => $check) {
                $db->statement("ALTER TABLE {$table} ADD CONSTRAINT chk_{$table}_{$i} CHECK ({$check})");
            }
        }
    }

    public function down(): void
    {
        $s = Schema::connection('core');
        foreach (['promo_pengaturan', 'promo_hari_spesial', 'promo_anggota', 'promo_riwayat', 'promo_baca',
            'promo_pemakaian', 'promo_voucher', 'promo_imbalan', 'promo', 'promo_mitra'] as $table) {
            $s->dropIfExists($table);
        }
    }
};
