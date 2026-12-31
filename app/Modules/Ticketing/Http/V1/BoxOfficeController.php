<?php

namespace App\Modules\Ticketing\Http\V1;

use App\Modules\Ticketing\Services\BoxOffice;
use App\Modules\Ticketing\Services\BoxOfficeError;
use App\Modules\Ticketing\Services\SeatLayout;
use App\Modules\Ticketing\Services\TicketPromo;
use App\Modules\Ticketing\Services\TicketRecap;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** /api/v1/event — tickets sold by the office crew (docs/api/event.md "Box office"). */
class BoxOfficeController
{
    public function __construct(private readonly BoxOffice $box, private readonly TicketRecap $recap, private readonly SeatLayout $layout, private readonly TicketPromo $promos) {}

    public function orders(Request $r, string $id): JsonResponse
    {
        $f = $r->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'kolom' => ['nullable', Rule::in(['semua', 'meja', 'kursi', 'nama', 'hp'])],
            'status' => ['nullable', Rule::in(['belum', 'dp', 'lunas', 'batal', 'refund'])],
            'area' => ['nullable', 'string', 'max:60'],
            'category' => ['nullable', 'string', 'max:60'],
            'method' => ['nullable', Rule::in(BoxOffice::METHODS)],
            'sort' => ['nullable', Rule::in(['name', 'seats', 'tickets', 'total', 'paid', 'remaining', 'status', 'channel'])],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['integer', 'min:1'],
            'perPage' => ['integer', 'min:1', 'max:100'],
        ]);
        $f = array_filter($f, fn ($v) => $v !== null);
        foreach (['page', 'perPage'] as $k) {
            if (isset($f[$k])) {
                $f[$k] = (int) $f[$k];
            }
        }
        try {
            $res = $this->box->orders($id, $f);
        } catch (BoxOfficeError $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }

        return ApiResponse::ok($res['rows'], ['total' => $res['total'], 'page' => $res['page'], 'perPage' => $res['perPage'], 'areas' => $res['areas'], 'categories' => $res['categories']]);
    }

    public function void(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate(['reason' => ['required', 'string', 'max:200'], 'key' => ['nullable', 'string', 'max:64']]);

        return $this->answer(fn () => $this->box->voidPayment($orderId, $in['reason'], self::by($r), $in['key'] ?? null));
    }

    public function contact(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate(['name' => ['required', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:32'], 'jenis' => ['nullable', Rule::in(['paket', 'tiket_saja', 'open_bill', 'voucher_makan'])], 'voucher' => ['nullable', 'string', 'max:200']]);

        return $this->answer(fn () => $this->box->updateContact($orderId, $in, self::by($r)));
    }

    public function correct(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate([
            'reason' => ['required', 'string', 'max:200'],
            'remove' => ['boolean'],
            'total' => ['integer', 'min:1', 'max:1000000000'],
            'payment' => ['array'],
            'payment.key' => ['required_with:payment', 'string', 'max:64'],
            'payment.method' => ['required_with:payment', Rule::in(BoxOffice::METHODS)],
            'payment.amount' => ['required_with:payment', 'integer', 'min:1', 'max:1000000000'],
        ]);
        foreach (['total'] as $k) {
            if (isset($in[$k])) {
                $in[$k] = (int) $in[$k];
            }
        }
        if (isset($in['payment'])) {
            $in['payment']['amount'] = (int) $in['payment']['amount'];
        }

        return $this->answer(fn () => $this->box->correct($orderId, $in, self::by($r)));
    }

    public function recap(Request $r): JsonResponse
    {
        $f = $this->recapFilter($r);
        $p = $r->validate(['page' => ['integer', 'min:1'], 'perPage' => ['integer', 'min:1', 'max:100']]);
        $res = $this->recap->read($f);
        $per = (int) ($p['perPage'] ?? 20);
        $total = count($res['rows']);
        $page = min((int) ($p['page'] ?? 1), max(1, (int) ceil($total / $per)));

        return ApiResponse::ok(
            ['summary' => $res['summary'], 'events' => $res['events'], 'rows' => array_slice($res['rows'], ($page - 1) * $per, $per)],
            ['total' => $total, 'page' => $page, 'perPage' => $per],
        );
    }

    /** The same lines as the screen, all of them, as a spreadsheet. */
    public function recapCsv(Request $r): StreamedResponse
    {
        $rows = $this->recap->read($this->recapFilter($r))['rows'];

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Excel reads UTF-8 only with a BOM
            // a name typed as "=..." must stay text in Excel, not become a formula
            $text = static fn (string $v) => preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;
            fputcsv($out, ['Tanggal bayar', 'Event', 'Nama', 'No. HP', 'Metode', 'Nominal', 'Jenis', 'Sisa tagihan', 'Tiket', 'Sumber', 'Ticket Only', 'Diterima oleh', 'Pemberi izin', 'Alasan', 'Direfund', 'Voucher snack', 'Voucher Makan'], ',', '"', '');
            foreach ($rows as $x) {
                fputcsv($out, [$x['date'], $text($x['event']), $text($x['name']), $text($x['phone']), $x['method'], ($x['out'] ? -$x['amount'] : $x['amount']), $x['kind'], $x['remaining'], $x['tickets'],
                    $x['channel'], $x['ticket_only'] ? 'ya' : '', $text($x['by']), $text($x['approver']), $text($x['reason']), $x['refunded'] ? 'ya' : '',
                    $text($x['voucher'] ?? ''), ($x['voucher_makan'] ?? false) ? 'ya' : ''], ',', '"', '');
            }
            fclose($out);
        }, 'rekap-tiket.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function recapFilter(Request $r): array
    {
        return array_filter($r->validate([
            'event_id' => ['nullable', 'string', 'max:64'],
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d'],
            'method' => ['nullable', 'string', 'max:20'],
        ]), fn ($v) => $v !== null);
    }

    public function events(): JsonResponse
    {
        return ApiResponse::ok($this->box->events());
    }

    public function plan(string $id): JsonResponse
    {
        return $this->answer(fn () => $this->box->plan($id));
    }

    public function book(Request $r, string $id): JsonResponse
    {
        $in = $r->validate([
            'key' => ['required', 'string', 'max:64'],
            'channel' => ['required', Rule::in(['pesan_dulu', 'on_the_spot'])],
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'ticket_only' => ['boolean'],
            'open_bill' => ['boolean'],
            'voucher_makan' => ['boolean'],
            ...self::extraRules(),
            'voucher' => ['nullable', 'string', 'max:200'],
            'promo_id' => ['nullable', 'string', 'max:64'],
            'seats' => ['array', 'max:100'],
            'seats.*.id' => ['required', 'string', 'max:64', 'distinct'],
            'seats.*.price' => ['integer', 'min:0', 'max:100000000'],
            'seats.*.reason' => ['nullable', 'string', 'max:200'],
            'general' => ['array', 'max:5'],
            'general.*.class_id' => ['required', 'string', 'max:64', 'distinct'],
            'general.*.qty' => ['required', 'integer', 'min:1', 'max:100'],
            'general.*.price' => ['integer', 'min:0', 'max:100000000'],
            'general.*.reason' => ['nullable', 'string', 'max:200'],
            'payment' => ['array'],
            ...self::paymentRules('payment.', 'required_with:payment'),
        ]);
        $in['phone'] = (string) ($in['phone'] ?? '');
        $in['notes'] = (string) ($in['notes'] ?? '');

        return $this->answer(fn () => $this->box->book($id, $in, self::by($r)), 201);
    }

    public function addSeats(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate([
            'key' => ['required', 'string', 'max:64'],
            'seats' => ['array', 'max:100'],
            'seats.*.id' => ['required', 'string', 'max:64', 'distinct'],
            'seats.*.price' => ['integer', 'min:0', 'max:100000000'],
            'seats.*.reason' => ['nullable', 'string', 'max:200'],
            'general' => ['array', 'max:5'],
            'general.*.class_id' => ['required', 'string', 'max:64', 'distinct'],
            'general.*.qty' => ['required', 'integer', 'min:1', 'max:100'],
            'general.*.price' => ['integer', 'min:0', 'max:100000000'],
            'general.*.reason' => ['nullable', 'string', 'max:200'],
            ...self::extraRules(),
            'payment' => ['array'],
            'payment.method' => ['required_with:payment', Rule::in(BoxOffice::METHODS)],
        ]);

        return $this->answer(fn () => $this->box->addSeats($orderId, $in, self::by($r)));
    }

    public function exchange(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate([
            'key' => ['required', 'string', 'max:64'],
            'give' => ['required', 'array'],
            'give.seat_ids' => ['array', 'max:100'],
            'give.seat_ids.*' => ['required', 'string', 'max:64', 'distinct'],
            'give.standing' => ['integer', 'min:0', 'max:100'],
            'seats' => ['array', 'max:100'],
            'seats.*.id' => ['required', 'string', 'max:64', 'distinct'],
            'general' => ['array', 'max:5'],
            'general.*.class_id' => ['required', 'string', 'max:64', 'distinct'],
            'general.*.qty' => ['required', 'integer', 'min:1', 'max:100'],
            'change' => ['required', 'integer', 'min:-2000000000', 'max:2000000000'],
            'method' => ['nullable', Rule::in(BoxOffice::METHODS)],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        return $this->answer(fn () => $this->box->exchange($orderId, $in, self::by($r)));
    }

    public function addProof(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate([
            // 8 MB of file is about 11 MB of base64; the store checks the real size
            'dataBase64' => ['required', 'string', 'max:12000000'],
            'fileName' => ['nullable', 'string', 'max:160'],
            'mimeType' => ['nullable', 'string', 'max:60'],
        ]);

        return $this->answer(fn () => $this->box->addProof($orderId, $in, self::by($r)), 201);
    }

    public function removeProof(Request $r, string $orderId, string $key): JsonResponse
    {
        return $this->answer(fn () => $this->box->removeProof($orderId, $key, self::by($r)));
    }

    public function proofFile(string $orderId, string $key): Response
    {
        try {
            return $this->box->proofFile($orderId, $key);
        } catch (BoxOfficeError $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }
    }

    public function savePromos(Request $r, string $id): JsonResponse
    {
        $in = $r->validate([
            'promos' => ['present', 'array', 'max:20'],
            'promos.*.id' => ['nullable', 'string', 'max:64'],
            'promos.*.name' => ['required', 'string', 'max:60'],
            'promos.*.type' => ['required', Rule::in(['bertingkat', 'gratis'])],
            'promos.*.class_ids' => ['required', 'array', 'min:1', 'max:20'],
            'promos.*.class_ids.*' => ['required', 'string', 'max:64'],
            'promos.*.active' => ['boolean'],
            'promos.*.tiers' => ['array', 'max:10'],
            'promos.*.tiers.*.min' => ['required', 'integer', 'min:1', 'max:500'],
            'promos.*.tiers.*.price' => ['required', 'integer', 'min:1', 'max:100000000'],
            'promos.*.buy' => ['nullable', 'integer', 'min:0', 'max:500'],
            'promos.*.free' => ['nullable', 'integer', 'min:0', 'max:500'],
        ]);
        try {
            // prices: the same people who may change the plan
            $this->box->requirePlanner(self::by($r));

            return ApiResponse::ok($this->promos->save($id, $in['promos']));
        } catch (BoxOfficeError $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }
    }

    public function pay(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate(['key' => ['required', 'string', 'max:64'], ...self::paymentRules('', 'required')]);

        return $this->answer(fn () => $this->box->pay($orderId, $in, self::by($r)));
    }

    public function cancel(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate(['reason' => ['required', 'string', 'max:200'], 'forfeit' => ['boolean']]);

        return $this->answer(fn () => $this->box->cancel($orderId, $in['reason'], self::by($r), (bool) ($in['forfeit'] ?? false)));
    }

    public function lock(Request $r, string $id): JsonResponse
    {
        $in = $r->validate([
            'seat_ids' => ['required', 'array', 'min:1', 'max:500'],
            'seat_ids.*' => ['required', 'string', 'max:64', 'distinct'],
            'locked' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:200', 'required_if:locked,true'],
        ]);

        return $this->answer(fn () => $this->box->lockSeats($id, $in['seat_ids'], (bool) $in['locked'], (string) ($in['reason'] ?? ''), self::by($r)));
    }

    public function template(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['template_id' => ['nullable', 'string', 'max:64'], 'replace' => ['boolean']]);

        return $this->answer(fn () => $this->layout->apply($id, $in['template_id'] ?? SeatLayout::HOUSE, (bool) ($in['replace'] ?? false), self::by($r)), 201);
    }

    /** Without `version` only the summary of what would change. */
    public function refreshLayout(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['version' => ['nullable', 'string', 'max:32']]);

        return $this->answer(fn () => $this->layout->refresh($id, $in['version'] ?? null, self::by($r)));
    }

    public function saveLayout(Request $r, string $id): JsonResponse
    {
        $in = $r->validate([
            'version' => ['required', 'string', 'max:32'],
            'objects' => ['required', 'array', 'max:2000'],
            'objects.*.id' => ['nullable', 'string', 'max:64'],
            'objects.*.kind' => ['required', Rule::in(['seat', 'table', 'area'])],
            'objects.*.shape' => ['nullable', 'string', 'max:16'],
            'objects.*.label' => ['required', 'string', 'max:32'],
            'objects.*.meja' => ['nullable', 'string', 'max:32'],
            'objects.*.area' => ['nullable', 'string', 'max:60'],
            'objects.*.floor' => ['required', 'string', 'max:4'],
            'objects.*.class_id' => ['nullable', 'string', 'max:64'],
            'objects.*.capacity' => ['nullable', 'integer', 'min:0', 'max:500'],
            'objects.*.jenis_meja' => ['nullable', 'string', 'max:24'],
            'objects.*.jenis_kursi' => ['nullable', 'string', 'max:24'],
            'objects.*.nonaktif' => ['nullable', 'boolean'],
            'objects.*.x' => ['required', 'numeric', 'min:0', 'max:20000'],
            'objects.*.y' => ['required', 'numeric', 'min:0', 'max:20000'],
            'objects.*.w' => ['required', 'numeric', 'min:10', 'max:5000'],
            'objects.*.h' => ['required', 'numeric', 'min:10', 'max:5000'],
        ]);

        return $this->answer(fn () => $this->layout->save($id, $in['version'], $in['objects'], self::by($r)));
    }

    public function refund(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:2000000000'],
            'method' => ['required', Rule::in(array_values(array_diff(BoxOffice::METHODS, ['compliment'])))],
            'reason' => ['required', 'string', 'max:200'],
        ]);
        $in['amount'] = (int) $in['amount'];

        return $this->answer(fn () => $this->box->requestRefund($orderId, $in, self::by($r)), 201);
    }

    public function approveRefund(Request $r, string $refundId): JsonResponse
    {
        return $this->answer(fn () => $this->box->approveRefund($refundId, self::by($r)));
    }

    public function tickets(string $orderId): JsonResponse
    {
        try {
            return ApiResponse::ok($this->box->tickets($orderId));
        } catch (BoxOfficeError $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }
    }

    public function arrive(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate(['arrived' => ['required', 'integer', 'min:1', 'max:500']]);
        try {
            return ApiResponse::ok($this->box->arrive($orderId, (int) $in['arrived'], (string) $r->user()->name));
        } catch (BoxOfficeError $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }
    }

    public function unarrive(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate(['arrived' => ['required', 'integer', 'min:0', 'max:500']]);

        return $this->answer(fn () => $this->box->unarrive($orderId, (int) $in['arrived'], self::by($r)));
    }

    public function departures(string $orderId): JsonResponse
    {
        return $this->answer(fn () => $this->box->departures($orderId));
    }

    public function leave(Request $r, string $orderId): JsonResponse
    {
        return $this->answer(fn () => $this->box->leave($orderId, self::guestsIn($r), self::by($r)));
    }

    public function comeBack(Request $r, string $orderId): JsonResponse
    {
        return $this->answer(fn () => $this->box->comeBack($orderId, self::guestsIn($r), self::by($r)));
    }

    private static function guestsIn(Request $r): array
    {
        return $r->validate([
            'key' => ['required', 'string', 'max:64'],
            'seat_ids' => ['array', 'max:200'],
            'seat_ids.*' => ['required', 'string', 'max:64', 'distinct'],
            'standing' => ['integer', 'min:0', 'max:500'],
            'extras' => ['array', 'max:20'],
            'extras.*' => ['required', 'integer', 'min:0', 'max:1000', 'distinct'],
        ]);
    }

    public function restore(Request $r, string $orderId): JsonResponse
    {
        return $this->answer(fn () => $this->box->restore($orderId, self::by($r)));
    }

    public function removePlaces(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate([
            'key' => ['required', 'string', 'max:64'],
            'reason' => ['required', 'string', 'max:200'],
            'seat_ids' => ['array', 'max:100'],
            'seat_ids.*' => ['required', 'string', 'max:64', 'distinct'],
            'standing' => ['integer', 'min:0', 'max:100'],
            'extras' => ['array', 'max:20'],
            'extras.*.line' => ['required', 'integer', 'min:0', 'max:1000', 'distinct'],
            'extras.*.note' => ['required', 'string', 'max:60'],
            'extras.*.qty' => ['required', 'integer', 'min:1', 'max:100'],
            // given: the money goes back to the guest; left out: it was never received
            'method' => ['nullable', Rule::in(array_diff(BoxOffice::METHODS, ['compliment']))],
        ]);

        return $this->answer(fn () => $this->box->removePlaces($orderId, $in, self::by($r)));
    }

    public function placeExtra(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate(['line' => ['required', 'integer', 'min:0', 'max:1000'], 'meja' => ['required', 'string', 'max:32'], 'floor' => ['required', 'string', 'max:4']]);

        return $this->answer(fn () => $this->box->placeExtra($orderId, (int) $in['line'], $in['meja'], $in['floor'], self::by($r)));
    }

    public function undoAddition(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate(['key' => ['required', 'string', 'max:64']]);

        return $this->answer(fn () => $this->box->undoAddition($orderId, $in['key'], self::by($r)));
    }

    public function move(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate([
            'moves' => ['required', 'array', 'min:1', 'max:100'],
            'moves.*.from' => ['required', 'string', 'max:64', 'distinct'],
            'moves.*.to' => ['required', 'string', 'max:64', 'distinct'],
        ]);

        return $this->answer(fn () => $this->box->move($orderId, $in['moves'], self::by($r)));
    }

    public function templates(): JsonResponse
    {
        return $this->answer(fn () => $this->layout->templates());
    }

    public function saveTemplate(Request $r): JsonResponse
    {
        $in = $r->validate(['name' => ['required', 'string', 'max:60'], 'event_id' => ['required', 'string', 'max:64']]);

        return $this->answer(fn () => $this->layout->saveTemplate($in['event_id'], trim($in['name']), self::by($r)), 201);
    }

    public function deleteTemplate(Request $r, string $templateId): JsonResponse
    {
        return $this->answer(fn () => $this->layout->deleteTemplate($templateId, self::by($r)));
    }

    private static function paymentRules(string $prefix, string $required): array
    {
        return [
            $prefix.'method' => [$required, Rule::in(BoxOffice::METHODS)],
            // empty = everything that is left; less than that is a DP
            $prefix.'amount' => ['nullable', 'integer', 'min:1', 'max:2000000000'],
            $prefix.'approver' => ['nullable', 'string', 'max:120'],
            $prefix.'reason' => ['nullable', 'string', 'max:200'],
        ];
    }

    private static function extraRules(): array
    {
        return [
            'extra' => ['array', 'max:5'],
            'extra.*.class_id' => ['required', 'string', 'max:64'],
            'extra.*.qty' => ['required', 'integer', 'min:1', 'max:100'],
            'extra.*.price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'extra.*.note' => ['nullable', 'string', 'max:60'],
            'extra.*.meja' => ['nullable', 'string', 'max:32'],
            'extra.*.floor' => ['nullable', 'string', 'max:4'],
        ];
    }

    /** @return array{id:string,name:string} */
    private static function by(Request $r): array
    {
        return ['id' => (string) $r->user()->getKey(), 'name' => (string) $r->user()->name];
    }

    private function answer(\Closure $fn, int $status = 200): JsonResponse
    {
        try {
            $data = $fn();
        } catch (BoxOfficeError $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }
        // the buyer's ticket link is not the crew's business
        unset($data['access_token']);

        return ApiResponse::ok($data, [], $status);
    }
}
