<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Web Push to Office users through the `laksamana-push` service (VPS,
 * `POST /push/send`, header `x-push-key`). Sent after the response so the
 * request never waits on it; a missing config or a failure is only logged.
 *
 * `$app` picks the subscriptions by the site they were made on: null is the
 * Office app (the service default), 'hris' the HRIS PWA.
 */
class PushKirim
{
    /** @param array<int,string> $userIds */
    public static function kirim(array $userIds, string $title, string $body, string $url = '/', ?string $tag = null, ?string $app = null): void
    {
        $base = rtrim((string) config('services.push.url'), '/');
        $key = (string) config('services.push.key');
        $ids = array_values(array_unique(array_filter(array_map('strval', $userIds))));
        if ($base === '' || $key === '' || ! $ids) {
            return;
        }
        app()->terminating(fn () => self::kirimSekarang($ids, $title, $body, $url, $tag, $app));
    }

    /**
     * The same push, sent now (scheduled jobs, where there is no response to
     * wait for). A missing config or a failure is only logged.
     *
     * @param  array<int,string>  $userIds
     */
    public static function kirimSekarang(array $userIds, string $title, string $body, string $url = '/', ?string $tag = null, ?string $app = null): void
    {
        $base = rtrim((string) config('services.push.url'), '/');
        $key = (string) config('services.push.key');
        $ids = array_values(array_unique(array_filter(array_map('strval', $userIds))));
        if ($base === '' || $key === '' || ! $ids) {
            return;
        }
        try {
            Http::timeout(8)->withHeaders(['x-push-key' => $key])
                ->post($base.'/send', ['userIds' => $ids, 'title' => $title, 'body' => $body, 'url' => $url, 'tag' => $tag]
                    + ($app === null ? [] : ['app' => $app]));
        } catch (Throwable $e) {
            Log::warning('push gagal: '.$e->getMessage());
        }
    }
}
