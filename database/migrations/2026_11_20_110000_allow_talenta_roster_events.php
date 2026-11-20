<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::connection('core')->statement('ALTER TABLE `hris_roster_event` DROP CONSTRAINT `hris_roster_event_chk_0`');
        DB::connection('core')->statement(
            'ALTER TABLE `hris_roster_event` ADD CONSTRAINT `hris_roster_event_chk_0` '
            ."CHECK (sumber IN ('UBAH_SHIFT','PENGAJUAN','EDIT_MANUAL','SISTEM','IMPOR_TALENTA'))"
        );
    }

    public function down(): void
    {
        DB::connection('core')->statement('ALTER TABLE `hris_roster_event` DROP CONSTRAINT `hris_roster_event_chk_0`');
        DB::connection('core')->statement(
            'ALTER TABLE `hris_roster_event` ADD CONSTRAINT `hris_roster_event_chk_0` '
            ."CHECK (sumber IN ('UBAH_SHIFT','PENGAJUAN','EDIT_MANUAL','SISTEM'))"
        );
    }
};
