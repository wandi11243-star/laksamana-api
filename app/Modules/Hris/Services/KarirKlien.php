<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Who is calling the public career endpoints. The website proxies browser
 * submissions through its own server, so the socket address is the proxy's.
 * X-Forwarded-For is believed only when the socket address is listed in
 * `laksamana.karir.trusted_proxies`; otherwise it is ignored (it is forgeable).
 */
final class KarirKlien
{
    public static function ip(Request $r): string
    {
        $socket = (string) $r->server('REMOTE_ADDR', '');
        $dipercaya = (array) config('laksamana.karir.trusted_proxies', []);
        if ($dipercaya !== [] && $socket !== '' && IpUtils::checkIp($socket, $dipercaya)) {
            foreach (explode(',', (string) $r->headers->get('X-Forwarded-For', '')) as $calon) {
                $calon = trim($calon);
                if (filter_var($calon, FILTER_VALIDATE_IP) !== false) {
                    return $calon;
                }
            }
        }

        return $socket !== '' ? $socket : '0.0.0.0';
    }

    /** Keyed hash: stored on consent rows and used as the rate-limit key, never the raw address. */
    public static function ipHash(Request $r): string
    {
        return hash_hmac('sha256', self::ip($r), (string) config('app.key'));
    }
}
