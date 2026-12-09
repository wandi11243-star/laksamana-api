<?php

declare(strict_types=1);

namespace App\Modules\Pembayaran\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Incoming QRIS payment notification from Mandiri (SNAP service 52,
 * POST /snap/v1.0/qr/qr-mpm-notify).
 *
 * 1. verify X-SIGNATURE (Mandiri public key, or HMAC with our client secret)
 * 2. validate the body, ignore repeats of the same payment
 * 3. hand a paid notification on to n8n ("Mandiri Lunas"), which marks the DP paid
 *
 * Mandiri retries on a non-2xx answer, so a failed hand-off answers 500 and
 * releases the duplicate guard, letting the retry go through.
 *
 * @phpstan-type Answer array{status:int, body:array{responseCode:string,responseMessage:string}}
 */
class QrisNotify
{
    public const SERVICE = '52';

    private const SEEN_TTL = 60 * 60 * 24 * 14;

    /** @return Answer */
    public function handle(Request $request): array
    {
        if (! MandiriSnap::cfg('enabled')) {
            return self::answer(503, '01', 'Service Unavailable');
        }

        $raw = (string) $request->getContent();
        $ts = (string) $request->header('X-TIMESTAMP', '');
        $sig = (string) $request->header('X-SIGNATURE', '');
        if ($ts === '' || $sig === '') {
            return self::answer(400, '02', 'Invalid Mandatory Field '.($ts === '' ? 'X-TIMESTAMP' : 'X-SIGNATURE'));
        }
        if (! $this->freshTimestamp($ts)) {
            return self::answer(401, '00', 'Unauthorized. [Timestamp]');
        }
        if (! $this->signatureValid($request, $raw, $ts, $sig)) {
            Log::warning('snap.mandiri.notify: bad signature', ['ip' => $request->ip()]);

            return self::answer(401, '00', 'Unauthorized. [Signature]');
        }

        $body = json_decode($raw, true);
        if (! is_array($body)) {
            return self::answer(400, '01', 'Invalid Field Format');
        }
        foreach (['originalReferenceNo', 'latestTransactionStatus'] as $field) {
            if ((string) ($body[$field] ?? '') === '') {
                return self::answer(400, '02', 'Invalid Mandatory Field '.$field);
            }
        }

        $status = (string) $body['latestTransactionStatus'];
        $ref = (string) $body['originalReferenceNo'];
        $seenKey = 'snap:mandiri:notify:'.$ref.':'.$status;
        if (! Cache::add($seenKey, 1, self::SEEN_TTL)) {
            return self::answer(200, '00', 'Request has been processed successfully');
        }

        if (! $this->forward($body)) {
            Cache::forget($seenKey);

            return self::answer(500, '01', 'Internal Server Error');
        }

        return self::answer(200, '00', 'Request has been processed successfully');
    }

    private function signatureValid(Request $request, string $raw, string $ts, string $sig): bool
    {
        $path = '/'.ltrim($request->getRequestUri(), '/');
        if (MandiriSnap::cfg('notify_signature') === 'symmetric') {
            $token = (string) preg_replace('/^Bearer\s+/i', '', (string) $request->header('Authorization', ''));
            $secret = (string) MandiriSnap::cfg('client_secret', '');

            return $secret !== '' && SnapSignature::hmacVerify($secret, SnapSignature::symmetricStringToSign('POST', $path, $token, $raw, $ts), $sig);
        }

        $pem = @file_get_contents((string) MandiriSnap::cfg('bank_public_key_path', ''));

        return is_string($pem) && $pem !== ''
            && SnapSignature::rsaVerify($pem, SnapSignature::asymmetricStringToSign('POST', $path, $raw, $ts), $sig);
    }

    private function freshTimestamp(string $ts): bool
    {
        $t = strtotime($ts);

        return $t !== false && abs(time() - $t) <= (int) MandiriSnap::cfg('notify_max_skew_seconds', 600);
    }

    /** Only the fields n8n needs; status 00 = paid. */
    private function forward(array $body): bool
    {
        $url = (string) MandiriSnap::cfg('forward_url', '');
        if ($url === '') {
            Log::error('snap.mandiri.notify: SNAP_MANDIRI_FORWARD_URL is empty, payment not handed on', ['ref' => $body['originalReferenceNo'] ?? '']);

            return false;
        }
        $payload = [
            'provider' => 'mandiri',
            'paid' => ($body['latestTransactionStatus'] ?? '') === '00',
            'status' => (string) ($body['latestTransactionStatus'] ?? ''),
            'statusDesc' => (string) ($body['transactionStatusDesc'] ?? ''),
            'referenceNo' => (string) ($body['originalReferenceNo'] ?? ''),
            'partnerReferenceNo' => (string) ($body['originalPartnerReferenceNo'] ?? ''),
            'amount' => (int) round((float) ($body['amount']['value'] ?? 0)),
            'currency' => (string) ($body['amount']['currency'] ?? 'IDR'),
            'payer' => (string) ($body['destinationAccountName'] ?? $body['customerNumber'] ?? ''),
            'paidAt' => (string) ($body['additionalInfo']['paidTime'] ?? $body['additionalInfo']['transactionDate'] ?? ''),
        ];

        try {
            $res = Http::timeout(8)
                ->withHeaders(['X-Laksamana-Token' => (string) MandiriSnap::cfg('forward_token', '')])
                ->post($url, $payload);
        } catch (ConnectionException $e) {
            Log::error('snap.mandiri.notify: hand-off failed', ['ref' => $payload['referenceNo'], 'error' => $e->getMessage()]);

            return false;
        }
        if (! $res->successful()) {
            Log::error('snap.mandiri.notify: hand-off answered '.$res->status(), ['ref' => $payload['referenceNo']]);
        }

        return $res->successful();
    }

    /** @return Answer */
    public static function answer(int $http, string $case, string $message): array
    {
        return ['status' => $http, 'body' => ['responseCode' => $http.self::SERVICE.$case, 'responseMessage' => $message]];
    }
}
