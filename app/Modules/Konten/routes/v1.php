<?php

use App\Modules\Konten\Http\V1\CampaignController as CA;
use App\Modules\Konten\Http\V1\KontenAdminController as AD;
use App\Modules\Konten\Http\V1\KontenController as C;
use Illuminate\Support\Facades\Route;

// Design options for Marketing's Request Design form (G-16): brands and active
// crew only, none of the other Konten state. The legacy form read these straight
// from konten getAll; this narrow read opens to both modules (and Event, whose Request Design &
// Content uses the same form, Dec 2026).
Route::middleware(['auth:sanctum', 'module:konten|marketing|event'])->prefix('konten')->group(function () {
    Route::get('design-options', [C::class, 'designOptions']);
    // Attachments of a design request (t:'file' refs, key into Konten's store): Event and
    // Marketing upload them with the request, Konten's queue opens them (Dec 2026).
    Route::post('files', [C::class, 'upload']);
    Route::get('files/{key}', [C::class, 'file'])->where('key', '[A-Za-z0-9._-]+');
});

Route::middleware(['auth:sanctum', 'module:konten'])->prefix('konten')->group(function () {
    // bootstrap + diagnostics
    Route::get('state', [C::class, 'state']);
    Route::get('stats', [C::class, 'stats']);

    // activity trail
    Route::get('logs', [C::class, 'logs']);
    Route::post('logs', [C::class, 'logActivity']);

    // settings documents (settings, perms, seeded)
    Route::get('documents/{doc}', [C::class, 'document']);
    Route::put('documents/{doc}', [C::class, 'putDocument']);

    // per-platform performance figures living inside the content row
    Route::put('content/{id}/performance', [C::class, 'performance']);

    // date-driven ad statuses in one call (api#329, replaces N per-row PATCHes)
    Route::post('ads/auto-status', [C::class, 'autoStatusAds']);

    // records: users, brands, campaigns, content, prod-tasks, shootings,
    // assets, bank, kols, visits, ads, ad-funds, notifications
    $res = 'users|brands|campaigns|content|prod-tasks|shootings|assets|bank|kols|visits|ads|ad-funds|notifications';
    Route::get('{resource}', [C::class, 'index'])->where('resource', $res);
    Route::post('{resource}', [C::class, 'store'])->where('resource', $res);
    Route::get('{resource}/{id}', [C::class, 'show'])->where('resource', $res);
    Route::put('{resource}/{id}', [C::class, 'update'])->where('resource', $res);
    Route::patch('{resource}/{id}', [C::class, 'patch'])->where('resource', $res);
    Route::delete('{resource}/{id}', [C::class, 'destroy'])->where('resource', $res);
});

// Campaign analytics panel (Insight, Kalender, Riset, Bank Konten, Pengaturan,
// TikTok/Instagram OAuth) — v1 port of konten-mysql/lib_campaign.php (#276).
// Gate konten|campaign: the Beranda kartu holds both keys (old Planning = konten,
// old Analytics = campaign). Settings writes need a campaign module admin.
Route::middleware(['auth:sanctum', 'module:konten|campaign'])->prefix('konten/analytics')->group(function () {
    Route::get('state', [CA::class, 'state']);
    Route::get('top', [CA::class, 'top']);
    Route::get('accounts', [CA::class, 'accounts']);
    Route::get('bank', [CA::class, 'bank']);
    Route::get('settings', [CA::class, 'settings']);

    Route::post('insights', [CA::class, 'saveInsight']);
    Route::patch('insights/{id}', [CA::class, 'saveInsight']);
    Route::post('insights/{id}/arsip', [CA::class, 'archiveInsight']);
    Route::post('insights/suggest', [CA::class, 'suggestInsights']);

    Route::post('schedules', [CA::class, 'saveSchedule']);
    Route::patch('schedules/{id}', [CA::class, 'saveSchedule']);

    Route::post('research', [CA::class, 'runResearch']);

    // Meta Ads langsung: kartu Jalan (live Graph) + info objek. Ubah butuh
    // campaign admin (grup di bawah).
    Route::get('ads/jalan', [CA::class, 'adsJalan']);
    Route::get('growth', [CA::class, 'tumbuh']);
    Route::get('ads', [CA::class, 'ads']);
    Route::post('ads/sync', [CA::class, 'adsSync']);
    Route::post('ads/ai', [CA::class, 'adsAi']);
    Route::get('ads/objek', [CA::class, 'adsObject']);

    Route::post('bank', [CA::class, 'saveBank']);
    Route::patch('bank/{id}', [CA::class, 'saveBank']);
    Route::post('bank/{id}/arsip', [CA::class, 'archiveBank']);
    Route::delete('bank/{id}', [CA::class, 'deleteBank']);
    Route::post('bank/generate', [CA::class, 'generateBank']);

    Route::post('oauth/tiktok/start', [CA::class, 'tiktokStart']);
    Route::post('oauth/tiktok/sync', [CA::class, 'tiktokSync']);
    Route::post('oauth/tiktok/disconnect', [CA::class, 'tiktokDisconnect']);
    Route::get('instagram/comments', [CA::class, 'igComments']);
    Route::post('instagram/comments/{id}/reply', [CA::class, 'igCommentReply']);
    Route::post('instagram/comments/{id}/hide', [CA::class, 'igCommentHide']);
    Route::delete('instagram/comments/{id}', [CA::class, 'igCommentDelete']);
    Route::post('oauth/instagram/start', [CA::class, 'igStart']);
    Route::post('oauth/instagram/sync', [CA::class, 'igSync']);
    Route::post('oauth/instagram/disconnect', [CA::class, 'igDisconnect']);

    // Google Review (menu Analytics): two sources — Business Profile OAuth
    // (full reviews + replies) and Places API key (read-only top-up).
    Route::get('google', [CA::class, 'googleState']);
    Route::get('google/reviews', [CA::class, 'googleReviews']);
    Route::post('google/sync', [CA::class, 'googleSync']);
    Route::post('google/start', [CA::class, 'googleStart']);
    Route::post('google/reply', [CA::class, 'googleReply']);
    Route::post('google/reply/delete', [CA::class, 'googleDeleteReply']);
    Route::post('google/flag', [CA::class, 'googleFlag']);
    Route::post('google/ai', [CA::class, 'googleAi']);
    Route::post('google/draft', [CA::class, 'googleAiDraft']);
});

Route::middleware(['auth:sanctum', 'module:campaign,admin'])->prefix('konten/analytics')->group(function () {
    Route::put('settings', [CA::class, 'saveSettings']);
    // Kelola iklan Meta (jeda/lanjutkan, budget): admin modul campaign saja.
    Route::post('ads/ubah', [CA::class, 'adsUbah']);
    // Campaign admin only, like legacy campaignGoogleCari / campaignGooglePutus.
    Route::post('google/search', [CA::class, 'googleSearch']);
    Route::post('google/disconnect', [CA::class, 'googleDisconnect']);
});

// OAuth callbacks are public: the single-use state token is the guard,
// like the legacy campaign-tiktok.php / campaign-instagram.php / campaign-google.php.
Route::prefix('konten/analytics')->group(function () {
    Route::get('oauth/tiktok/callback', [CA::class, 'tiktokCallback']);
    Route::get('oauth/instagram/callback', [CA::class, 'igCallback']);
    Route::get('oauth/google/callback', [CA::class, 'googleCallback']);
});

// G-13 (#187): restore the whole database from a backup file — module admin, typed confirmation PULIHKAN.
Route::middleware(['auth:sanctum', 'module:konten,admin'])->post('konten/admin/restore', [AD::class, 'restore']);
