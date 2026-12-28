<?php

namespace App\Modules\Radar\Services;

use App\Auth\OfficeAccess;
use App\Modules\Bd\Services\BdState;
use App\Modules\Event\Services\EventRecords;
use App\Modules\Event\Services\EventState;
use App\Modules\Marketing\Services\MarketingState;
use App\Modules\Reservasi\Services\ReservasiRecords;
use App\Modules\Ticketing\Services\BoxOffice;
use Throwable;

/**
 * Reads the four source modules for Radar (laksamana-office deploy/radar,
 * muat() + satukan()). Radar holds no data of its own and writes nothing.
 *
 * Every source is read on its own: one module that fails must not take the
 * page down — Radar is used exactly when something is wrong. A failed source
 * is reported in `sumber` (the red strip that names it), never hidden.
 *
 * Unlike the old page, this runs on the server, so it also decides what leaves
 * it: a Radar holder does not hold the source modules, so they get the
 * narrow Radar shapes only (no CRM, no proofs), and money figures only when
 * they are a Head, a Radar admin or a superadmin (radarBolehUang).
 */
class RadarBoard
{
    private const SUMBER = ['mkt' => 'Marketing', 'evt' => 'Event', 'rsv' => 'Reservasi', 'bd' => 'BD OS', 'hib' => 'Entertainment'];

    public function __construct(
        private readonly OfficeAccess $access,
        private readonly MarketingState $marketing,
        private readonly EventState $event,
        private readonly ReservasiRecords $reservasi,
        private readonly BdState $bd,
        private readonly EventRecords $records,
        private readonly BoxOffice $tickets,
    ) {}

    /** radarBolehUang(): Head in the Tim column, or admin of radar / superadmin. */
    public function mayViewMoney(string $userId): bool
    {
        if ($this->access->isModuleAdmin($userId, 'radar')) {
            return true;
        }
        $u = $this->access->userById($userId);

        return RadarRules::isHead((string) ($u['keterangan'] ?? ''));
    }

    /**
     * The board for [from, to]: agenda (Marketing + VIP + Event, only what will
     * happen), reservations (every status — the page filters), F&B formats for
     * the filter, and per-source status.
     */
    public function board(string $from, string $to, bool $money): array
    {
        $sumber = [];
        // Narrow bundles: agenda inputs for [from, to] plus the whole-table
        // counts the board reports as `n` — never the full state blobs.
        $mkt = $this->try('mkt', fn () => [
            'events' => $this->marketing->eventsForRange($from, $to),
            'vip' => $this->marketing->vipForRange($from, $to),
            'fbFormats' => $this->marketing->setting('fbFormats'),
            'nEvents' => $this->marketing->countEvents(),
        ], $sumber);
        $evt = $this->try('evt', fn () => [
            'events' => $this->event->eventsForRange($from, $to),
            'nEvents' => $this->event->countEvents(),
        ], $sumber);
        // Daily entertainment (Event › Talent Schedule): its own list, never mixed into the agenda or pax.
        $hib = $this->try('hib', fn () => $this->event->talentForRange($from, $to), $sumber);
        $rsv = $this->try('rsv', fn () => $this->reservasi->list($from, $to), $sumber);

        $mktEvents = is_array($mkt) ? (is_array($mkt['events'] ?? null) ? $mkt['events'] : []) : [];
        $mktVip = is_array($mkt) ? (is_array($mkt['vip'] ?? null) ? $mkt['vip'] : []) : [];
        $evtEvents = is_array($evt) ? (is_array($evt['events'] ?? null) ? $evt['events'] : []) : [];
        $agenda = RadarRules::agenda($mktEvents, $mktVip, array_map($this->realCapacity(...), $evtEvents), $from, $to);

        $reservations = [];
        foreach (is_array($rsv) ? $rsv : [] as $r) {
            if (is_array($r) && ! empty($r['date'])) {
                $reservations[] = RadarRules::reservation($r, $money);
            }
        }

        $sumber['mkt']['n'] = is_array($mkt) ? (int) ($mkt['nEvents'] ?? 0) : 0;
        $sumber['evt']['n'] = is_array($evt) ? (int) ($evt['nEvents'] ?? 0) : 0;
        $sumber['hib']['n'] = is_array($hib) ? count($hib) : 0;
        $sumber['rsv']['n'] = count(array_filter($reservations, fn ($r) => ! RadarRules::isCancelled($r)));

        $fb = is_array($mkt) && is_array($mkt['fbFormats'] ?? null) ? array_values($mkt['fbFormats']) : null;

        return [
            'agenda' => $agenda,
            'reservations' => $reservations,
            'hiburan' => is_array($hib) ? $hib : [],
            'fbFormats' => $fb,
            'sumber' => array_values($sumber),
            'bolehUang' => $money,
            'from' => $from,
            'to' => $to,
        ];
    }

