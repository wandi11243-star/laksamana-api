<?php

declare(strict_types=1);

namespace App\Modules\Promo\Services;

use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A refusal with its v1 error code; Laravel renders it through `render()`. */
final class PromoError extends RuntimeException
{
    /** @param array<string,mixed> $details */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function forbidden(): self
    {
        return new self('forbidden', 'Peranmu tidak punya akses untuk ini.', 403);
    }

    public static function notFound(string $apa = 'Program'): self
    {
        return new self('not_found', $apa.' tidak ditemukan.', 404);
    }

    public function render(): JsonResponse
    {
        return ApiResponse::error($this->errorCode, $this->getMessage(), $this->status, $this->details);
    }

    /** A refusal is an answer, not a fault: keep it out of the log. */
    public function report(): bool
    {
        return true;
    }
}
