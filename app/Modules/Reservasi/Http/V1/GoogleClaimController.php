<?php

namespace App\Modules\Reservasi\Http\V1;

use App\Modules\Konten\Services\CampaignAnalytics;
use App\Modules\Reservasi\Services\ReservasiState;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GoogleClaimController
{
    public function index(Request $request, CampaignAnalytics $analytics, ReservasiState $state): JsonResponse
    {
        $user = $request->user();
        $crew = ($state->readMaster() ?? [])['seCrew'] ?? [];
        $match = collect(is_array($crew) ? $crew : [])->first(fn ($row) => is_array($row) && (string) ($row['id'] ?? '') === (string) $user->getKey());
        $match ??= collect(is_array($crew) ? $crew : [])->first(fn ($row) => is_array($row) && strcasecmp((string) ($row['name'] ?? ''), (string) ($user->name ?? '')) === 0 && (string) ($user->name ?? '') !== '');
        if (($match['role'] ?? '') !== 'admin') {
            return ApiResponse::error('forbidden', 'Cek ke Google hanya untuk Admin Service Excellent yang terdaftar di Kelola Akses.', 403);
        }

        return ApiResponse::ok($analytics->googleClaimCandidates());
    }
}
