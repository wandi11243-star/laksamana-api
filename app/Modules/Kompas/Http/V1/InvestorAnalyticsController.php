<?php

namespace App\Modules\Kompas\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Finance\Services\Brankas;
use App\Modules\Kompas\Services\EsbProfitLoss;
use App\Modules\Kompas\Services\EsbSales;
use App\Modules\Kompas\Services\InvestorAnalytics;
use App\Modules\Kompas\Services\InvestorSetelan;
use App\Modules\Marketing\Services\MarketingFiles;
use App\Modules\Radar\Services\RadarBoard;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /api/v1/kompas/investor (module investor; uploading/deleting reports needs
 * its admin) and /api/v1/kompas/analytics (module analytics; the page matrix
 * and roles need its admin). See docs/api/kompas.md.
 *
 * Versions: analytics data = its `updated_at` (If-Match required on PUT);
 * matrix / roles = a content hash. Reports are replaced whole per
 * (month, kind) by an admin, so they carry `at` but need no version.
 */
class InvestorAnalyticsController
{
    public function __construct(
        private readonly InvestorAnalytics $svc,
        private readonly OfficeAccess $access,
    ) {}

    // ─────────────────────────── investor ──

    public function summary(Request $r, InvestorSetelan $set): JsonResponse
    {
        if ($denied = $this->gate($r, 'investor')) {
            return $denied;
        }
        // every investor for the module admin and the admin / management roles (owner,
        // 29 Nov 2026); a plain investor only their own, whatever the matrix says
        // (server-side filter)
        $id = (string) $r->user()->getKey();
        $admin = $this->isAdmin($r, 'investor');
        $izin = $set->izin($id, $admin);
        $semua = $admin || InvestorSetelan::lihatSemua($izin);
        // admin and management see every management fee deposit and the full total;
        // a plain investor only the deposits not hidden (owner, 3 Dec 2026)
        $feeSemua = $admin || InvestorSetelan::lihatSemuaFee($izin);
        $viewer = ['id' => $id, 'name' => (string) ($this->access->userById($id)['name'] ?? '')];

        return ApiResponse::ok($this->svc->summary($viewer, $semua, $feeSemua), ['canUpload' => $admin]);
    }

    public function agenda(Request $r): JsonResponse
    {
        return $this->gate($r, 'investor') ?? ApiResponse::ok($this->svc->agenda());
    }

    /** GET investor/calendar?dari=&sampai= — events (also past) + reservations per day; at most 62 days. */
    public function calendar(Request $r, InvestorSetelan $set): JsonResponse
    {
        // everyone who may open Upcoming Event sees the calendar (owner, 28 Nov 2026)
        if ($deny = $this->gateInvestor($r, $set, 'event')) {
            return $deny;
        }
        $dari = (string) $r->query('dari', '');
        $sampai = (string) $r->query('sampai', '');
        $ok = fn (string $t) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $t) === 1;
        if (! $ok($dari) || ! $ok($sampai) || $dari > $sampai || (strtotime($sampai) - strtotime($dari)) > 62 * 86400) {
            return ApiResponse::error('invalid_request', 'dari/sampai harus YYYY-MM-DD, paling jauh 62 hari.', 422);
        }

