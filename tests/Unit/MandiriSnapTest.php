<?php

use App\Modules\Pembayaran\Services\MandiriSnap;
use App\Modules\Pembayaran\Services\SnapSignature;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/*
 * Mandiri SNAP QRIS: signatures, the payment-notification callback and the
 * outbound QR generate. No database and no network: keys are generated per
 * run, Mandiri and n8n are faked.
 */
uses(LaravelTestCase::class);

const SNAP_NOTIFY_PATH = '/snap/v1.0/qr/qr-mpm-notify';
const SNAP_FORWARD_URL = 'https://n8n.example.test/webhook/mandiri-lunas';

/** @return array{private:string, public:string} */
function snapKeyPair(): array
{
    $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($k, $private);

    return ['private' => $private, 'public' => openssl_pkey_get_details($k)['key']];
}

function snapTempFile(string $content): string
{
    $path = tempnam(sys_get_temp_dir(), 'snap');
    file_put_contents($path, $content);

    return $path;
}

beforeEach(function () {
    $this->bank = snapKeyPair();
    $this->ours = snapKeyPair();
    config([
        'snap.mandiri.enabled' => true,
        'snap.mandiri.base_url' => 'https://mandiri.example.test',
        'snap.mandiri.client_id' => 'LAKSAMANA',
        'snap.mandiri.client_secret' => 'rahasia-uji',
        'snap.mandiri.partner_id' => 'P123',
        'snap.mandiri.channel_id' => '95221',
        'snap.mandiri.merchant_id' => 'M001',
        'snap.mandiri.private_key_path' => snapTempFile($this->ours['private']),
        'snap.mandiri.bank_public_key_path' => snapTempFile($this->bank['public']),
        'snap.mandiri.notify_signature' => 'asymmetric',
        'snap.mandiri.forward_url' => SNAP_FORWARD_URL,
        'snap.mandiri.forward_token' => 'token-n8n',
    ]);
});

function snapNotifyBody(string $ref = 'A1B2C3', string $status = '00'): string
{
    return json_encode([
        'originalReferenceNo' => $ref,
        'originalPartnerReferenceNo' => 'wa-459-20261205-1930-p4',
        'latestTransactionStatus' => $status,
        'transactionStatusDesc' => 'Success',
        'amount' => ['value' => '200000.00', 'currency' => 'IDR'],
    ]);
}

function snapNotify(string $body, ?string $privateKey = null, ?string $ts = null): TestResponse
{
    $ts ??= SnapSignature::timestamp();
    $sig = SnapSignature::rsaSign($privateKey ?? test()->bank['private'], SnapSignature::asymmetricStringToSign('POST', SNAP_NOTIFY_PATH, $body, $ts));

    return test()->call('POST', SNAP_NOTIFY_PATH, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_TIMESTAMP' => $ts,
        'HTTP_X_SIGNATURE' => $sig,
    ], $body);
}

it('signs and verifies with RSA, and rejects a tampered string', function () {
    $sig = SnapSignature::rsaSign($this->ours['private'], 'LAKSAMANA|2026-12-09T17:00:00+07:00');

    expect(SnapSignature::rsaVerify($this->ours['public'], 'LAKSAMANA|2026-12-09T17:00:00+07:00', $sig))->toBeTrue()
        ->and(SnapSignature::rsaVerify($this->ours['public'], 'LAKSAMANA|2026-12-09T17:00:01+07:00', $sig))->toBeFalse()
        ->and(SnapSignature::rsaVerify($this->bank['public'], 'LAKSAMANA|2026-12-09T17:00:00+07:00', $sig))->toBeFalse();
});

it('builds the SNAP strings to sign from the minified body', function () {
    $pretty = "{\n  \"a\": 1,\n  \"b\": \"x/y\"\n}";
    $hash = hash('sha256', '{"a":1,"b":"x/y"}');

    expect(SnapSignature::tokenStringToSign('C1', 'T'))->toBe('C1|T')
        ->and(SnapSignature::asymmetricStringToSign('post', '/p', $pretty, 'T'))->toBe("POST:/p:$hash:T")
        ->and(SnapSignature::symmetricStringToSign('POST', '/p', 'tok', '', 'T'))->toBe('POST:/p:tok:'.hash('sha256', '').':T')
        ->and(SnapSignature::hmacVerify('k', 'abc', SnapSignature::hmac('k', 'abc')))->toBeTrue()
        ->and(SnapSignature::hmacVerify('k', 'abc', SnapSignature::hmac('other', 'abc')))->toBeFalse();
});

