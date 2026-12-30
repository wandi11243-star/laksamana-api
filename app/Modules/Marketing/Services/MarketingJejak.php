<?php

namespace App\Modules\Marketing\Services;

/**
 * The words of an audit trail entry: which fields of a record changed, from what
 * to what, in Indonesian ("Kerja sama: — → Sponsor"). Nested values (payments,
 * quotation, tasks) are only named, not spelled out.
 */
class MarketingJejak
{
    private const IGNORED = ['id', 'createdAt', 'updatedAt', 'baseUpdatedAt', '_sejak', '_versi'];

    private const LABELS = [
        'acaraRutin' => 'Acara rutin', 'alamat' => 'Alamat', 'birthday' => 'Tanggal lahir',
        'catatan' => 'Catatan', 'clientId' => 'Klien', 'detail' => 'Detail acara', 'dpPercent' => 'Persen DP',
        'email' => 'Email', 'gabungan' => 'Data gabungan', 'hp' => 'Nomor HP', 'hut' => 'HUT perusahaan',
        'hutCatatan' => 'Ucapan HUT', 'ig' => 'Instagram', 'industri' => 'Industri', 'invoiceSent' => 'Invoice terkirim',
        'izinWa' => 'Izin WhatsApp', 'jabatan' => 'Jabatan', 'jenis' => 'Jenis', 'kemitraan' => 'Kerja sama',
        'kode' => 'Kode klien', 'lastContact' => 'Terakhir dihubungi', 'menuFix' => 'Menu', 'mktPIC' => 'Marketing PIC',
        'nama' => 'Nama', 'name' => 'Nama', 'nextFU' => 'Follow up berikutnya', 'pax' => 'Jumlah tamu',
        'paxBiasa' => 'Jumlah orang biasanya', 'payments' => 'Pembayaran', 'penawaran' => 'Penawaran',
        'pengingatAcara' => 'Pengingat acara', 'perusahaan' => 'Perusahaan', 'pic' => 'PIC', 'pipeCol' => 'Kolom pipeline',
        'siaran' => 'Broadcast', 'source' => 'Source', 'status' => 'Status', 'tanggal' => 'Tanggal',
        'tanggalSelesai' => 'Tanggal selesai', 'tasks' => 'Task', 'ultah' => 'Ucapan ulang tahun',
    ];

    private const SHOWN = 6;

    private const VALUE_LENGTH = 60;

    /**
     * @param  callable(string):string  $userName  resolves a user id (mktPIC)
     * @return list<string> one entry per changed field
     */
    public static function changes(array $before, array $after, callable $userName): array
    {
        $out = [];
        $keys = array_diff(array_unique(array_merge(array_keys($before), array_keys($after))), self::IGNORED);
        foreach ($keys as $key) {
            $old = self::normal($before[$key] ?? null);
            $new = self::normal($after[$key] ?? null);
            // The pipeline column only mirrors the stage.
            if ($old === $new || ($key === 'pipeCol' && self::normal($before['status'] ?? null) !== self::normal($after['status'] ?? null))) {
                continue;
            }
            $label = self::LABELS[$key] ?? (string) $key;
            if (is_array($old) || is_array($new)) {
                $out[] = "$label diubah";

                continue;
            }
            if ($key === 'mktPIC') {
                $old = $old === '' ? '' : $userName($old);
                $new = $new === '' ? '' : $userName($new);
            }
            $out[] = $label.': '.self::short($old).' → '.self::short($new);
        }

        return $out;
    }

    /** The changes as one line; a long list ends with "+N lainnya". */
    public static function line(array $changes): string
    {
        $rest = count($changes) - self::SHOWN;

        return implode(' · ', array_slice($changes, 0, self::SHOWN)).($rest > 0 ? " · +$rest lainnya" : '');
    }

    /** Empty, absent and [] are one value; numbers and their text are too. */
    private static function normal(mixed $v): string|array
    {
        if (is_array($v)) {
            if ($v === []) {
                return '';
            }
            ksort($v);

            return array_map(self::normal(...), $v);
        }
        if (is_bool($v)) {
            return $v ? 'ya' : 'tidak';
        }

        return trim((string) ($v ?? ''));
    }

    private static function short(string $v): string
    {
        if ($v === '') {
            return '—';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T/', $v)) {
            return substr($v, 0, 10);
        }

        return mb_strlen($v) > self::VALUE_LENGTH ? mb_substr($v, 0, self::VALUE_LENGTH).'…' : $v;
    }
}