        return ApiResponse::ok($this->svc->kalender($dari, $sampai));
    }

    /**
     * GET investor/agenda/{sumber}/{id} — one event's detail, the Radar detail
     * (owner, 4 Dec 2026). Page `eventdetail`: level 1 without money figures,
     * level 2 full, like a Radar admin.
     */
    public function eventDetail(Request $r, InvestorSetelan $set, RadarBoard $board, string $sumber, string $id): JsonResponse
    {
        if ($deny = $this->gateInvestor($r, $set, 'eventdetail')) {
            return $deny;
        }
        $uang = $this->eventUang($r, $set);
        $row = $board->detail($sumber, $id, $uang);

        return $row
            ? ApiResponse::ok($row + ['bolehUang' => $uang])
            : ApiResponse::error('not_found', 'Event not found, or no longer scheduled in its own module.', 404);
    }

    /** GET investor/files/{key} — an attachment of a Marketing event, within what the detail above may show. */
    public function eventFile(Request $r, InvestorSetelan $set, RadarBoard $board, MarketingFiles $files, string $key): Response
    {
        if ($deny = $this->gateInvestor($r, $set, 'eventdetail')) {
            return $deny;
        }
        if (! $board->attachmentAllowed($key, $this->eventUang($r, $set))) {
            return ApiResponse::error('not_found', 'No such attachment.', 404);
        }

        return $files->stream($key);
    }

    /** GET investor/entertainment?dari=&sampai= — the MC / DJ / Band roster (page `hiburan`); at most 62 days. */
    public function entertainment(Request $r, InvestorSetelan $set, RadarBoard $board): JsonResponse
    {
        if ($deny = $this->gateInvestor($r, $set, 'hiburan')) {
            return $deny;
        }
        $dari = (string) $r->query('dari', '');
        $sampai = (string) $r->query('sampai', '');
        $ok = fn (string $t) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $t) === 1;
        if (! $ok($dari) || ! $ok($sampai) || $dari > $sampai || (strtotime($sampai) - strtotime($dari)) > 62 * 86400) {
            return ApiResponse::error('invalid_request', 'dari/sampai harus YYYY-MM-DD, paling jauh 62 hari.', 422);
        }
        $hib = $board->hiburan($dari, $sampai);

        return ApiResponse::ok(['hiburan' => $hib ?? [], 'gagal' => $hib === null ? ['Event'] : []]);
    }

    private function eventUang(Request $r, InvestorSetelan $set): bool
    {
        return $set->izin((string) $r->user()->getKey(), $this->isAdmin($r, 'investor'))['tingkat']['eventdetail'] >= 2;
    }

    public function reports(Request $r): JsonResponse
    {
        return $this->gate($r, 'investor') ?? ApiResponse::ok($this->svc->reports());
    }

    public function report(Request $r, string $bulan, string $jenis): Response
    {
        if ($denied = $this->gate($r, 'investor')) {
            return $denied;
        }
        $f = $this->svc->reportFile($bulan, $jenis);

        return is_string($f) ? ApiResponse::error('not_found', $f, 404)
            : response()->file($f['path'], ['Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.preg_replace('/[^A-Za-z0-9._ -]/', '_', $f['nama']).'"',
                'Cache-Control' => 'private, max-age=0, no-store']);
    }

    /** Body {dataBase64, fileName?}: a PDF (checked by content), ≤ 12 MB; replaces that month's report. Admin only. */
    public function putReport(Request $r, string $bulan, string $jenis): JsonResponse
    {
        if ($denied = $this->admin($r, 'investor')) {
            return $denied;
        }
        $out = $this->svc->saveReport($bulan, $jenis, $r->json()->all(), $this->actor($r));
        if (empty($out['ok'])) {
            return ApiResponse::error('invalid_request', $out['error'], 422);
        }
        unset($out['ok']);

        return ApiResponse::ok($out + ['lapor' => $this->svc->reports()]);
    }

    public function deleteReport(Request $r, string $bulan, string $jenis): JsonResponse
    {
        if ($denied = $this->admin($r, 'investor')) {
            return $denied;
        }
        $this->svc->deleteReport($bulan, $jenis);

        return ApiResponse::ok(['deleted' => true, 'lapor' => $this->svc->reports()]);
    }

    // ─────────────────────────── analytics ──

    public function analytics(Request $r): JsonResponse
    {
        if ($denied = $this->gate($r, 'analytics')) {
            return $denied;
        }
        $a = $this->svc->analytics();

        return ApiResponse::ok($a, ['version' => $a['ts'], 'accessVersion' => self::hash([$a['akses'], $a['peran']])]);
    }

    /** Body {data: {laporan, setting, …}} — the whole analytics state; If-Match = its version (ts). */
    public function putAnalytics(Request $r): JsonResponse
    {
        if ($denied = $this->gate($r, 'analytics')) {
            return $denied;
        }
        $v = self::version($r);
        if ($v === null || ! ctype_digit($v)) {
            return self::versionRequired();
        }
        // checked and written under the row lock (an_simpan), so two PUTs with one version cannot both pass
        $out = $this->svc->saveAnalytics($r->json('data'), $this->actor($r), (int) $v, true);
        if (! empty($out['conflict'])) {
            return ApiResponse::error('version_conflict', 'The analytics data was saved by someone else.', 409, ['version' => $out['ts']]);
        }

        return empty($out['ok']) ? ApiResponse::error('invalid_request', $out['error'], 422) : ApiResponse::ok(['saved' => true], ['version' => $out['ts']]);
    }

    /** Body {matrix: {role: {page: 0|1|2}}} and/or {roles: {'#<userId>': role}} — each replaces its whole map. Admin; If-Match = accessVersion. */
    public function putAccess(Request $r): JsonResponse
    {
        if ($denied = $this->admin($r, 'analytics')) {
            return $denied;
        }
        $v = self::version($r);
        if ($v === null) {
            return self::versionRequired();
        }
        $a = $this->svc->analytics();
        if (! hash_equals(self::hash([$a['akses'], $a['peran']]), $v)) {
            return ApiResponse::error('version_conflict', 'The access settings were changed by someone else.', 409);
        }
        $body = $r->json()->all();
        foreach (['matrix' => 'saveAnalyticsAccess', 'roles' => 'saveAnalyticsRoles'] as $key => $fn) {
            if (array_key_exists($key, $body)) {
                $out = $this->svc->$fn($body[$key]);
                if (empty($out['ok'])) {
                    return ApiResponse::error('invalid_request', $out['error'], 422);
                }
            }
        }
        $a = $this->svc->analytics();

        return ApiResponse::ok(['matrix' => $a['akses'], 'roles' => $a['peran']], ['accessVersion' => self::hash([$a['akses'], $a['peran']])]);
    }

    /**
     * GET /kompas/esb/sales?dari=&sampai=&page= — one page of POS ESB sales (port of
     * esbHalaman). Module analytics, cashier or kompas: the Analytics sync and the
     * Cashier "Isi POS dari ESB" button both use it. Writes nothing.
     */
    public function esbSales(Request $r, EsbSales $esb): JsonResponse
    {
        $id = (string) $r->user()->getKey();
        if (! $this->access->hasModule($id, 'analytics') && ! $this->access->hasModule($id, 'cashier') && ! $this->access->hasModule($id, 'kompas')) {
            return ApiResponse::error('module_not_granted', 'Your account has no access to module [analytics], [cashier] or [kompas].', 403);
        }
        $out = $esb->page((string) $r->query('dari', ''), (string) $r->query('sampai', ''), $r->query('page', 1));

        return $out['ok'] ? ApiResponse::ok($out['data']) : ApiResponse::error($out['code'], $out['error'], $out['status']);
    }

    /** GET esb/profit-loss?year=&branchIDs[]=&areaIDs[]= — ESB Core P&L month-to-month with EBITDA (Analytics › Pengeluaran). */
    public function esbProfitLoss(Request $r, EsbProfitLoss $esb): JsonResponse
    {
        if ($deny = $this->gate($r, 'analytics')) {
            return $deny;
        }
        $ids = fn (string $k) => array_values(array_filter((array) $r->query($k, []), fn ($v) => $v !== '' && $v !== null));
        $out = $esb->monthToMonth($r->query('year', date('Y')), $ids('branchIDs'), $ids('areaIDs'));

        return $out['ok'] ? ApiResponse::ok($out['data']) : ApiResponse::error($out['code'], $out['error'], $out['status']);
    }

    /** GET esb/profit-loss/saved?year= — the report saved by the last Refresh, plus the refresh history; never calls ESB. */
    public function esbProfitLossSaved(Request $r, EsbProfitLoss $esb, InvestorSetelan $set): JsonResponse
    {
        // Analytics, or Investor Compass with at least "Lihat" on its Laba Rugi page
        if ($this->gate($r, 'analytics') && ($deny = $this->gateInvestor($r, $set, 'labarugi'))) {
            return $deny;
        }
        $out = $esb->simpanan($r->query('year', date('Y')));

        return $out['ok'] ? ApiResponse::ok($out['data']) : ApiResponse::error($out['code'], $out['error'], $out['status']);
    }

    /** POST esb/profit-loss/refresh {year} — asks ESB again, saves the report and logs who refreshed when. */
    public function esbProfitLossRefresh(Request $r, EsbProfitLoss $esb): JsonResponse
    {
        // Analytics only: Investor Compass reads the report Analytics refreshed (owner, 28 Nov 2026)
        if ($deny = $this->gate($r, 'analytics')) {
            return $deny;
        }
        $out = $esb->refresh($r->input('year', date('Y')), $this->actor($r));

        return $out['ok'] ? ApiResponse::ok($out['data']) : ApiResponse::error($out['code'], $out['error'], $out['status']);
    }

    // ─────────────────────────── investor settings & management fee ──

    /** GET investor/settings — the viewer's levels; matrix and roles for "akses" viewers; the fee composition for the admin. */
    public function investorSettings(Request $r, InvestorSetelan $set): JsonResponse
    {
        if ($deny = $this->gate($r, 'investor')) {
            return $deny;
        }
        $uid = (string) $r->user()->getKey();
        $admin = $this->isAdmin($r, 'investor');
        $izin = $set->izin($uid, $admin);
        $s = $set->baca();
        $out = ['saya' => $izin, 'bawaan' => InvestorSetelan::BAWAAN, 'peranList' => InvestorSetelan::PERAN, 'halaman' => InvestorSetelan::HALAMAN];
        if ($izin['tingkat']['akses'] >= 1) {
            $out += ['matrix' => $s['matrix'], 'roles' => $s['roles'], 'lihatSemua' => $s['lihatSemua'] + InvestorSetelan::LIHAT_SEMUA_BAWAAN];
        }
        if ($izin['admin']) {
            $out['fee'] = $s['fee'];
            // the 2-slot split (owner, 4 Dec 2026) and the Brankas records it may read from
            $out['slot'] = $s['slot'];
            try {
                $inv = app(Brankas::class)->read()['data']['investor'] ?? null;
            } catch (\Throwable) {
                $inv = null;
            }
            $out['slotPilihan'] = InvestorSetelan::pilihanRekaman($inv);
        }

        return ApiResponse::ok($out, ['version' => InvestorSetelan::versi($s)]);
    }

    /** PUT investor/settings {matrix?, roles?, lihatSemua?, fee?, slot?} — investor admin only; If-Match = version. */
    public function putInvestorSettings(Request $r, InvestorSetelan $set): JsonResponse
    {
        // the investor module admin, or someone whose investor role is admin
        if ($deny = $this->gateInvestor($r, $set, 'akses', 2)) {
            return $deny;
        }
        $v = self::version($r);
        if ($v === null) {
            return self::versionRequired();
        }
        if (! hash_equals(InvestorSetelan::versi($set->baca()), $v)) {
            return ApiResponse::error('version_conflict', 'The investor settings were changed by someone else.', 409);
        }
        $out = $set->simpan($r->json()->all());
        if (! $out['ok']) {
            return ApiResponse::error('invalid_request', $out['error'], 422);
        }

        return ApiResponse::ok(['saved' => true], ['version' => InvestorSetelan::versi($out['data'])]);
    }

    /**
     * PUT investor/management-fee/{kunci}/tampil {tampil: bool} — shows or hides
     * one management fee deposit from plain investors (owner, 3 Dec 2026). The
     * admin and management roles (and the module admin) may set it; they always
     * see every deposit themselves. One deposit per call, so two people toggling
     * different rows never collide.
     */
    public function feeTampil(Request $r, InvestorSetelan $set, string $kunci): JsonResponse
    {
        if ($deny = $this->gate($r, 'investor')) {
            return $deny;
        }
        $admin = $this->isAdmin($r, 'investor');
        if (! $admin && ! InvestorSetelan::lihatSemuaFee($set->izin((string) $r->user()->getKey(), false))) {
            return ApiResponse::error('forbidden', 'Only the admin and management roles may choose what investors see.', 403);
        }
        if (! preg_match('/^[0-9a-f]{16}$/', $kunci)) {
            return ApiResponse::error('invalid_request', 'Unknown management fee deposit.', 422);
        }
        $tampil = $r->json('tampil');
        if (! is_bool($tampil)) {
            return ApiResponse::error('invalid_request', 'tampil must be true or false.', 422);
        }
        $s = $set->aturTampilFee($kunci, $tampil);

        return ApiResponse::ok(['id' => $kunci, 'tampil' => $tampil], ['version' => InvestorSetelan::versi($s)]);
    }

    /**
     * GET investor/management-fee?sumber=fee|slot|gabung — deposits per month; the
     * viewer's share; every recipient. `slot` = the dividends of the 2-slot record
     * (PT. Laksamana Indonesia Nusantara) split by its own composition; `gabung` =
     * both together (owner, 4 Dec 2026). Default `fee`.
     */
    public function managementFee(Request $r, InvestorSetelan $set): JsonResponse
    {
        if ($deny = $this->gateInvestor($r, $set, 'fee')) {
            return $deny;
        }

        $uid = (string) $r->user()->getKey();
        $sumber = (string) $r->query('sumber', 'fee');
        $out = $set->managementFee($uid, true, $sumber); // owner, 30 Nov 2026: whoever opens the fee page sees every recipient
        // the capital return below counts the management fee share only, whatever the tab
        $feeSaya = $out['sumber'] === 'slot' ? ($set->managementFee($uid, true, 'fee')['saya'] ?? null) : $out['saya'];

        // Capital return (owner, 29 Nov 2026): for someone who is both an investor and a
        // fee recipient — their own dividends plus their own fee share, against their capital.
        $out['balikModal'] = null;
        if ($feeSaya !== null && $feeSaya['persenFee'] !== null) {
            $div = $this->svc->dividends(['id' => $uid, 'name' => (string) ($this->access->userById($uid)['name'] ?? '')], false);
            $modal = (float) ($div['modal'] ?? 0);
            if ($modal > 0) {
                $dividen = (float) ($div['total'] ?? 0);
                $fee = (float) ($feeSaya['nominalFee'] ?? 0);
                $out['balikModal'] = ['modal' => $modal, 'dividen' => $dividen, 'fee' => $fee,
                    'persen' => round(($dividen + $fee) / $modal * 100, 1)];
            }
        }

        return ApiResponse::ok($out);
    }

    // ─────────────────────────── helpers ──

    /** Module investor plus at least $min on that Investor Compass page. */
    private function gateInvestor(Request $r, InvestorSetelan $set, string $hal, int $min = 1): ?JsonResponse
    {
        if ($deny = $this->gate($r, 'investor')) {
            return $deny;
        }
        $izin = $set->izin((string) $r->user()->getKey(), $this->isAdmin($r, 'investor'));

        return $izin['tingkat'][$hal] >= $min ? null
            : ApiResponse::error('forbidden', "No access to the investor page [$hal].", 403);
    }

    private function gate(Request $r, string $module): ?JsonResponse
    {
        return $this->access->hasModule((string) $r->user()->getKey(), $module) ? null
            : ApiResponse::error('module_not_granted', "Your account has no access to module [$module].", 403);
    }

    private function admin(Request $r, string $module): ?JsonResponse
    {
        return $this->gate($r, $module) ?? ($this->isAdmin($r, $module) ? null
            : ApiResponse::error('forbidden', "Admin rights for module [$module] required.", 403));
    }

    private function isAdmin(Request $r, string $module): bool
    {
        return $this->access->isModuleAdmin((string) $r->user()->getKey(), $module);
    }

    private function actor(Request $r): string
    {
        $id = (string) $r->user()->getKey();

        return (string) ($this->access->userById($id)['name'] ?? $id);
    }

    private static function hash(mixed $v): string
    {
        return substr(sha1(json_encode($v, JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    private static function version(Request $r): ?string
    {
        $h = $r->header('If-Match');
        $v = is_string($h) && $h !== '' ? trim($h, ' "W/') : $r->query('version');

        return is_string($v) && $v !== '' ? $v : null;
    }

    private static function versionRequired(): JsonResponse
    {
        return ApiResponse::error('version_required', 'Send the version you loaded as If-Match (or ?version=).', 428);
    }
}
