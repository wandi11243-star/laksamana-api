<?php

namespace App\Modules\Bd\Services;

use App\Support\Modules;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sub-task attachments of BD OS (new, Nov 2026 — the old Panel had none).
 *
 * The file lives on disk, the task row only keeps a reference in its
 * sub-task: `subtasks[].files[] = {key, name, mime, size}`. Keeping the bytes
 * out of the `data` JSON matters: the whole board travels in `GET /state`
 * every few seconds.
 *
 * Layout: <BD_DATA_DIR or storage/app/bd-files>/lampiran/bdf_<hex>.<ext>.
 * Same rules as the other modules' file stores (AkademiFiles): a size cap, a
 * fixed list of types, upload and save are two steps, so an orphan (a file no
 * task row points at) is only removed after a one-hour grace period. Live keys
 * are read from the database, never from a payload.
 *
 * Ticket attachments (`bdt_…`, Tiket Sistem) live in lampiran-tiket/ instead: the
 * old Panel may share lampiran/ and its own clean-up only knows task rows.
 * BdTiketService removes them together with the ticket.
 */
class BdFiles
{
    public const MAX_BYTES = 8 * 1024 * 1024;

    public const GC_SAFE_SECONDS = 3600;

    /** ext => content type: images, PDF, office documents, plain text. */
    public const TYPES = [
        'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'heic' => 'image/heic',
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'txt' => 'text/plain', 'csv' => 'text/csv',
    ];

    private ?string $dir = null;

    public function dir(): string
    {
        if ($this->dir !== null) {
            return $this->dir;
        }
        $d = (string) Modules::dataDir('bd');
        if ($d !== '' && ! preg_match('#^([A-Za-z]:[\\\\/]|/)#', $d)) {
            $d = base_path($d);
        }
        if ($d === '') {
            $d = storage_path('app/bd-files');
        }
        if (! is_dir($d) && ! @mkdir($d, 0775, true)) {
            throw new RuntimeException('DATA_DIR tidak bisa dibuat: '.$d);
        }

        return $this->dir = (realpath($d) ?: $d);
    }

    public function filesDir(): string
    {
        return $this->dir().'/lampiran';
    }

    private function ensure(): void
    {
        if (! is_dir($this->filesDir())) {
            @mkdir($this->filesDir(), 0775, true);
        }
        // If the data dir ever lives inside the web root, deny direct access.
        $public = realpath(public_path()) ?: public_path();
        if (str_starts_with($this->dir(), $public)) {
            $ht = $this->dir().'/.htaccess';
            if (! file_exists($ht)) {
                @file_put_contents($ht, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
            }
        }
    }

    /** The stored extension for a mime type / file name, or null when the type is not allowed. */
    public static function ext(string $mime, string $name): ?string
    {
        $mime = strtolower(trim($mime));
        if ($mime === 'image/jpg') {
            $mime = 'image/jpeg';
        }
        $byMime = array_search($mime, self::TYPES, true);
        if ($byMime !== false) {
            return (string) $byMime;
        }
        $e = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $e = $e === 'jpeg' ? 'jpg' : $e;

        return isset(self::TYPES[$e]) ? $e : null;
    }

    public static function validKey(string $key): bool
    {
        return (bool) preg_match('/^bd[ft]_[a-f0-9]{16}\.[a-z0-9]{2,5}$/', $key);
    }

    public static function isTicketKey(string $key): bool
    {
        return str_starts_with($key, 'bdt_') && self::validKey($key);
    }

    public function path(string $key): string
    {
        return (str_starts_with($key, 'bdt_') ? $this->dir().'/lampiran-tiket' : $this->filesDir()).'/'.$key;
    }

    /**
     * Whole-file upload: {dataBase64, fileName, mimeType} → {key, name, mime, size}.
     * Errors are Indonesian messages for the crew (RuntimeException).
     */
    public function save(string $dataBase64, string $fileName, string $mimeType, bool $ticket = false): array
    {
        $fileName = trim(str_replace(["\r", "\n", '/', '\\'], ' ', $fileName));
        if ($dataBase64 === '') {
            throw new RuntimeException('Berkas kosong.');
        }
        $ext = self::ext($mimeType, $fileName);
        if ($ext === null) {
            throw new RuntimeException('Jenis berkas tidak didukung. Pakai gambar, PDF, Word, Excel, PowerPoint, TXT atau CSV.');
        }
        $bin = base64_decode((string) preg_replace('#^data:[^,]*,#', '', $dataBase64), true);
        if ($bin === false || $bin === '') {
            throw new RuntimeException('Isi berkas tidak terbaca.');
        }
        if (strlen($bin) > self::MAX_BYTES) {
            throw new RuntimeException('Berkas melebihi 8 MB.');
        }
        $this->ensure();
        $key = ($ticket ? 'bdt_' : 'bdf_').bin2hex(random_bytes(8)).'.'.$ext;
        if ($ticket && ! is_dir(dirname($this->path($key)))) {
            @mkdir(dirname($this->path($key)), 0775, true);
        }
        if (file_put_contents($this->path($key), $bin) === false) {
            throw new RuntimeException('Gagal menulis berkas di server (cek izin folder).');
        }
        try {
            $this->gc();
        } catch (\Throwable) {
            // cleaning up is best effort; the upload itself succeeded
        }

        return ['key' => $key, 'name' => mb_substr($fileName !== '' ? $fileName : $key, 0, 160),
            'mime' => self::TYPES[$ext], 'size' => strlen($bin)];
    }

    /** Keys still referenced by a task row (any `bdf_…` string in its data). */
    public function keysInUse(): array
    {
        $live = [];
        $t = BdState::table('tasks');
        foreach (Modules::db('bd')->select("SELECT `data` FROM `$t` WHERE `data` LIKE '%bdf\\_%'") as $row) {
            if (preg_match_all('/bdf_[a-f0-9]{16}\.[a-z0-9]{2,5}/', (string) $row->data, $m)) {
                foreach ($m[0] as $k) {
                    $live[$k] = true;
                }
            }
        }

        return $live;
    }

    /** Remove orphan files older than the grace period. Returns the removed count. */
    public function gc(): int
    {
        $dir = $this->filesDir();
        if (! is_dir($dir)) {
            return 0;
        }
        $live = $this->keysInUse();
        $limit = time() - self::GC_SAFE_SECONDS;
        $n = 0;
        foreach (scandir($dir) ?: [] as $f) {
            if (! self::validKey($f) || isset($live[$f])) {
                continue;
            }
            $p = $dir.'/'.$f;
            if (is_file($p) && filemtime($p) <= $limit && @unlink($p)) {
                $n++;
            }
        }

        return $n;
    }

    /** Stream a stored file inline; null when the key is malformed or missing. */
    public function stream(string $key, ?string $name = null): ?Response
    {
        if (! self::validKey($key) || ! is_file($this->path($key))) {
            return null;
        }
        $ext = (string) pathinfo($key, PATHINFO_EXTENSION);
        $r = new BinaryFileResponse($this->path($key), 200, [
            'Content-Type' => self::TYPES[$ext] ?? 'application/octet-stream',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $safe = $name !== null && trim($name) !== '' ? preg_replace('/[^\w .()-]/u', '_', $name) : $key;
        $r->setContentDisposition('inline', $safe, $key);

        return $r;
    }
}
