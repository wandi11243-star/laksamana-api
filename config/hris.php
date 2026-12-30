<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| HRIS AI reading of a CV ("Analisa CV", Dec 2026)
|--------------------------------------------------------------------------
| The key lives ONLY here (server .env, never logged, never served). Without
| HRIS_AI_KEY the button answers 503 and everything else keeps working.
| The default model runs abroad; only a ":netra" model runs in Indonesia. Free
| and "-contributor" models are refused.
*/

return [
    'ai_url' => env('HRIS_AI_URL', 'https://api.nusarouter.com/v1/messages'),
    'ai_key' => env('HRIS_AI_KEY', ''),
    'ai_model' => env('HRIS_AI_MODEL', 'anthropic/claude-haiku-5-5'),
    'ai_batas_bulan' => (int) env('HRIS_AI_BATAS_BULAN', 300),

    // HMAC key for the candidate phone index; empty derives one from APP_KEY.
    'hp_kunci' => env('HRIS_HP_KUNCI', ''),

    /*
    | Signed face proof (S3). The VPS signs the on-device embedding; the
    | endpoints accept the descriptor from a valid proof instead of the
    | client field. Empty secret = no proof is ever accepted and the
    | mandatory flag counts as false (legacy client-descriptor behaviour).
    */
    'face_secret' => env('HRIS_FACE_SECRET', ''),
    'face_kid' => env('HRIS_FACE_KID', ''),
    'face_secret_lama' => env('HRIS_FACE_SECRET_LAMA', ''),
    'face_kid_lama' => env('HRIS_FACE_KID_LAMA', ''),
    // Recognizer model of the face service. A face enrolled with another
    // model counts as not enrolled, so its owner re-enrols by themself.
    // Empty = any model counts (tests).
    'face_model' => env('HRIS_FACE_MODEL', 'auraface-v1'),
    'face_bukti_wajib' => filter_var(env('HRIS_FACE_BUKTI_WAJIB', false), FILTER_VALIDATE_BOOL),
    // A punch must carry a readable face (owner, Dec 2026): without one it is
    // refused (422 wajah_tidak_terbaca) instead of queued for HR. Off only in
    // the test suite, whose older scenarios punch without a face.
    'wajah_wajib_absen' => filter_var(env('HRIS_WAJAH_WAJIB_ABSEN', true), FILTER_VALIDATE_BOOL),

    /*
    | E10 (ADR-0012): HRIS as Akses Bawaan only for Users with a Karyawan
    | record. An env switch, not an HR setting, so the per-request auth path
    | costs no query while it is off. Turn on after HR has reviewed the
    | `hris:impor-karyawan` report.
    */
    'hanya_karyawan' => filter_var(env('HRIS_HANYA_KARYAWAN', false), FILTER_VALIDATE_BOOL),

    // A new attendance correction must carry a photo as evidence.
    'koreksi_wajib_foto' => (bool) env('HRIS_KOREKSI_WAJIB_FOTO', true),
];