    /**
     * A ticketed event shows the places it really sells, not the number typed on
     * its form. The typed one stays when there is no plan yet or it cannot be read.
     */
    private function realCapacity(mixed $event): mixed
    {
        if (! is_array($event) || empty($event['is_ticketed'])) {
            return $event;
        }
        $n = rescue(fn () => array_sum($this->tickets->places((string) ($event['id'] ?? ''))), 0);

        return $n > 0 ? ['capacity' => $n] + $event : $event;
    }

    /**
     * One agenda item for the detail panel and the Detail Lengkap page, in the
     * narrow shape of its source. null = not found or not on the board (only
     * what will happen is shown, so only that can be opened).
     */
    public function detail(string $sumber, string $id, bool $money): ?array
    {
        if ($sumber === 'evt') {
            $e = $this->event->emsRow('events', $id);
            if (! $e) {
                return null;
            }
            $e = $this->realCapacity($e);
            $a = RadarRules::agenda([], [], [$e], '0000-00-00', '9999-12-31')[0] ?? null;
            if (! $a) {
                return null;
            }
            $talents = [];
            foreach ($this->event->emsRows('schedules', ['event_id' => $id]) as $sc) {
                if (! is_array($sc)) {
                    continue;
                }
                $t = $this->event->emsRow('talents', (string) ($sc['talent_id'] ?? ''));
                $talents[] = ['nama' => (string) ($t ? ($t['name'] ?? $t['nama'] ?? '') : '') ?: '(talent)',
                    'jam' => (string) ($sc['start_time'] ?? ''), 'tipe' => (string) ($sc['performance_type'] ?? '')];
            }

            return $a + ['event' => [
                'venue' => (string) ($e['venue'] ?? ''), 'category' => (string) ($e['category'] ?? ''),
                'capacity' => $e['capacity'] ?? null, 'pic' => (string) ($e['pic'] ?? ''), 'co_pic' => (string) ($e['co_pic'] ?? ''),
                'theme' => (string) ($e['theme'] ?? ''), 'is_ticketed' => (bool) ($e['is_ticketed'] ?? false),
                'description' => (string) ($e['description'] ?? ''),
            ], 'talents' => $talents];
        }
        if ($sumber !== 'mkt' && $sumber !== 'vip') {
            return null;
        }

        $row = $sumber === 'mkt' ? $this->marketing->rowById('events', $id) : $this->marketing->vipById($id);
        if (! $row) {
            return null;
        }
        $a = $sumber === 'mkt'
            ? (RadarRules::agenda([$row], [], [], '0000-00-00', '9999-12-31')[0] ?? null)
            : (RadarRules::agenda([], [$row], [], '0000-00-00', '9999-12-31')[0] ?? null);
        if (! $a) {
            return null;
        }
        $client = $this->marketing->rowById('clients', (string) ($row['clientId'] ?? ''));
        $klien = $client ? [
            'nama' => (string) ($client['nama'] ?? $client['name'] ?? ''), 'perusahaan' => (string) ($client['perusahaan'] ?? ''),
            'pic' => (string) ($client['pic'] ?? ''), 'hp' => (string) ($client['hp'] ?? ''),
        ] : null;
        $pic = $this->marketing->rowById('users', (string) ($row['mktPIC'] ?? ''));
        $picNama = $pic ? (string) ($pic['name'] ?? $pic['nama'] ?? '') : (string) ($row['mktPIC'] ?? '');

        if ($sumber === 'vip') {
            return $a + ['vip' => [
                'mktPIC' => $picNama, 'hp' => (string) ($row['hp'] ?? ''), 'perusahaan' => (string) ($row['perusahaan'] ?? ''),
                'catatan' => (string) ($row['catatan'] ?? ''),
                'dp' => RadarRules::vipDp($row, $money),
                'lampiran' => RadarRules::vipFiles($row),
            ], 'klien' => $klien];
        }

        $detail = RadarRules::detailForBoard(is_array($row['detail'] ?? null) ? $row['detail'] : [], $money);

        return $a + ['mkt' => [
            'mktPIC' => $picNama,
            'pembayaran' => $money ? count(is_array($row['payments'] ?? null) ? $row['payments'] : []) : null,
            'detail' => (object) $detail,
        ], 'klien' => $klien];
    }

