<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Web Push to Office users through the `laksamana-push` service (VPS,
 * `POST /push/send`, header `x-push-key`). Sent after the response so the
 * request never waits on it; a missing config or a failure is only logged.
 */
class PushKirim
{
    /** @param array<int,string> $userIds */
    public static function kirim(array $userIds, string $title, string $body, string $url = '/', ?string $tag = null): void
    {
        $base = rtrim((string) config('services.push.url'), '/');
        $key = (string) config('services.push.key');
        $ids = array_values(array_unique(array_filter(array_map('strval', $userIds))));
        if ($base === '' || $key === '' || ! $ids) {
            return;
        }
        app()->terminating(function () use ($base, $key, $ids, $title, $body, $url, $tag) {
            try {
                Http::timeout(8)->withHeaders(['x-push-key' => $key])
                    ->post($base.'/send', ['userIds' => $ids, 'title' => $title, 'body' => $body, 'url' => $url, 'tag' => $tag]);
            } catch (Throwable $e) {
                Log::warning('push gagal: '.$e->getMessage());
            }
        });
    }
}
