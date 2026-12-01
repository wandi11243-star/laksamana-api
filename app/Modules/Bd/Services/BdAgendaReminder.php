<?php

namespace App\Modules\Bd\Services;

use App\Modules\Account\Services\AccountService;
use App\Support\Gowa;
use App\Support\PushKirim;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Notifications for Task Management agendas (owner request, Nov 2026).
 *
 * Push (phone app) — only type "Reminder", to peserta + organiser:
 *   H-1 from 09:00, the day from 07:00, 30 minutes before `start`.
 *
 * WhatsApp — any agenda whose `wa` names groups and/or personal sending:
 *   once right after it is saved ("buat"), and for a Reminder also at the
 *   three moments above. Groups are the ones the organiser ticked; members
 *   are read fresh from WhatsApp at send time, and a peserta is mentioned
 *   only in a ticked group they are really in. `wa.personal`:
 *   'semua' = also each peserta privately, 'sisa' = privately only those in
 *   none of the ticked groups, 'tidak' = never.
 *
 * Run every 5 minutes; each moment is sent once (cache key on id + moment +
 * date/time), so moving the agenda sends again for the new schedule.
 */
class BdAgendaReminder
{
    public function __construct(
        private readonly BdRecords $records,
        private readonly AccountService $accounts,
    ) {}

    /** @return int notifications sent this run */
    public function jalankan(?CarbonImmutable $kini = null): int
    {
        $kini ??= CarbonImmutable::now('Asia/Jakarta');
        $kru = [];
        foreach ($this->records->list('people') as $p) {
            if (! empty($p['id']) && ! empty($p['officeUserId'])) {
                $kru[(string) $p['id']] = (string) $p['officeUserId'];
            }
        }
        $hp = null;

        $terkirim = 0;
        foreach ($this->records->list('agenda') as $a) {
            if (empty($a['id']) || empty($a['date'])) {
                continue;
            }
            $reminder = ($a['type'] ?? '') === 'Reminder';
            $wa = is_array($a['wa'] ?? null) ? $a['wa'] : [];
            $grup = array_values(array_filter(array_map('strval', (array) ($wa['grup'] ?? []))));
            $personal = (string) ($wa['personal'] ?? 'tidak');
            $pakaiWa = $grup || $personal !== 'tidak';
            if (! $reminder && ! $pakaiWa) {
                continue;
            }

            $tgl = substr((string) $a['date'], 0, 10);
            $jam = preg_match('/^\d{1,2}:\d{2}/', (string) ($a['start'] ?? '')) ? substr((string) $a['start'], 0, 5) : '';
            try {
                $hari = CarbonImmutable::parse($tgl, 'Asia/Jakarta')->startOfDay();
            } catch (Throwable) {
                continue;
            }
            $mulai = $jam !== '' ? CarbonImmutable::parse("$tgl $jam", 'Asia/Jakarta') : null;
            $selesaiHari = $hari->endOfDay();

            $momen = [];
            // A recurring series announces itself once, on its first date's row.
            if ($pakaiWa && ! empty($a['createdAt']) && (int) ($a['seriKe'] ?? 0) === 0) {
                $dibuat = CarbonImmutable::createFromTimestampMs((int) $a['createdAt'], 'Asia/Jakarta');
                $momen['buat'] = [$dibuat, min($dibuat->addDay(), $selesaiHari)];
            }
            if ($reminder) {
                $momen['h1'] = [$hari->subDay()->setTime(9, 0), $hari];
                $momen['hh'] = [$hari->setTime(7, 0), $mulai ?? $selesaiHari];
                if ($mulai) {
                    $momen['m30'] = [$mulai->subMinutes(30), $mulai];
                }
            }

            // Office user ids of peserta (+ organiser for push).
            $uid = [];
            foreach ((array) ($a['peserta'] ?? []) as $pid) {
                $pid = (string) $pid;
                if (str_starts_with($pid, 'o:')) {
                    $uid[] = substr($pid, 2);
                } elseif (isset($kru[$pid])) {
                    $uid[] = $kru[$pid];
                }
            }
            $uid = array_values(array_unique($uid));
            $uidPush = $uid;
            if (! empty($a['owner']) && isset($kru[(string) $a['owner']])) {
                $uidPush[] = $kru[(string) $a['owner']];
            }

            foreach ($momen as $kunci => [$dari, $sampai]) {
                if ($kini->lt($dari) || $kini->gte($sampai)) {
                    continue;
                }
                if (! Cache::add('bd-agenda:'.$a['id'].':'.$kunci.':'.$tgl.$jam, 1, now()->addDays(3))) {
                    continue;
                }
                $kapan = match ($kunci) {
                    'buat' => 'Agenda baru',
                    'h1' => 'Besok',
                    'hh' => 'Hari ini',
                    default => '30 menit lagi',
                };
                if ($reminder && $kunci !== 'buat' && $uidPush) {
                    $isi = $kapan.($jam !== '' ? " · $jam" : '').(! empty($a['lokasi']) ? ' · '.$a['lokasi'] : '');
                    PushKirim::kirimSekarang(array_values(array_unique($uidPush)), 'Reminder: '.($a['title'] ?? 'Agenda'), $isi, '/bd/calendar', 'bd-reminder-'.$a['id']);
                    $terkirim++;
                }
                if ($pakaiWa && Gowa::aktif()) {
                    $hp ??= $this->nomorUser();
                    $terkirim += $this->kirimWa($a, $kapan, $hari, $jam, $grup, $personal, $uid, $hp);
                }
            }
        }

        return $terkirim;
    }

