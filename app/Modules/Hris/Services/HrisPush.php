<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKoreksiAbsen;
use App\Modules\Hris\Models\HrisLembur;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisUbahShift;
use App\Support\PushKirim;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Web Push to the HRIS PWA (owner request, Dec 2026): a decided request, a
 * new or changed shift, and the clock-in/clock-out reminders. Everything
 * goes through PushKirim with app 'hris', so only subscriptions made on the
 * HRIS site get it and a tap opens the HRIS page.
 *
 * Decisions are caught on the models' `updated` event and sent after the
 * transaction commits: a rolled-back decision never notifies.
 */
final class HrisPush
{
    public const APP = 'hris';

    private const BULAN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    /** @param array<int,string> $userIds */
    public static function kirim(array $userIds, string $judul, string $isi, string $url, ?string $tag = null): void
    {
        PushKirim::kirim($userIds, $judul, $isi, $url, $tag, self::APP);
    }

    /** @param array<int,string> $userIds */
    public static function kirimSekarang(array $userIds, string $judul, string $isi, string $url, ?string $tag = null): void
    {
        PushKirim::kirimSekarang($userIds, $judul, $isi, $url, $tag, self::APP);
    }

    /** Registers the decision listeners; called once from HrisServiceProvider::boot(). */
    public static function pasang(): void
    {
        foreach ([HrisPengajuan::class, HrisLembur::class, HrisKoreksiAbsen::class, HrisUbahShift::class] as $kelas) {
            $kelas::updated(function (Model $m) {
                if (! $m->wasChanged('status')) {
                    return;
                }
                $pesan = self::pesanPutusan($m);
                if ($pesan !== null) {
                    $m->getConnection()->afterCommit(fn () => self::kirim(...$pesan));
                }
            });
        }
    }

    /**
     * The push for a request that just reached a final decision, or null.
     *
     * @return array{0:array<int,string>,1:string,2:string,3:string,4:string}|null
     */
    public static function pesanPutusan(Model $m): ?array
    {
        $status = (string) $m->getAttribute('status');
        if ($status !== 'DISETUJUI' && $status !== 'DITOLAK') {
            return null;
        }
        $uid = (string) $m->getAttribute('user_id');
        if ($uid === '') {
            return null;
        }
        $setuju = $status === 'DISETUJUI';
        $kata = $setuju ? 'disetujui' : 'ditolak';
        $dw = HrisDwAkun::dwIdDari($uid) !== null;

        if ($m instanceof HrisPengajuan) {
            $label = match ((string) $m->jenis) {
                'CUTI' => 'Cuti',
                'PH' => 'Libur PH',
                default => trim((string) $m->izin_jenis_nama) !== '' ? 'Izin '.trim((string) $m->izin_jenis_nama) : 'Izin',
            };
            $isi = self::rentang($m->tgl_mulai, $m->tgl_selesai);
            $nota = trim((string) ($m->hrd_nota ?: $m->head_nota));
            $url = '/pengajuan/saya';
        } elseif ($m instanceof HrisLembur) {
            $label = 'Lembur';
            $isi = self::tgl($m->tanggal).' · '.$m->mulai.'–'.$m->selesai;
            $nota = ''; // the overtime decision note is not stored on the row
            $url = '/lembur';
        } elseif ($m instanceof HrisKoreksiAbsen) {
            $label = 'Koreksi absen';
            $isi = 'Absen '.(strtoupper((string) $m->arah) === 'PULANG' ? 'pulang' : 'masuk')
                .' '.self::tgl($m->tanggal_kerja).($m->jam ? ' · '.$m->jam : '');
            $nota = trim((string) $m->catatan);
            $url = $dw ? '/riwayat' : '/pengajuan/saya';
        } elseif ($m instanceof HrisUbahShift) {
            $label = 'Ubah shift';
            $isi = self::tgl($m->tanggal_kerja).' · '.trim((string) ($m->shift_baru ?: $m->shift_baru_kode));
            $nota = trim((string) $m->getAttribute('catatan'));
            $url = $setuju ? '/jadwal' : '/pengajuan/saya';
        } else {
            return null;
        }
        if (! $setuju && $nota !== '') {
            $isi .= ' · '.mb_substr($nota, 0, 120);
        }

        return [[$uid], $label.' '.$kata, $isi, $url, 'hris-putusan-'.$m->getTable().'-'.$m->getKey()];
    }

    /** `12 Des` or `12–14 Des`, from dates or `Y-m-d` strings. */
    public static function rentang(mixed $dari, mixed $sampai): string
    {
        $a = self::ymd($dari);
        $b = self::ymd($sampai);
        if ($a === '' || $b === '' || $a === $b) {
            return self::tgl($a !== '' ? $a : $b);
        }
        if (substr($a, 0, 7) === substr($b, 0, 7)) {
            return (int) substr($a, 8, 2).'–'.self::tgl($b);
        }

        return self::tgl($a).' – '.self::tgl($b);
    }

    public static function tgl(mixed $d): string
    {
        $s = self::ymd($d);
        if ($s === '') {
            return '';
        }

        return (int) substr($s, 8, 2).' '.self::BULAN[(int) substr($s, 5, 2) - 1];
    }

    private static function ymd(mixed $d): string
    {
        $s = $d instanceof DateTimeInterface ? $d->format('Y-m-d') : (string) $d;

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $s) ? substr($s, 0, 10) : '';
    }
}
