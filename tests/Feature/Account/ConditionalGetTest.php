<?php

/* api#397: v1 GET answers carry a body ETag and revalidate to an empty 304. */

it('answers 304 when If-None-Match matches the body etag', function () {
    $token = loginAs(officeUser('u-novi'));
    $first = $this->withToken($token)->getJson('/api/v1/me')->assertOk();
    $etag = $first->headers->get('ETag');
    expect($etag)->toStartWith('W/"')
        ->and($first->headers->get('Cache-Control'))->toContain('no-cache')->toContain('private')
        ->and($first->headers->get('Vary'))->toContain('Authorization');

    $again = $this->withToken($token)->withHeaders(['If-None-Match' => $etag])->getJson('/api/v1/me');
    $again->assertStatus(304);
    expect($again->getContent())->toBe('');

    $this->withToken($token)->withHeaders(['If-None-Match' => 'W/"lain"'])->getJson('/api/v1/me')->assertOk();
});

it('leaves version etags (If-Match) untouched', function () {
    $token = loginAs(officeUser('u-wandi'));
    $res = $this->withToken($token)->getJson('/api/v1/finance/invoices/settings')->assertOk();
    expect($res->headers->get('ETag'))->toBe('"'.$res->json('meta.version').'"');
});
