<?php

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    config(['laksamana.modules.konten.data_dir' => storage_path('framework/testing/konten-db')]);
});

const KI_PHOTO = 'data:image/png;base64,QUFBQUFB';

it('stubs state images while detail and legacy reads remain full', function () {
    $token = loginAs(officeUser('u-andry'));
    $content = $this->withToken($token)->postJson('/api/v1/konten/content', [
        'title' => 'Gambar state', 'refs' => [['t' => 'img', 'v' => KI_PHOTO, 'n' => 'a.png'], ['t' => 'link', 'v' => 'https://contoh.id']],
    ])->assertCreated()->json('data');
    $kol = $this->withToken($token)->postJson('/api/v1/konten/kols', ['name' => 'KOL gambar', 'rateImage' => KI_PHOTO])->assertCreated()->json('data');

    $state = $this->withToken($token)->getJson('/api/v1/konten/state')->assertOk()->json('data');
    $c = collect($state['content'])->firstWhere('id', $content['id']);
    $k = collect($state['kols'])->firstWhere('id', $kol['id']);
    expect($c['refs'][0])->toBe(['t' => 'img', 'n' => 'a.png', 'dipangkas' => true])
        ->and($c['refs'][1]['v'])->toBe('https://contoh.id')
        ->and($k['rateImage'])->toBe('')->and($k['rateImageDipangkas'])->toBeTrue();

    expect($this->withToken($token)->getJson('/api/v1/konten/content/'.$content['id'])->assertOk()->json('data.refs.0.v'))->toBe(KI_PHOTO)
        ->and($this->withToken($token)->getJson('/api/v1/konten/kols/'.$kol['id'])->assertOk()->json('data.rateImage'))->toBe(KI_PHOTO)
        ->and($this->get('/konten-api-mysql/api.php?action=getAll')->assertOk()->json('data.content'));
});

it('restores content image stubs for PUT and PATCH and retains new images', function () {
    $token = loginAs(officeUser('u-andry'));
    $row = $this->withToken($token)->postJson('/api/v1/konten/content', ['title' => 'Konten foto', 'refs' => [['t' => 'img', 'v' => KI_PHOTO, 'n' => 'a.png']]])->assertCreated()->json('data');
    $stub = $this->withToken($token)->getJson('/api/v1/konten/state')->assertOk()->json('data.content');
    $fromState = collect($stub)->firstWhere('id', $row['id']);
    $url = '/api/v1/konten/content/'.$row['id'];
    $this->withToken($token)->withHeader('If-Match', '"'.$row['updatedAt'].'"')->patchJson($url, $fromState)->assertOk();
    $current = $this->withToken($token)->getJson($url)->assertOk()->json('data');
    $current['refs'][] = ['t' => 'img', 'v' => 'data:image/png;base64,QkJC', 'n' => 'b.png'];
    $this->withToken($token)->withHeader('If-Match', '"'.$current['updatedAt'].'"')->putJson($url, $current)->assertOk();
    expect($this->withToken($token)->getJson($url)->json('data.refs'))->toHaveCount(2);
});

it('restores KOL rate images on PATCH', function () {
    $token = loginAs(officeUser('u-andry'));
    $row = $this->withToken($token)->postJson('/api/v1/konten/kols', ['name' => 'Rate foto', 'rateImage' => KI_PHOTO])->assertCreated()->json('data');
    $stub = collect($this->withToken($token)->getJson('/api/v1/konten/state')->assertOk()->json('data.kols'))->firstWhere('id', $row['id']);
    $this->withToken($token)->withHeader('If-Match', '"'.$row['updatedAt'].'"')->patchJson('/api/v1/konten/kols/'.$row['id'], $stub)->assertOk();
    expect($this->withToken($token)->getJson('/api/v1/konten/kols/'.$row['id'])->assertOk()->json('data.rateImage'))->toBe(KI_PHOTO);
});
