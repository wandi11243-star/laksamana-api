<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| HRIS AI screening (B5)
|--------------------------------------------------------------------------
| The Muse Spark key lives ONLY here (server .env, never logged, never
| served). HRIS_AI_URL points at the screening endpoint once the API
| research in docs/modules/hris.md lands; until then screening is refused
| with a clear error instead of guessing a provider contract.
*/

return [
    'ai_url' => env('HRIS_AI_URL', ''),
    'ai_key' => env('HRIS_AI_KEY', ''),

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
