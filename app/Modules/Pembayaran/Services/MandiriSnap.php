<?php

declare(strict_types=1);

namespace App\Modules\Pembayaran\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Outbound SNAP calls to Bank Mandiri: B2B access token, dynamic QRIS
 * generate and status query. Paths and credentials come from config/snap.php.
 *
 * Mandiri's exact paths and additionalInfo fields are confirmed at onboarding;
 * the request shapes below follow the ASPI QR MPM spec.
 */
class MandiriSnap
{
    private const TOKEN_CACHE = 'snap:mandiri:token';

    public static function cfg(string $key, mixed $default = null): mixed
    {
        return config('snap.mandiri.'.$key, $default);
    }

    /** True once enabled and every credential needed for an outbound call is set. */
    public static function ready(): bool
    {
        if (! self::cfg('enabled')) {
            return false;
        }
        foreach (['base_url', 'client_id', 'client_secret', 'partner_id', 'channel_id', 'merchant_id', 'private_key_path'] as $k) {
            if ((string) self::cfg($k, '') === '') {
                return false;
            }
        }

        return is_readable((string) self::cfg('private_key_path'));
    }

    /** Bearer token, cached until one minute before it expires (SNAP: 900 s). */
    public function accessToken(): string
    {
        $cached = Cache::get(self::TOKEN_CACHE);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $ts = SnapSignature::timestamp();
        $clientId = (string) self::cfg('client_id');
        $res = $this->send('POST', (string) self::cfg('paths.token'), ['grantType' => 'client_credentials'], [
            'X-CLIENT-KEY' => $clientId,
            'X-TIMESTAMP' => $ts,
            'X-SIGNATURE' => SnapSignature::rsaSign($this->privateKey(), SnapSignature::tokenStringToSign($clientId, $ts)),
        ]);

        $token = (string) ($res['accessToken'] ?? '');
        if ($token === '') {
            throw new RuntimeException('SNAP token refused: '.($res['responseCode'] ?? '?').' '.($res['responseMessage'] ?? ''));
        }
        Cache::put(self::TOKEN_CACHE, $token, max(60, (int) ($res['expiresIn'] ?? 900) - 60));

        return $token;
    }

    /**
     * Create a dynamic QRIS for one DP.
     *
     * @return array{partnerReferenceNo:string,referenceNo:string,qrContent:string,qrUrl:string,expiresAt:int,raw:array}
     */
    public function generateQr(string $partnerReferenceNo, int $amount, ?int $validityMinutes = null): array
    {
        $minutes = $validityMinutes ?? (int) self::cfg('qr_validity_minutes', 30);
        $expiresAt = time() + $minutes * 60;
        $body = [
            'partnerReferenceNo' => $partnerReferenceNo,
            'amount' => ['value' => number_format($amount, 2, '.', ''), 'currency' => 'IDR'],
            'merchantId' => (string) self::cfg('merchant_id'),
            'validityPeriod' => SnapSignature::timestamp($expiresAt),
        ];
        foreach (['terminal_id' => 'terminalId', 'store_id' => 'storeId'] as $cfg => $field) {
            if ((string) self::cfg($cfg, '') !== '') {
                $body[$field] = (string) self::cfg($cfg);
            }
        }

        $res = $this->service('POST', (string) self::cfg('paths.qr_generate'), $body);
        $this->assertOk($res, '47');

        return [
            'partnerReferenceNo' => (string) ($res['partnerReferenceNo'] ?? $partnerReferenceNo),
            'referenceNo' => (string) ($res['referenceNo'] ?? ''),
            'qrContent' => (string) ($res['qrContent'] ?? ''),
            'qrUrl' => (string) ($res['qrUrl'] ?? ''),
            'expiresAt' => $expiresAt,
            'raw' => $res,
        ];
    }

    /** Status of a QRIS payment (latestTransactionStatus 00 = paid). */
    public function queryQr(string $originalPartnerReferenceNo, string $originalReferenceNo = ''): array
    {
        $body = array_filter([
            'originalReferenceNo' => $originalReferenceNo,
            'originalPartnerReferenceNo' => $originalPartnerReferenceNo,
            'serviceCode' => '47',
            'merchantId' => (string) self::cfg('merchant_id'),
        ], fn ($v) => $v !== '');

        return $this->service('POST', (string) self::cfg('paths.qr_query'), $body);
    }

    /** A signed transactional (symmetric HMAC) call. */
    private function service(string $method, string $path, array $body): array
    {
        $token = $this->accessToken();
        $ts = SnapSignature::timestamp();
        $json = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->send($method, $path, $body, [
            'Authorization' => 'Bearer '.$token,
            'X-TIMESTAMP' => $ts,
            'X-SIGNATURE' => SnapSignature::hmac((string) self::cfg('client_secret'), SnapSignature::symmetricStringToSign($method, $path, $token, $json, $ts)),
            'X-PARTNER-ID' => (string) self::cfg('partner_id'),
            'X-EXTERNAL-ID' => self::externalId(),
            'CHANNEL-ID' => (string) self::cfg('channel_id'),
        ]);
    }

    private function send(string $method, string $path, array $body, array $headers): array
    {
        try {
            $res = Http::withHeaders($headers + ['Content-Type' => 'application/json'])
                ->timeout(20)
                ->withBody((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/json')
                ->send($method, (string) self::cfg('base_url').$path);
        } catch (ConnectionException $e) {
            throw new RuntimeException('SNAP Mandiri unreachable: '.$e->getMessage());
        }

        $json = $res->json();

        return is_array($json) ? $json : ['responseCode' => (string) $res->status(), 'responseMessage' => 'non-JSON response'];
    }

    private function assertOk(array $res, string $serviceCode): void
    {
        $code = (string) ($res['responseCode'] ?? '');
        if (! str_starts_with($code, '200'.$serviceCode)) {
            throw new RuntimeException('SNAP Mandiri error '.$code.': '.($res['responseMessage'] ?? ''));
        }
    }

    private function privateKey(): string
    {
        $pem = @file_get_contents((string) self::cfg('private_key_path'));
        if (! is_string($pem) || $pem === '') {
            throw new RuntimeException('SNAP: private key file missing.');
        }

        return $pem;
    }

    /** X-EXTERNAL-ID: numeric, at most 36 chars, unique per day. */
    public static function externalId(): string
    {
        return date('His').substr((string) hrtime(true), -9).random_int(100000, 999999);
    }
}
