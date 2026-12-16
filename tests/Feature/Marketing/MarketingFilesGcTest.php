<?php

use App\Modules\Marketing\Services\MarketingFiles;
use App\Modules\Marketing\Services\MarketingSchema;
use App\Support\Modules;
use App\Support\RowSync;

/* api#395: files referenced only from the settings table (Galeri Venue) must survive GC. */

it('keeps files referenced from settings and trashes real orphans', function () {
    $dir = sys_get_temp_dir().'/mkt-gc-'.bin2hex(random_bytes(4));
    config(['laksamana.modules.marketing.data_dir' => $dir]);
    $files = new MarketingFiles;
    @mkdir($files->filesDir(), 0775, true);

    $venue = 'rc_'.bin2hex(random_bytes(8)).'.png';
    $orphan = 'rc_'.bin2hex(random_bytes(8)).'.png';
    $old = time() - 8 * 24 * 3600;
    foreach ([$venue, $orphan] as $f) {
        file_put_contents($files->filesDir().'/'.$f, 'x');
        touch($files->filesDir().'/'.$f, $old);
    }

    $db = Modules::db('marketing');
    $t = MarketingSchema::table('settings');
    $row = $db->selectOne("SELECT v FROM `$t` WHERE k = 'settings'");
    $settings = $row ? (json_decode((string) $row->v, true) ?: []) : [];
    $settings['venueGallery'] = [['key' => $venue, 'name' => 'venue.png']];
    RowSync::putSetting($db, 'settings', $settings, $t, MarketingSchema::onCore());

    expect($files->keysInUse())->toHaveKey($venue)->not->toHaveKey($orphan);
    $files->gc();

    expect(is_file($files->filesDir().'/'.$venue))->toBeTrue()
        ->and(is_file($files->filesDir().'/'.$orphan))->toBeFalse()
        ->and(is_file($files->trashDir().'/'.$orphan))->toBeTrue();
});

it('stores archive documents outside the folder the clean-ups scan', function () {
    $files = new MarketingFiles;
    config([
        'laksamana.modules.marketing.connection' => 'core',
        'laksamana.modules.marketing.data_dir' => sys_get_temp_dir().'/mkt-arsip-'.bin2hex(random_bytes(4)),
    ]);
    $r = $files->save(['dataBase64' => base64_encode('mou'), 'fileName' => 'MoU.docx', 'arsip' => true]);

    expect($r['key'])->toStartWith('ar_')->toEndWith('.docx')
        ->and(is_file($files->archiveDir().'/'.$r['key']))->toBeTrue()
        ->and($files->stream($r['key'])->getStatusCode())->toBe(200);
    touch($files->path($r['key']), time() - 8 * 24 * 3600);
    $files->gc();
    expect(is_file($files->path($r['key'])))->toBeTrue();
});

it('recognises every form a proof is stored in, shields it and brings it back from the trash', function () {
    $files = new MarketingFiles;
    config([
        'laksamana.modules.marketing.connection' => 'core',
        'laksamana.modules.marketing.data_dir' => sys_get_temp_dir().'/mkt-jaga-'.bin2hex(random_bytes(4)),
    ]);
    @mkdir($files->filesDir(), 0775, true);
    @mkdir($files->trashDir(), 0775, true);
    $key = fn () => 'rc_'.bin2hex(random_bytes(8)).'.jpg';
    [$vip, $url, $bare, $orphan] = [$key(), $key(), $key(), $key()];
    $old = time() - 30 * 24 * 3600;
    foreach ([$vip, $url, $orphan] as $k) {
        file_put_contents($files->path($k), 'x');
        touch($files->path($k), $old);
    }
    file_put_contents($files->trashDir().'/'.$bare, 'x');

    RowSync::putSetting(Modules::db('marketing'), 'uji-jaga', [
        ['bukti' => [['key' => $vip]]],
        ['payments' => [['receiptUrl' => 'https://api.test/api/v1/marketing/files/'.$url]]],
        ['detail' => ['dpBuktiUrl' => $bare]],
    ], MarketingSchema::table('settings'), true);

    expect($files->keepAlive())->toBe(['dijaga' => 3, 'dipulihkan' => 1]);
    clearstatcache();
    foreach ([$vip, $url, $bare] as $k) {
        expect(filemtime($files->path($k)))->toBeGreaterThan(time() - 60);
    }
    expect(filemtime($files->path($orphan)))->toBe($old);

    foreach ([$vip, $url, $bare] as $k) {
        touch($files->path($k), $old);
    }
    $files->gc();
    expect(is_file($files->path($url)))->toBeTrue()
        ->and(is_file($files->path($vip)))->toBeTrue()
        ->and(is_file($files->path($bare)))->toBeTrue()
        ->and(is_file($files->path($orphan)))->toBeFalse();
});