    /** @return array<string,array{nama:string,hp:string}> office user id → name + phone */
    private function nomorUser(): array
    {
        $out = [];
        foreach ($this->accounts->allUsers() as $u) {
            $out[(string) ($u['id'] ?? '')] = ['nama' => (string) ($u['name'] ?? ''), 'hp' => Gowa::nomor((string) ($u['no_hp'] ?? ''))];
        }

        return $out;
    }

    /** @param array<string,array{nama:string,hp:string}> $hp */
    private function kirimWa(array $a, string $kapan, CarbonImmutable $hari, string $jam, array $grup, string $personal, array $uid, array $hp): int
    {
        $peserta = [];
        foreach ($uid as $id) {
            if (($hp[$id]['hp'] ?? '') !== '') {
                $peserta[$hp[$id]['hp']] = $hp[$id]['nama'];
            }
        }
        $hariNama = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'][$hari->dayOfWeek];
        $bulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'][$hari->month];
        $kapanTeks = "$hariNama, {$hari->day} $bulan {$hari->year}".($jam !== '' ? " · $jam".(! empty($a['end']) ? '–'.substr((string) $a['end'], 0, 5) : '').' WIB' : ' · sepanjang hari');
        $inti = "📅 *{$kapan}: ".($a['title'] ?? 'Agenda')."*\n🗓️ {$kapanTeks}"
            .(! empty($a['lokasi']) ? "\n📍 ".$a['lokasi'] : '')
            .(! empty($a['seriPola']) && $kapan === 'Agenda baru' ? "\n🔁 ".$a['seriPola'] : '')
            .(! empty($a['ket']) ? "\n\n".$a['ket'] : '');

        $n = 0;
        $diGrup = [];
        try {
            $semuaGrup = $grup ? Gowa::grup(true) : [];
        } catch (Throwable $e) {
            Log::warning('agenda WA: grup tidak terbaca: '.$e->getMessage());
            $semuaGrup = [];
        }
        foreach ($semuaGrup as $g) {
            if (! in_array($g['jid'], $grup, true)) {
                continue;
            }
            $tag = array_values(array_intersect(array_keys($peserta), $g['anggota']));
            foreach ($tag as $t) {
                $diGrup[$t] = true;
            }
            $teks = $inti.($tag ? "\n\n".implode(' ', array_map(fn ($t) => '@'.$t, $tag)) : '');
            try {
                Gowa::kirim($g['jid'], $teks, $tag);
                $n++;
            } catch (Throwable $e) {
                Log::warning('agenda WA grup '.$g['nama'].': '.$e->getMessage());
            }
        }
        foreach ($peserta as $nomor => $nama) {
            if ($personal === 'semua' || ($personal === 'sisa' && ! isset($diGrup[$nomor]))) {
                try {
                    Gowa::kirim($nomor, "Halo {$nama},\n\n".$inti);
                    $n++;
                } catch (Throwable $e) {
                    Log::warning('agenda WA personal '.$nama.': '.$e->getMessage());
                }
            }
        }

        return $n;
    }
}
