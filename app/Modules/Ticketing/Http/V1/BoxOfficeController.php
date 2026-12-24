<?php

namespace App\Modules\Ticketing\Http\V1;

use App\Modules\Ticketing\Services\BoxOffice;
use App\Modules\Ticketing\Services\BoxOfficeError;
use App\Modules\Ticketing\Services\TicketRecap;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** /api/v1/event — tickets sold by the office crew (docs/api/event.md "Box office"). */
class BoxOfficeController
{
    public function __construct(private readonly BoxOffice $box, private readonly TicketRecap $recap) {}

    public function orders(Request $r, string $id): JsonResponse
    {
        $f = $r->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'kolom' => ['nullable', Rule::in(['semua', 'meja', 'kursi', 'nama', 'hp'])],
            'status' => ['nullable', Rule::in(['belum', 'lunas', 'batal'])],
            'area' => ['nullable', 'string', 'max:60'],
            'method' => ['nullable', Rule::in(BoxOffice::METHODS)],
            'sort' => ['nullable', Rule::in(['name', 'seats', 'total', 'status', 'channel'])],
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

        return ApiResponse::ok($res['rows'], ['total' => $res['total'], 'page' => $res['page'], 'perPage' => $res['perPage'], 'areas' => $res['areas']]);
    }

    public function void(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate(['reason' => ['required', 'string', 'max:200']]);

        return $this->answer(fn () => $this->box->voidPayment($orderId, $in['reason'], self::by($r)));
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
            fputcsv($out, ['Tanggal bayar', 'Event', 'Nama', 'No. HP', 'Metode', 'Nominal', 'Tiket', 'Sumber', 'Ticket Only', 'Diterima oleh', 'Pemberi izin', 'Alasan', 'Direfund'], ',', '"', '');
            foreach ($rows as $x) {
                fputcsv($out, [$x['date'], $text($x['event']), $text($x['name']), $text($x['phone']), $x['method'], $x['amount'], $x['tickets'],
                    $x['channel'], $x['ticket_only'] ? 'ya' : '', $text($x['by']), $text($x['approver']), $text($x['reason']), $x['refunded'] ? 'ya' : ''], ',', '"', '');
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
            'notes' => ['nullable', 'string', 'max:500'],
            'ticket_only' => ['boolean'],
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

    public function pay(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate(['key' => ['required', 'string', 'max:64'], ...self::paymentRules('', 'required')]);

        return $this->answer(fn () => $this->box->pay($orderId, $in, self::by($r)));
    }

    public function cancel(Request $r, string $orderId): JsonResponse
    {
        $in = $r->validate(['reason' => ['required', 'string', 'max:200']]);

        return $this->answer(fn () => $this->box->cancel($orderId, $in['reason'], self::by($r)));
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
        return $this->answer(fn () => $this->box->applyTemplate($id, self::by($r)), 201);
    }

    private static function paymentRules(string $prefix, string $required): array
    {
        return [
            $prefix.'method' => [$required, Rule::in(BoxOffice::METHODS)],
            $prefix.'approver' => ['nullable', 'string', 'max:120'],
            $prefix.'reason' => ['nullable', 'string', 'max:200'],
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
