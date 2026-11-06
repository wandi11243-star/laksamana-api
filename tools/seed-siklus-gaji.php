<?php

/*
 * Fills a LOCAL throwaway core database with the fake payroll month for browser
 * checks. Refuses anything but 127.0.0.1 and a database named *_siklus.
 *
 *   DB_DATABASE=lakk5493_laksamana_core_siklus php tools/seed-siklus-gaji.php
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\SkenarioSiklusGaji;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$core = DB::connection('core');
if ($core->getConfig('host') !== '127.0.0.1' || ! str_ends_with((string) $core->getDatabaseName(), '_siklus')) {
    fwrite(STDERR, "Menolak: hanya untuk 127.0.0.1 dan database *_siklus.\n");
    exit(1);
}

$hasil = SkenarioSiklusGaji::pasang();
echo 'Masuk sebagai "HR Uji", PIN '.SkenarioSiklusGaji::PIN.'. Karyawan: '.implode(', ', array_keys($hasil['orang'])).".\n";
