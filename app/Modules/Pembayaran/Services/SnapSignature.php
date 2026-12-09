<?php

declare(strict_types=1);

namespace App\Modules\Pembayaran\Services;

use RuntimeException;

/**
 * SNAP signatures (ASPI "Keamanan"), pure functions so they run in CI:
 *
 *  - access token (asymmetric): SHA256withRSA(privateKey, clientId + "|" + X-TIMESTAMP)
 *  - service call, symmetric:   HMAC_SHA512(clientSecret, METHOD:PATH:TOKEN:hex(sha256(minify(body))):TIMESTAMP)
 *  - service call, asymmetric:  SHA256withRSA(privateKey, METHOD:PATH:hex(sha256(minify(body))):TIMESTAMP)
 *
 * Signatures travel base64-encoded in X-SIGNATURE.
 */
final class SnapSignature
{
    public static function tokenStringToSign(string $clientId, string $timestamp): string
    {
        return $clientId.'|'.$timestamp;
    }

    /** Lower-case hex SHA-256 of the minified JSON body ('' when there is no body). */
    public static function bodyHash(string $body): string
    {
        return strtolower(hash('sha256', self::minify($body)));
    }

    /** Whitespace-free JSON; a body that is not JSON is hashed as sent. */
    public static function minify(string $body): string
    {
        if (trim($body) === '') {
            return '';
        }
        $decoded = json_decode($body);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $body;
        }

        return (string) json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function symmetricStringToSign(string $method, string $path, string $accessToken, string $body, string $timestamp): string
    {
        return strtoupper($method).':'.$path.':'.$accessToken.':'.self::bodyHash($body).':'.$timestamp;
    }

    public static function asymmetricStringToSign(string $method, string $path, string $body, string $timestamp): string
    {
        return strtoupper($method).':'.$path.':'.self::bodyHash($body).':'.$timestamp;
    }

    public static function hmac(string $secret, string $stringToSign): string
    {
        return base64_encode(hash_hmac('sha512', $stringToSign, $secret, true));
    }

    public static function rsaSign(string $privateKeyPem, string $stringToSign): string
    {
        $key = openssl_pkey_get_private($privateKeyPem);
        if ($key === false || ! openssl_sign($stringToSign, $sig, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('SNAP: private key unusable for signing.');
        }

        return base64_encode($sig);
    }

    public static function rsaVerify(string $publicKeyPem, string $stringToSign, string $signatureB64): bool
    {
        $key = openssl_pkey_get_public($publicKeyPem);
        $sig = base64_decode($signatureB64, true);
        if ($key === false || $sig === false || $sig === '') {
            return false;
        }

        return openssl_verify($stringToSign, $sig, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    public static function hmacVerify(string $secret, string $stringToSign, string $signatureB64): bool
    {
        return $signatureB64 !== '' && hash_equals(self::hmac($secret, $stringToSign), $signatureB64);
    }

    /** SNAP X-TIMESTAMP, e.g. 2026-12-09T17:21:05+07:00. */
    public static function timestamp(?int $unix = null): string
    {
        return (new \DateTimeImmutable('@'.($unix ?? time())))
            ->setTimezone(new \DateTimeZone('Asia/Jakarta'))
            ->format('Y-m-d\TH:i:sP');
    }
}
