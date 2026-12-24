<?php

namespace App\Modules\Ticketing\Http\V1;

use App\Modules\Ticketing\Services\BoxOffice;
use App\Modules\Ticketing\Services\BoxOfficeError;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /api/v1/event — tickets sold by the office crew (docs/api/event.md "Box office"). */
class BoxOfficeController
{
    public function __construct(private readonly BoxOffice $box) {}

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