    /**
     * May this caller open Marketing file $key through Radar? Only attachments
     * of a Marketing event on the board, in a detail field the caller may see.
     * Marketing files also hold payment receipts, which a Radar holder must not
     * reach by guessing a key.
     */
    /**
     * Ticket sales of a ticketed event on the board, with what each ticket gets:
     * the categories, packages and menu posters of the event briefing (E.3).
     */
    public function tiket(string $eventId): array
    {
        $b = $this->briefing($eventId);
        $text = fn (mixed $v) => is_scalar($v) ? (string) $v : '';
        $list = fn (string $k) => array_values(array_filter(is_array($b[$k] ?? null) ? $b[$k] : [], 'is_array'));

        return $this->tickets->salesSummary($eventId) + [
            'paket' => array_map(fn ($k) => [
                'nama' => $text($k['nama'] ?? ''), 'paket' => $text($k['paket'] ?? ''), 'area' => $text($k['area'] ?? ''),
                'harga' => (int) ($k['harga'] ?? 0), 'free' => (bool) ($k['free'] ?? false),
            ], $list('kategori')),
            'catatanPaket' => $text($b['catatanPaket'] ?? ''),
            'menu' => array_map(fn ($f) => ['key' => $text($f['key'] ?? ''), 'name' => $text($f['name'] ?? ''), 'ket' => $text($f['ket'] ?? '')], $list('posterMenu')),
        ];
    }

    /** Is $key a menu poster of a ticketed event on the board? Nothing else of the briefing opens. */
    public function menuAllowed(string $key): bool
    {
        foreach ($this->event->emsRows('events') as $e) {
            if (! is_array($e) || empty($e['is_ticketed']) || ! RadarRules::willHappen(['sumber' => 'evt', 'status' => $e['status'] ?? ''])) {
                continue;
            }
            foreach ($this->briefing((string) ($e['id'] ?? ''))['posterMenu'] ?? [] as $f) {
                if (($f['key'] ?? null) === $key) {
                    return true;
                }
            }
        }

        return false;
    }

    private function briefing(string $eventId): array
    {
        $b = $this->records->detail($eventId)['record']['briefing'] ?? [];

        return is_array($b) ? $b : [];
    }

    public function attachmentAllowed(string $key, bool $money): bool
    {
        foreach ($this->marketing->eventsWithStatus(RadarRules::MKT_JALAN) as $e) {
            if (! is_array($e) || ! RadarRules::willHappen(['sumber' => 'mkt', 'status' => $e['status'] ?? ''])) {
                continue;
            }
            $d = RadarRules::detailForBoard(is_array($e['detail'] ?? null) ? $e['detail'] : [], $money);
            if (in_array($key, RadarRules::attachmentKeys($d), true)) {
                return true;
            }
        }

        return false;
    }

    /** Is $key a supporting document of a VIP reservation on the board? Its DP proofs never are. */
    public function vipFileAllowed(string $key): bool
    {
        foreach ($this->marketing->vipMentioning($key) as $v) {
            // agenda() is the same gate the detail uses: a cancelled reservation closes its files too.
            if (in_array($key, array_column(RadarRules::vipFiles($v), 'key'), true)
                && RadarRules::agenda([], [$v], [], '0000-00-00', '9999-12-31') !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The daily MC / DJ / Band roster of [from, to] alone (Management Compass ›
     * Entertainment). null = Event could not be read.
     */
    public function hiburan(string $from, string $to): ?array
    {
        try {
            return $this->event->talentForRange($from, $to);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{promos:list<array>,arsip:int,sumber:array} */
    public function promos(string $today): array
    {
        $sumber = [];
        // Only the `promos` setting is needed — never the whole BD state.
        $bd = $this->try('bd', fn () => $this->bd->setting('promos', []), $sumber);

        return RadarRules::promos(is_array($bd) ? $bd : [], $today)
            + ['sumber' => array_values($sumber)];
    }

    private function try(string $id, \Closure $read, array &$sumber): mixed
    {
        try {
            $v = $read();
            $sumber[$id] = ['id' => $id, 'nama' => self::SUMBER[$id], 'ok' => true, 'pesan' => ''];

            return $v;
        } catch (Throwable $e) {
            report($e);
            $sumber[$id] = ['id' => $id, 'nama' => self::SUMBER[$id], 'ok' => false, 'pesan' => 'tidak terhubung'];

            return null;
        }
    }
}
