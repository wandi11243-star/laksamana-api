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
