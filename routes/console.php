<?php

use App\Modules\Bd\Services\BdRecords;
use App\Modules\Event\Services\EventSelesaiOtomatis;
use App\Modules\Konten\Services\CampaignAnalytics;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// HRIS daily job (B2: PH for holiday work, PH expiry, CUTI catch-up from
// the old Jadwal panel). The cPanel cron `* * * * * php artisan schedule:run`
// drives this (docs/deploy.md); the job is idempotent, so a missed day
// backfills on the next run.
Schedule::command('hris:harian')->dailyAt('01:10')->timezone('Asia/Jakarta');

// Pekerja Harian attendance (#427 phase 2): automatic ALFA for a no-show and the
// forgotten-clock-out flag. Idempotent, and a no-op until absenDw.mulai is set.
Schedule::command('hris:dw-kehadiran')->everyFiveMinutes()->timezone('Asia/Jakarta')->withoutOverlapping();

Artisan::command('bd:mulai-task-berulang', function (BdRecords $records) {
    $records->startScheduledTasks();
})->purpose('Move scheduled recurring tasks to Doing');

// Hourly at :00, not a minute like 00:01: the production cron runs every 5 minutes, so other
// minutes never match. Idempotent; the midnight WIB run moves the day's tasks, later runs catch up.
Schedule::command('bd:mulai-task-berulang')->hourly()->timezone('Asia/Jakarta')->withoutOverlapping();

// Task Management "Reminder" agendas: push at H-1 09:00, the day 07:00 and
// 30 minutes before. Every 5 minutes (the production cron); each moment once.
Artisan::command('bd:agenda-reminder', function (BdAgendaReminder $reminder) {
    $this->info($reminder->jalankan().' notifikasi');
})->purpose('Send Task Management reminder notifications');
Schedule::command('bd:agenda-reminder')->everyFiveMinutes()->timezone('Asia/Jakarta')->withoutOverlapping();

// Event module: an Upcoming event whose date has passed becomes Event Done (owner request, Dec 2026).
Artisan::command('event:selesai-otomatis', function (EventSelesaiOtomatis $s) {
    $this->info($s->jalankan().' event ditandai Event Done');
})->purpose('Mark past Upcoming events as Event Done');
Schedule::command('event:selesai-otomatis')->everyFiveMinutes()->timezone('Asia/Jakarta')->withoutOverlapping();

// Google Review pull for Konten > Google Review and the Service Excellent
// "Cek Google". Without it the stored reviews were only as fresh as the last
// manual sync. The same call as the Sync button; every 3 hours because each
// Places request is billed by Google (Business Profile places skip Places).
Artisan::command('konten:google-sync', function (CampaignAnalytics $analytics) {
    $hasil = $analytics->googleSync();
    $this->info("{$hasil['jumlah']} ulasan ditarik");
    foreach ($hasil['galat'] as $galat) {
        $this->warn($galat);
    }
})->purpose('Pull Google reviews (Business Profile and Places)');

// At :00, which the 5-minute production cron matches.
Schedule::command('konten:google-sync')->everyThreeHours()->timezone('Asia/Jakarta')->withoutOverlapping();
