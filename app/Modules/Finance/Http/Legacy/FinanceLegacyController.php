<?php

namespace App\Modules\Finance\Http\Legacy;

use App\Modules\Finance\Services\Brankas;
use App\Modules\Finance\Services\Invoices;
use App\Modules\Finance\Services\KasKecil;
use App\Support\Legacy\Envelope;
use App\Support\Legacy\LegacyController;
use App\Support\Legacy\LegacyRequest;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Stand-in for finance-mysql/api.php — `/finance-api-mysql/api.php`.
 *
 * `action` is read from the QUERY STRING first (then the body, else getAll —
 * for POST too). Every action is open, as legacy (security follow-up #6).
 * Errors keep ok:false + HTTP 200 with the cPanel hints of petunjuk_galat().
 *
 * Ported: Kas Kecil + Akses Halaman (#25), Brankas (#26), invoices & kwitansi (#27).
 */
class FinanceLegacyController extends LegacyController
{
    protected string $defaultGetAction = 'getAll';

    protected bool $actionFromQueryFirst = true;

    public function __construct(
        private readonly KasKecil $kas,
        private readonly Brankas $brankas,
        private readonly Invoices $inv,
    ) {}

    protected function dispatch(LegacyRequest $req): Response
    {
        $b = $req->body;
        $id = $b['id'] ?? 0;

        return match ($req->action) {
            'getAll' => Envelope::okData($this->kas->read()),
            'simpanTrx' => Envelope::okData($this->kas->saveTrx($b)),
            'hapusTrx' => Envelope::okData($this->kas->deleteTrx($id)),
            'tandai' => Envelope::okData($this->kas->mark($id, isset($b['field']) ? KasKecil::s($b['field']) : '', ! empty($b['nilai']))),

            'simpanPos' => Envelope::okData($this->kas->saveListItem('kk_pos', $b)),
            'nonaktifPos' => Envelope::okData($this->kas->setActive('kk_pos', $id, false)),
            'aktifPos' => Envelope::okData($this->kas->setActive('kk_pos', $id, true)),
            'hapusPos' => Envelope::okData($this->kas->deleteListItem('kk_pos', $id)),

            'simpanKategori' => Envelope::okData($this->kas->saveListItem('kk_kategori', $b)),
            'nonaktifKategori' => Envelope::okData($this->kas->setActive('kk_kategori', $id, false)),
            'aktifKategori' => Envelope::okData($this->kas->setActive('kk_kategori', $id, true)),
            'hapusKategori' => Envelope::okData($this->kas->deleteListItem('kk_kategori', $id)),

            'simpanAkses' => Envelope::okData($this->kas->saveAkses($b['peta'] ?? null)),
            'simpanPeran' => Envelope::okData($this->kas->saveRole($b)),

            'ping' => Envelope::okData($this->kas->ping()),
            'stats' => Envelope::okData($this->kas->stats()),

            // Brankas (#26): the vault blob, its page matrix and roles; bayarSave is Kas Kecil's narrow writer
            'brankasGet' => Envelope::okData($this->brankas->read()),
            'brankasSave' => self::brankasReply($this->brankas->save($b['data'] ?? null, $b['oleh'] ?? null, $b['baseVer'] ?? null)),
            'bayarSave' => self::brankasReply($this->brankas->saveBayar($b['bayar'] ?? null, $b['oleh'] ?? null, $b['baseVer'] ?? null)),
            'brankasAkses' => Envelope::okData($this->brankas->saveAkses($b['peta'] ?? null)),
            'brankasPeran' => Envelope::okData($this->brankas->saveRole($b)),

            // Invoices & kwitansi (#27). invMinta/invStatus/invBerkas are called by Reservasi and Marketing.
            'invMinta' => Envelope::okData($this->inv->request($b)),
            'invStatus' => Envelope::okData($this->inv->statuses(isset($b['res']) && is_array($b['res'])
                ? $b['res'] : (($q = $req->http->query('res')) !== null && $q !== '' ? explode(',', KasKecil::s($q)) : []))),
            'invBerkas' => Envelope::okData($this->inv->file($b['resId'] ?? $req->http->query('resId', ''))),
            'invDaftar' => Envelope::okData(['list' => $this->inv->list(), 'setting' => $this->inv->settings(), 'penanda' => $this->inv->signatories(true)]),
            'invAntre' => Envelope::okData($this->inv->queueCount()),
            'invPenandaSimpan' => Envelope::okData($this->inv->saveSignatory(isset($b['data']) && is_array($b['data']) ? $b['data'] : $b)),
            'invPenandaHapus' => Envelope::okData($this->inv->deleteSignatory($b['penandaId'] ?? '')),
            'invPutus' => Envelope::okData($this->inv->decide($b)),
            'invSetting' => Envelope::okData($this->inv->saveSettings(isset($b['data']) && is_array($b['data']) ? $b['data'] : $b)),
            // Marketing edits the text (Kepada / U.P / Keterangan) of its issued invoice.
            'invUbah' => Envelope::okData($this->inv->updateText($b + ['oleh' => $b['oleh'] ?? ''])),
            default => Envelope::error('Aksi tidak dikenal: '.$req->action),
        };
    }

    /**
     * brankas_balas — a stale baseVer is ok:false (not ok:true with a marker):
     * an old client that only checks `ok` would read the marker as saved.
     */
    private static function brankasReply(array $h): Response
    {
        return ! empty($h['conflict'])
            ? Envelope::error('conflict', 200, ['conflict' => true, 'oleh' => $h['oleh'], 'ver' => $h['ver']])
            : Envelope::okData($h);
    }

    /** Legacy wraps every message in petunjuk_galat() (cPanel hints for 1044/1049/1045). */
    protected function failure(Throwable $e): Response
    {
        $res = parent::failure($e);
        $body = json_decode((string) $res->getContent(), true);

        return Envelope::error(KasKecil::hint((string) ($body['error'] ?? '')));
    }
}