it('accepts a signed paid notification and hands it to n8n once', function () {
    Http::fake([SNAP_FORWARD_URL => Http::response(['ok' => true])]);

    snapNotify(snapNotifyBody())->assertOk()->assertJson(['responseCode' => '2005200']);
    // Mandiri may repeat the same notification: answered OK, not forwarded again.
    snapNotify(snapNotifyBody())->assertOk()->assertJson(['responseCode' => '2005200']);

    Http::assertSentCount(1);
    Http::assertSent(fn (ClientRequest $r) => $r->url() === SNAP_FORWARD_URL
        && $r->header('X-Laksamana-Token')[0] === 'token-n8n'
        && $r['paid'] === true
        && $r['amount'] === 200000
        && $r['partnerReferenceNo'] === 'wa-459-20261205-1930-p4');
});

it('refuses a notification signed with another key', function () {
    Http::fake();

    snapNotify(snapNotifyBody(), $this->ours['private'])->assertStatus(401)->assertJson(['responseCode' => '4015200']);
    Http::assertNothingSent();
});

it('refuses a stale timestamp and a missing signature', function () {
    Http::fake();

    snapNotify(snapNotifyBody(), null, SnapSignature::timestamp(time() - 3600))->assertStatus(401);
    test()->call('POST', SNAP_NOTIFY_PATH, [], [], [], ['CONTENT_TYPE' => 'application/json'], snapNotifyBody())
        ->assertStatus(400)->assertJson(['responseCode' => '4005202']);
    Http::assertNothingSent();
});

it('answers 500 when n8n is down so Mandiri retries, and forwards the retry', function () {
    Http::fakeSequence(SNAP_FORWARD_URL)->push('down', 502)->push(['ok' => true]);

    snapNotify(snapNotifyBody('R-RETRY'))->assertStatus(500)->assertJson(['responseCode' => '5005201']);
    snapNotify(snapNotifyBody('R-RETRY'))->assertOk()->assertJson(['responseCode' => '2005200']);

    Http::assertSentCount(2);
});

it('stays closed while Mandiri is not enabled', function () {
    config(['snap.mandiri.enabled' => false]);
    Http::fake();

    snapNotify(snapNotifyBody())->assertStatus(503);
    expect(MandiriSnap::ready())->toBeFalse();
    Http::assertNothingSent();
});

it('verifies an HMAC-signed notification when Mandiri uses the symmetric mode', function () {
    config(['snap.mandiri.notify_signature' => 'symmetric']);
    Http::fake([SNAP_FORWARD_URL => Http::response(['ok' => true])]);
    $body = snapNotifyBody('R-HMAC');
    $ts = SnapSignature::timestamp();
    $sig = SnapSignature::hmac('rahasia-uji', SnapSignature::symmetricStringToSign('POST', SNAP_NOTIFY_PATH, 'tok-bank', $body, $ts));

    test()->call('POST', SNAP_NOTIFY_PATH, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer tok-bank',
        'HTTP_X_TIMESTAMP' => $ts,
        'HTTP_X_SIGNATURE' => $sig,
    ], $body)->assertOk()->assertJson(['responseCode' => '2005200']);
});

it('gets a token with our RSA signature, then generates a QR with an HMAC signature', function () {
    Http::fake([
        'mandiri.example.test/v1.0/access-token/b2b' => Http::response(['responseCode' => '2007300', 'accessToken' => 'tok-1', 'expiresIn' => '900']),
        'mandiri.example.test/v1.0/qr/qr-mpm-generate' => Http::response([
            'responseCode' => '2004700', 'referenceNo' => 'REF9', 'partnerReferenceNo' => 'wa-1', 'qrContent' => '000201010212...',
        ]),
    ]);

    $qr = app(MandiriSnap::class)->generateQr('wa-1', 200000, 30);

    expect($qr['referenceNo'])->toBe('REF9')->and($qr['qrContent'])->toStartWith('000201');
    Http::assertSent(function (ClientRequest $r) {
        if (! str_ends_with($r->url(), '/access-token/b2b')) {
            return false;
        }
        $ts = $r->header('X-TIMESTAMP')[0];

        return $r->header('X-CLIENT-KEY')[0] === 'LAKSAMANA'
            && SnapSignature::rsaVerify(test()->ours['public'], "LAKSAMANA|$ts", $r->header('X-SIGNATURE')[0]);
    });
    Http::assertSent(function (ClientRequest $r) {
        if (! str_ends_with($r->url(), '/qr-mpm-generate')) {
            return false;
        }
        $ts = $r->header('X-TIMESTAMP')[0];
        $expected = SnapSignature::hmac('rahasia-uji', SnapSignature::symmetricStringToSign('POST', '/v1.0/qr/qr-mpm-generate', 'tok-1', $r->body(), $ts));

        return $r->header('Authorization')[0] === 'Bearer tok-1'
            && $r->header('X-SIGNATURE')[0] === $expected
            && $r->header('X-PARTNER-ID')[0] === 'P123'
            && $r['amount']['value'] === '200000.00';
    });
});
