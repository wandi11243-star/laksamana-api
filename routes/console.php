<?php

use App\Modules\Account\Services\AlarmPinLemah;
use App\Modules\Account\Services\KunciPinLemah;
use App\Modules\Bd\Services\BdAgendaReminder;
use App\Modules\Bd\Services\BdRecords;
use App\Modules\Event\Services\EventSelesaiOtomatis;
use App\Modules\Hris\Services\HrisEnkripsiDataPribadi;
use App\Modules\Hris\Services\HrisPengingatAbsen;
use App\Modules\Konten\Services\CampaignAnalytics;
use App\Modules\Marketing\Services\MarketingFiles;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Scheduled jobs run INSIDE `schedule:run`. Rumahweb disables `proc_open`, which
 * `Schedule::command` needs to start a process per job: from 2026-11-09 every job
 * threw while `schedule:run` still printed DONE. A non-zero exit code is thrown
 * so it reaches the log. Pinned by tests/Unit/ScheduleInProcessTest.php.
 */
$jalankan = fn (string $perintah) => Schedule::call(function () use ($perintah) {
    $kode = Artisan::call($perintah);
    if ($kode !== 0) {
        throw new RuntimeException("$perintah selesai dengan kode $kode: ".trim(Artisan::output()));
    }
})->name($perintah);

// HRIS daily job (B2: PH for holiday work, PH expiry, CUTI catch-up from
// the old Jadwal panel). The cPanel cron `* * * * * php artisan schedule:run`
// drives this (docs/deploy.md); the job is idempotent, so a missed day
// backfills on the next run.
$jalankan('hris:harian')->dailyAt('01:10')->timezone('Asia/Jakarta');

// Pekerja Harian attendance (#427 phase 2): automatic ALFA for a no-show and the
// forgotten-clock-out flag. Idempotent, and a no-op until absenDw.mulai is set.
$jalankan('hris:dw-kehadiran')->everyFiveMinutes()->timezone('Asia/Jakarta')->withoutOverlapping();

// Weak Office PINs (LM-SEC-006): lock an account still on 1111 & co. 7 days after it was asked
// to change (services.pin_lemah), and WhatsApp the owner a summary. --coba lists without locking.
Artisan::command('account:kunci-pin-lemah {--coba}', function (KunciPinLemah $kunci) {
    $h = $kunci->jalankan((bool) $this->option('coba'));
    $this->info(count($h['dikunci']).' dikunci, '.count($h['superadmin']).' superadmin, '.$h['menunggu'].' menunggu');
    if (! $this->option('coba') && ($h['dikunci'] || $h['superadmin'])) {
        AlarmPinLemah::kirim(KunciPinLemah::ringkasan($h));
    }
})->purpose('Lock accounts still on a weak PIN after the grace period');
$jalankan('account:kunci-pin-lemah')->dailyAt('01:30')->timezone('Asia/Jakarta')->withoutOverlapping();

// Employee personal data at rest (Dec 2026): encrypt NIK, addresses, bank account
// and NPWP still stored as plain text. A no-op until the columns are widened
// (docs/db/sql/enkripsi-data-pribadi-hris.sql), and for rows already encrypted.
Artisan::command('hris:enkripsi-data-pribadi', function (HrisEnkripsiDataPribadi $enkripsi) {
    foreach ($enkripsi->jalankan() as $kolom => $n) {
        $this->line("$kolom: $n");
    }
})->purpose('Encrypt employee personal data still stored as plain text');
$jalankan('hris:enkripsi-data-pribadi')->dailyAt('01:50')->timezone('Asia/Jakarta')->withoutOverlapping();

Artisan::command('bd:mulai-task-berulang', function (BdRecords $records) {
    $records->startScheduledTasks();
})->purpose('Move scheduled recurring tasks to Doing');

// Hourly at :00, not a minute like 00:01: the production cron runs every 5 minutes, so other
// minutes never match. Idempotent; the midnight WIB run moves the day's tasks, later runs catch up.
$jalankan('bd:mulai-task-berulang')->hourly()->timezone('Asia/Jakarta')->withoutOverlapping();

// Task Management "Reminder" agendas: push at H-1 09:00, the day 07:00 and
// 30 minutes before. Every 5 minutes (the production cron); each moment once.
Artisan::command('bd:agenda-reminder', function (BdAgendaReminder $reminder) {
    $this->info($reminder->jalankan().' notifikasi');
})->purpose('Send Task Management reminder notifications');
$jalankan('bd:agenda-reminder')->everyFiveMinutes()->timezone('Asia/Jakarta')->withoutOverlapping();

// HRIS push reminders: clock in from 15 minutes before a shift, clock out after it ends,
// staff and Pekerja Harian. Every 5 minutes (the production cron); each reminder once.
Artisan::command('hris:pengingat-absen', function (HrisPengingatAbsen $pengingat) {
    $this->info($pengingat->jalankan().' pengingat');
})->purpose('Push clock-in and clock-out reminders to the HRIS app');
$jalankan('hris:pengingat-absen')->everyFiveMinutes()->timezone('Asia/Jakarta')->withoutOverlapping();

// Event module: an Upcoming event whose date has passed becomes Event Done (owner request, Dec 2026).
Artisan::command('event:selesai-otomatis', function (EventSelesaiOtomatis $s) {
    $this->info($s->jalankan().' event ditandai Event Done');
})->purpose('Mark past Upcoming events as Event Done');
$jalankan('event:selesai-otomatis')->everyFiveMinutes()->timezone('Asia/Jakarta')->withoutOverlapping();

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
$jalankan('konten:google-sync')->everyThreeHours()->timezone('Asia/Jakarta')->withoutOverlapping();

// Marketing files in use (VIP and event DP proofs, Galeri Venue): the old office's clean-up
// trashes the ones it does not know after 7 days. Daily, and idempotent.
Artisan::command('marketing:jaga-berkas', function (MarketingFiles $files) {
    $h = $files->keepAlive();
    $this->info("{$h['dijaga']} berkas dijaga, {$h['dipulihkan']} dipulihkan dari sampah");
})->purpose('Keep Marketing files in use away from the old clean-up');
$jalankan('marketing:jaga-berkas')->dailyAt('02:00')->timezone('Asia/Jakarta')->withoutOverlapping();
