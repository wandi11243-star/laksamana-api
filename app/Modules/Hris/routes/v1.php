<?php

use App\Modules\Hris\Http\V1\HrisAksesHalamanController as AH;
use App\Modules\Hris\Http\V1\HrisAnalisaCvController as AC;
use App\Modules\Hris\Http\V1\HrisBalanceController as B;
use App\Modules\Hris\Http\V1\HrisCalendarController as K;
use App\Modules\Hris\Http\V1\HrisCoordinationController as T;
use App\Modules\Hris\Http\V1\HrisDasborTimController as DT;
use App\Modules\Hris\Http\V1\HrisDelegasiController as DL;
use App\Modules\Hris\Http\V1\HrisDesignRequestController as G;
use App\Modules\Hris\Http\V1\HrisDisiplinController as D;
use App\Modules\Hris\Http\V1\HrisDokumenController as DK;
use App\Modules\Hris\Http\V1\HrisDwAbsenManualController as DAM;
use App\Modules\Hris\Http\V1\HrisDwAkunController as DA;
use App\Modules\Hris\Http\V1\HrisDwDadakanController as DD;
use App\Modules\Hris\Http\V1\HrisDwKoreksiController as DWK;
use App\Modules\Hris\Http\V1\HrisFaceController as F;
use App\Modules\Hris\Http\V1\HrisIzinAbsenController as IA;
use App\Modules\Hris\Http\V1\HrisIzinJenisController as IJ;
use App\Modules\Hris\Http\V1\HrisKarirController as KR;
use App\Modules\Hris\Http\V1\HrisKarirUndanganController as KU;
use App\Modules\Hris\Http\V1\HrisKelolaController as W;
use App\Modules\Hris\Http\V1\HrisKeputusanController as KP;
use App\Modules\Hris\Http\V1\HrisKlaimController as KM;
use App\Modules\Hris\Http\V1\HrisKontrakController as KT;
use App\Modules\Hris\Http\V1\HrisKonversiController as KV;
use App\Modules\Hris\Http\V1\HrisKoreksiFotoController as KF;
use App\Modules\Hris\Http\V1\HrisKpiController as P;
use App\Modules\Hris\Http\V1\HrisLamaranController as LM;
use App\Modules\Hris\Http\V1\HrisLemburController as L;
use App\Modules\Hris\Http\V1\HrisLowonganController as A;
use App\Modules\Hris\Http\V1\HrisMealController as E;
use App\Modules\Hris\Http\V1\HrisMeController as M;
use App\Modules\Hris\Http\V1\HrisOfficeController as O;
use App\Modules\Hris\Http\V1\HrisOnboardingController as J;
use App\Modules\Hris\Http\V1\HrisPayrollRunController as PR;
use App\Modules\Hris\Http\V1\HrisPayrollStrukturController as PS;
use App\Modules\Hris\Http\V1\HrisPenawaranController as PN;
use App\Modules\Hris\Http\V1\HrisPengingatAbsenController as PA;
use App\Modules\Hris\Http\V1\HrisPengumumanController as U;
use App\Modules\Hris\Http\V1\HrisPermintaanController as N;
use App\Modules\Hris\Http\V1\HrisPolicyController as Z;
use App\Modules\Hris\Http\V1\HrisProfilController as V;
use App\Modules\Hris\Http\V1\HrisQueueController as Q;
use App\Modules\Hris\Http\V1\HrisRekapAbsensiController as RA;
use App\Modules\Hris\Http\V1\HrisRequestController as R;
use App\Modules\Hris\Http\V1\HrisRosterController as Y;
use App\Modules\Hris\Http\V1\HrisScoreController as S;
use App\Modules\Hris\Http\V1\HrisSlipController as SL;
use App\Modules\Hris\Http\V1\HrisTalentaImporController as TI;
use App\Modules\Hris\Http\V1\HrisTimController as C;
use App\Modules\Hris\Http\V1\HrisTimOtomatisController as TO;
use App\Modules\Hris\Http\V1\HrisUpahHarianController as UH;
use App\Modules\Hris\Http\V1\HrisWawancaraController as WW;
use Illuminate\Support\Facades\Route;

/*
 * HRIS (Talenta replacement, greenfield on `core`). Sanctum + module:hris;
 * Lingkup (sendiri/divisi/semua) is enforced per endpoint in the services.
 */
Route::middleware('auth:sanctum')->prefix('hris/kelola/roster-impor')->group(function () {
    Route::post('preview', [TI::class, 'preview']);
    Route::put('{id}/pemetaan', [TI::class, 'pemetaan'])->where('id', '[A-Za-z0-9]+');
    Route::post('{id}/impor', [TI::class, 'commit'])->where('id', '[A-Za-z0-9]+');
    Route::get('/', [TI::class, 'index']);
    Route::get('{id}', [TI::class, 'show'])->where('id', '[A-Za-z0-9]+');
    Route::post('{id}/batal', [TI::class, 'batal'])->where('id', '[A-Za-z0-9]+');
});

Route::middleware(['auth:sanctum', 'module:hris'])->prefix('hris')->group(function () {
    // Kelola Akses per page: superadmin only.
    Route::middleware('module:*,admin')->group(function () {
        Route::get('akses-halaman', [AH::class, 'index']);
        Route::put('akses-halaman', [AH::class, 'update']);
        Route::get('akses-absen', [IA::class, 'index']);
        Route::put('akses-absen', [IA::class, 'update']);
    });

    // Crew surface.
    Route::get('me/today', [M::class, 'today']);
    // #427: a Pekerja Harian's own approved shifts, and HRD's view of one DW's HRIS login.
    Route::get('me/dw-jadwal', [DA::class, 'jadwalSaya']);
    // #427 phase 3: HRD validates the punches of a DW with no assignment ("dadakan").
    Route::get('dw/dadakan', [DD::class, 'index']);
    Route::post('dw/dadakan/sahkan', [DD::class, 'sahkan']);
    Route::post('dw/dadakan/tolak', [DD::class, 'tolak']);
    // #427 phase 4: a DW's own riwayat, weekly pay and corrections; HRD decides the corrections.
    Route::get('me/dw-riwayat', [DWK::class, 'riwayat']);
    Route::get('me/dw-upah', [DWK::class, 'upah']);
    Route::get('koreksi-absen/{id}/foto', [KF::class, 'foto'])->where('id', '[A-Za-z0-9]+');
    Route::get('me/dw-koreksi', [DWK::class, 'saya']);
    Route::post('me/dw-koreksi', [DWK::class, 'ajukan']);
    Route::post('me/dw-koreksi/{id}/batal', [DWK::class, 'batal'])->where('id', '[A-Za-z0-9]+');
    Route::get('dw/koreksi', [DWK::class, 'index']);
    Route::post('dw/koreksi/{id}/putus', [DWK::class, 'putus'])->where('id', '[A-Za-z0-9]+');
    // HRD enters a Pekerja Harian's attendance by hand (photo + times + reason) and reads the per-person history.
    Route::post('dw/absen-manual', [DAM::class, 'catat']);
    Route::get('dw/{dwId}/absen-manual', [DAM::class, 'riwayat'])->where('dwId', '[A-Za-z0-9._-]+');
    Route::get('dw/{dwId}/akun', [DA::class, 'show'])->where('dwId', '[A-Za-z0-9._-]+');
    Route::post('dw/{dwId}/akun', [DA::class, 'siapkan'])->where('dwId', '[A-Za-z0-9._-]+');
    Route::get('direktori', [M::class, 'direktori']);
    // F13: the caller's own contracts (ownership comes from the token, never a parameter).
    Route::get('me/kontrak', [KT::class, 'saya']);
    Route::get('me/kontrak/{id}/berkas', [KT::class, 'berkasSaya'])->where('id', '[A-Za-z0-9]+');
    Route::get('pengumuman', [U::class, 'index']);
    Route::get('pengumuman/options', [U::class, 'options']);
    Route::post('pengumuman', [U::class, 'store']);
    Route::get('pengumuman/{id}', [U::class, 'show'])->where('id', '[A-Za-z0-9-]+');
    Route::patch('pengumuman/{id}', [U::class, 'update'])->where('id', '[A-Za-z0-9-]+');
    Route::post('pengumuman/{id}/publish', [U::class, 'publish'])->where('id', '[A-Za-z0-9-]+');
    Route::post('pengumuman/{id}/archive', [U::class, 'archive'])->where('id', '[A-Za-z0-9-]+');
    Route::put('pengumuman/grant', [U::class, 'grant']);
    Route::delete('pengumuman/grant/{userId}', [U::class, 'revoke'])->where('userId', '[A-Za-z0-9._-]+');
    Route::post('punches', [M::class, 'punch']);
    Route::get('punches', [M::class, 'punches']);
    Route::get('punches/{id}/photo', [M::class, 'punchPhoto'])->where('id', '[A-Za-z0-9-]+');
    Route::get('riwayat', [M::class, 'riwayat']);

    // Crew profile + contact change requests with HR approval (issue #344).
    Route::get('me/profile', [V::class, 'profile']);
    Route::get('me/profile-change-requests', [V::class, 'indexMine']);
    Route::post('me/profile-change-requests', [V::class, 'storeMine']);
    Route::get('me/profile-change-requests/{id}', [V::class, 'showMine'])->where('id', '[A-Za-z0-9]+');
    Route::post('me/profile-change-requests/{id}/cancel', [V::class, 'cancelMine'])->where('id', '[A-Za-z0-9]+');

    // Decision queue (HR + Kepala Divisi).
    Route::get('queue', [Q::class, 'queue']);
    Route::post('punches/{id}/decision', [Q::class, 'decide'])->where('id', '[A-Za-z0-9-]+');

    // Faces (A3, W2–W6).
    Route::post('faces/me', [F::class, 'enrolMe']);
    Route::post('faces/me/cek', [F::class, 'cekMe']);
    Route::post('faces/me/tambah', [F::class, 'tambahMe']);
    Route::get('faces', [F::class, 'index']);
    Route::get('faces/kalibrasi', [F::class, 'kalibrasi']);
    // `:` lets a Pekerja Harian principal (`dw:<id>`) through.
    Route::get('faces/{userId}/cek', [F::class, 'cekLog'])->where('userId', '[A-Za-z0-9._:-]+');
    Route::get('faces/{userId}/photo', [F::class, 'photo'])->where('userId', '[A-Za-z0-9._:-]+');
    Route::delete('faces/{userId}', [F::class, 'reset'])->where('userId', '[A-Za-z0-9._:-]+');

    // HR office: locations, settings, one-time import.
    Route::get('locations', [O::class, 'locations']);
    Route::get('pengguna', [O::class, 'pengguna']);
    Route::post('locations', [O::class, 'saveLocation']);
    Route::patch('locations/{id}', [O::class, 'patchLocation'])->where('id', '[A-Za-z0-9-]+');
    Route::delete('locations/{id}', [O::class, 'deleteLocation'])->where('id', '[A-Za-z0-9-]+');
    Route::get('settings', [O::class, 'settings']);
    Route::put('settings', [O::class, 'saveSettings']);
    Route::post('admin/import-locations', [O::class, 'importLocations']);

    // Leave, PH and requests (B2: L1–L9).
    Route::get('calendar', [K::class, 'index']);
    Route::post('calendar', [K::class, 'store']);
    Route::delete('calendar/{id}', [K::class, 'destroy'])->where('id', '[A-Za-z0-9-]+');
    Route::post('calendar/import', [K::class, 'import']);

    Route::get('balances/me', [B::class, 'mine']);
    Route::get('balances', [B::class, 'index']);
    Route::get('balances/mutations', [B::class, 'mutations']);
    Route::post('balances/adjust', [B::class, 'adjust']);
    Route::post('balances/koreksi-kedaluwarsa', [B::class, 'koreksiKedaluwarsa']);
    Route::post('balances/import', [B::class, 'import']);

    Route::get('requests', [R::class, 'index']);
    Route::post('requests', [R::class, 'store']);
    Route::get('requests/preview', [R::class, 'preview']);
    Route::get('requests/{id}', [R::class, 'show'])->where('id', '[A-Za-z0-9-]+');
    Route::get('requests/{id}/lampiran', [R::class, 'lampiran'])->where('id', '[A-Za-z0-9-]+');
    Route::delete('requests/{id}', [R::class, 'destroy'])->where('id', '[A-Za-z0-9-]+');
    Route::post('requests/{id}/decision', [R::class, 'decide'])->where('id', '[A-Za-z0-9-]+');

    // Leave policy per division (B ramping): crew reads + previews, HR writes.
    Route::get('izin-jenis', [IJ::class, 'index']);
    Route::post('izin-jenis', [IJ::class, 'store']);
    Route::put('izin-jenis/{id}', [IJ::class, 'update'])->where('id', '[A-Za-z0-9-]+');
    Route::get('izin-policy', [Z::class, 'index']);
    Route::get('izin-policy/preview', [Z::class, 'preview']);
    Route::put('izin-policy', [Z::class, 'store'])->middleware('module:hris,admin');

    // Meal allowance, discipline, team KPI, People Score (B3: P1–P2, S1–S5, K1).
    Route::get('meal/tarifs', [E::class, 'tarifs']);
    Route::post('meal/tarifs', [E::class, 'saveTarif']);
    Route::delete('meal/tarifs/{id}', [E::class, 'deleteTarif'])->where('id', '[A-Za-z0-9-]+');
    Route::get('meal/preview', [E::class, 'preview']);
    Route::post('meal/lock', [E::class, 'lock']);
    Route::get('meal', [E::class, 'rekap']);
    Route::get('meal/export', [E::class, 'ekspor']);

    Route::get('pelanggaran', [D::class, 'index']);
    Route::post('pelanggaran', [D::class, 'store']);
    Route::post('pelanggaran/{id}/batal', [D::class, 'batal'])->where('id', '[A-Za-z0-9-]+');

    Route::get('kpi', [P::class, 'show']);
    Route::post('kpi/templates', [P::class, 'saveTemplate']);
    Route::post('kpi/realisasi', [P::class, 'saveRealisasi']);

    Route::get('skor', [S::class, 'index']);
    Route::post('skor/hitung', [S::class, 'hitung']);
    Route::post('skor/kunci', [S::class, 'kunci']);
    Route::get('skor/formula', [S::class, 'formula']);
    Route::post('skor/formula', [S::class, 'saveFormula']);
    Route::post('penilaian', [S::class, 'nilai']);

    // Payroll structures + versioned settings (Task 2): HR-only writes via
    // HrisLingkup::assertHr; crew read their own structure via `saya`.
    Route::get('payroll/pengaturan', [PS::class, 'pengaturan']);
    Route::put('payroll/pengaturan', [PS::class, 'simpanPengaturan']);
    Route::get('payroll/pengaturan/kru', [PS::class, 'pengaturanKru']);
    Route::get('payroll/struktur/saya', [PS::class, 'strukturSaya']);
    Route::get('payroll/struktur', [PS::class, 'struktur']);
    Route::get('payroll/struktur/semua', [PS::class, 'strukturSemua']);
    Route::post('payroll/struktur/simulasi', [PS::class, 'simulasi']);
    Route::get('payroll/struktur/massal', [PS::class, 'massal']);
    Route::post('payroll/struktur/massal', [PS::class, 'simpanMassal']);
    Route::put('payroll/struktur/{user_id}', [PS::class, 'simpanStruktur'])->where('user_id', '[A-Za-z0-9._-]+');
    Route::get('payroll/struktur/{user_id}/perubahan', [PS::class, 'daftarPerubahan'])->where('user_id', '[A-Za-z0-9._-]+');
    Route::post('payroll/struktur/{user_id}/perubahan', [PS::class, 'jadwalkanPerubahan'])->where('user_id', '[A-Za-z0-9._-]+');
    Route::delete('payroll/struktur/{user_id}/perubahan/{id}', [PS::class, 'batalPerubahan'])->where('user_id', '[A-Za-z0-9._-]+');

    // Overtime (Task 3): crew file, Kepala Divisi decides first, HR settles.
    Route::get('lembur', [L::class, 'index']);
    Route::get('lembur/saya', [L::class, 'saya']);
    Route::post('lembur', [L::class, 'store']);
    Route::post('lembur/{id}/kepala', [L::class, 'kepala'])->where('id', '[A-Za-z0-9-]+');
    Route::post('lembur/{id}/hr', [L::class, 'hr'])->where('id', '[A-Za-z0-9-]+');

    // Claims (Task 4): crew file with mandatory receipt name, Kepala Divisi
    // decides first, HR settles. Kasbon/bonus are NOT built (404 SegeraHadir).
    Route::get('klaim', [KM::class, 'index']);
    Route::get('klaim/saya', [KM::class, 'saya']);
    Route::post('klaim', [KM::class, 'store']);
    Route::get('klaim/{id}/struk', [KM::class, 'struk'])->where('id', '[A-Za-z0-9-]+');
    Route::post('klaim/{id}/kepala', [KM::class, 'kepala'])->where('id', '[A-Za-z0-9-]+');
    Route::post('klaim/{id}/hr', [KM::class, 'hr'])->where('id', '[A-Za-z0-9-]+');

    // Payslip ESS + month report (Task 6): frozen-snapshot readers with a
    // strict self gate on the slip and an HR-only division-filtered report.
    Route::get('slip/pdf', [SL::class, 'pdf']);
    Route::get('slip', [SL::class, 'slip']);
    Route::get('payroll/laporan', [SL::class, 'laporan']);
    // Paid months from before HRIS payroll, read from the Talenta salary report.
    Route::post('payroll/impor-talenta', [SL::class, 'imporTalenta']);

    // Payroll runs (Task 5): HR drafts; HR, Finance and the owner each approve
    // bound to sidik_draf (any order), the third approval locks the run with an
    // immutable snapshot; bank + export read the freeze.
    $runBulan = '\\d{4}-(0[1-9]|1[0-2])';
    Route::get('payroll/tahun/{tahun}', [PR::class, 'tahun'])->where('tahun', '20\\d{2}');
    Route::get('payroll/run/{bulan}', [PR::class, 'baca'])->where('bulan', $runBulan);
    Route::post('payroll/run/{bulan}/susun', [PR::class, 'susun'])->where('bulan', $runBulan);
    Route::post('payroll/run/{bulan}/setuju', [PR::class, 'setuju'])->where('bulan', $runBulan);
    Route::post('payroll/run/{bulan}/kembalikan', [PR::class, 'kembalikan'])->where('bulan', $runBulan);
    Route::post('payroll/run/{bulan}/rapel', [PR::class, 'rapel'])->where('bulan', $runBulan);
    Route::get('payroll/run/{bulan}/bank', [PR::class, 'bank'])->where('bulan', $runBulan);
    Route::get('payroll/run/{bulan}/export', [PR::class, 'export'])->where('bulan', $runBulan);

    // Upah harian (DW weekly pay).
    Route::get('upah-harian/{senin}', [UH::class, 'baca'])->where('senin', '\d{4}-\d{2}-\d{2}');
    Route::post('upah-harian/{senin}/tandai', [UH::class, 'tandai'])->where('senin', '\d{4}-\d{2}-\d{2}');
    Route::post('upah-harian/{senin}/setujui', [UH::class, 'setujui'])->where('senin', '\d{4}-\d{2}-\d{2}');
    Route::get('upah-harian/{senin}/export', [UH::class, 'export'])->where('senin', '\d{4}-\d{2}-\d{2}');

    // Recruitment (B5: R1–R5).
    Route::get('permintaan', [N::class, 'index']);
    Route::get('permintaan/divisi', [N::class, 'divisi']);
    Route::post('permintaan', [N::class, 'store']);
    Route::patch('permintaan/{id}', [N::class, 'update'])->where('id', '[A-Za-z0-9-]+');
    Route::post('permintaan/{id}/decision', [N::class, 'decide'])->where('id', '[A-Za-z0-9-]+');
    Route::post('permintaan/{id}/kirim-ulang', [N::class, 'resend'])->where('id', '[A-Za-z0-9-]+');
    Route::post('permintaan/{id}/tunda', [N::class, 'tunda'])->where('id', '[A-Za-z0-9-]+');
    Route::post('permintaan/{id}/lanjut', [N::class, 'lanjut'])->where('id', '[A-Za-z0-9-]+');
    Route::delete('permintaan/{id}', [N::class, 'destroy'])->where('id', '[A-Za-z0-9-]+');

    Route::get('lowongan', [A::class, 'lowongan']);
    Route::post('lowongan', [A::class, 'buatLowongan']);
    Route::patch('lowongan/{id}', [A::class, 'ubahLowongan'])->where('id', '[A-Za-z0-9-]+');
    Route::post('lowongan/{id}/terbit', [A::class, 'terbitLowongan'])->where('id', '[A-Za-z0-9-]+');
    Route::post('lowongan/{id}/tutup', [A::class, 'tutupLowongan'])->where('id', '[A-Za-z0-9-]+');

    Route::post('lowongan/{id}/lamaran', [LM::class, 'store'])->where('id', '[A-Za-z0-9-]+');
    Route::get('rekrutmen/jadwal', [WW::class, 'jadwal']);
    Route::get('rekrutmen/dasbor', [N::class, 'dasbor']);
    Route::get('rekrutmen/buffer', [N::class, 'buffer']);
    Route::post('rekrutmen/calon', [LM::class, 'storeCalon']);
    Route::post('rekrutmen/scan-cv', [LM::class, 'pindai']);
    Route::get('rekrutmen/analisa-cv', [AC::class, 'index']);
    Route::post('rekrutmen/analisa-cv', [AC::class, 'berkas']);
    Route::post('rekrutmen/analisa-cv/arsip', [AC::class, 'arsip']);
    Route::post('rekrutmen/calon/pipeline', [AC::class, 'pipeline']);
    Route::post('rekrutmen/calon/arsip', [AC::class, 'arsipCalon']);
    Route::post('lamaran/{id}/wawancara/pratinjau', [WW::class, 'pratinjau'])->where('id', '[A-Za-z0-9-]+');
    Route::post('lamaran/{id}/wawancara', [WW::class, 'store'])->where('id', '[A-Za-z0-9-]+');
    Route::patch('wawancara/{id}', [WW::class, 'update'])->where('id', '[A-Za-z0-9-]+');
    Route::post('wawancara/{id}/hasil', [WW::class, 'hasil'])->where('id', '[A-Za-z0-9-]+');
    Route::post('wawancara/{id}/batal', [WW::class, 'batal'])->where('id', '[A-Za-z0-9-]+');
    Route::post('lamaran/{id}/penawaran/pratinjau', [PN::class, 'pratinjau'])->where('id', '[A-Za-z0-9-]+');
    Route::post('lamaran/{id}/penawaran', [PN::class, 'store'])->where('id', '[A-Za-z0-9-]+');
    Route::post('penawaran/{id}/jawaban', [PN::class, 'jawab'])->where('id', '[A-Za-z0-9-]+');
    Route::get('penawaran/{id}/surat', [PN::class, 'surat'])->where('id', '[A-Za-z0-9-]+');

    Route::get('lamaran', [LM::class, 'index']);
    Route::get('lamaran/{id}', [LM::class, 'show'])->where('id', '[A-Za-z0-9-]+');
    Route::get('lamaran/{id}/konversi', [KV::class, 'pratinjau'])->where('id', '[A-Za-z0-9-]+');
    Route::post('lamaran/{id}/konversi', [KV::class, 'jalankan'])->where('id', '[A-Za-z0-9-]+');
    Route::patch('lamaran/{id}', [LM::class, 'update'])->where('id', '[A-Za-z0-9-]+');
    Route::post('lamaran/{id}/tahap', [LM::class, 'tahap'])->where('id', '[A-Za-z0-9-]+');
    Route::post('lamaran/{id}/batalkan', [LM::class, 'batalkan'])->where('id', '[A-Za-z0-9-]+');
    Route::post('lamaran/{id}/analisa', [AC::class, 'lamaran'])->where('id', '[A-Za-z0-9-]+');
    Route::get('lamaran/{id}/analisa/bahan', [AC::class, 'bahan'])->where('id', '[A-Za-z0-9-]+');
    Route::post('lamaran/{id}/analisa/hasil', [AC::class, 'hasil'])->where('id', '[A-Za-z0-9-]+');
    Route::get('lamaran/{id}/cv', [LM::class, 'cv'])->where('id', '[A-Za-z0-9-]+');
    Route::get('kandidat/cari', [LM::class, 'cari']);
    Route::get('kandidat', [LM::class, 'kandidat']);
    Route::get('kandidat/{id}', [LM::class, 'showKandidat'])->where('id', '[A-Za-z0-9-]+');
    Route::patch('kandidat/{id}', [LM::class, 'updateKandidat'])->where('id', '[A-Za-z0-9-]+');
    Route::delete('kandidat/{id}', [LM::class, 'destroyKandidat'])->where('id', '[A-Za-z0-9-]+');

    // Personal career links (recruitment Phase 4); the public side is the `karir` group at the end of this file.
    Route::get('karir/undangan', [KU::class, 'index']);
    Route::post('karir/undangan', [KU::class, 'store']);
    Route::post('karir/undangan/{id}/cabut', [KU::class, 'cabut'])->where('id', '[A-Za-z0-9]+');
    Route::get('karir/ringkas', [KU::class, 'ringkas']);
    Route::post('lowongan/{id}/duplikat', [A::class, 'duplikatLowongan'])->where('id', '[A-Za-z0-9-]+');

    // Coordination tickets via BD + read-only design requests (B6: R6),
    // onboarding checklist (B6: O1).
    Route::get('coordination', [T::class, 'index']);
    Route::post('coordination', [T::class, 'store']);
    Route::get('coordination/{id}', [T::class, 'show'])->where('id', '[A-Za-z0-9._-]+');
    Route::patch('coordination/{id}', [T::class, 'update'])->where('id', '[A-Za-z0-9._-]+');

    Route::get('design-requests', [G::class, 'index']);
    Route::get('design-requests/{id}', [G::class, 'show'])->where('id', '[A-Za-z0-9._-]+');

    Route::get('onboarding/templates', [J::class, 'templates']);
    Route::post('onboarding/templates', [J::class, 'saveTemplate']);
    Route::get('onboarding', [J::class, 'index']);
    Route::post('onboarding/start', [J::class, 'start']);
    Route::post('onboarding/{id}/langkah/{kunci}', [J::class, 'langkah'])
        ->where('id', '[A-Za-z0-9-]+')->where('kunci', '[A-Za-z0-9._-]+');
    // Karyawan, org chart, Divisi and Jabatan (E1–E9, ADR-0012).
    $uid = '[A-Za-z0-9._-]+';
    $ulid = '[A-Za-z0-9]+';
    Route::get('kelola/karyawan', [W::class, 'index']);
    Route::get('kelola/direktori', [W::class, 'direktori']);
    Route::get('kelola/jejak-akses', [W::class, 'jejakAkses']);
    Route::get('kelola/dasbor/tim', [DT::class, 'index']);
    Route::get('kelola/rekap', [RA::class, 'index']);
    Route::post('kelola/periode/{bulan}/kunci', [RA::class, 'lock'])->where('bulan', '\\d{4}-(0[1-9]|1[0-2])');
    Route::post('kelola/karyawan', [W::class, 'store']);
    Route::get('kelola/karyawan-calon', [W::class, 'calon']);
    Route::get('kelola/karyawan/{userId}', [W::class, 'show'])->where('userId', $uid);
    Route::patch('kelola/karyawan/{userId}', [W::class, 'update'])->where('userId', $uid);
    Route::delete('kelola/karyawan/{userId}', [W::class, 'hapus'])->where('userId', $uid);
    Route::post('kelola/karyawan/{userId}/jadikan', [W::class, 'jadikan'])->where('userId', $uid);
    Route::post('kelola/karyawan/{userId}/keluar', [W::class, 'keluar'])->where('userId', $uid);
    Route::post('kelola/karyawan/{userId}/batal-keluar', [W::class, 'batalKeluar'])->where('userId', $uid);
    // F13: contracts (Pengelola write, Kepala Divisi read) and the document archive (HR only).
    Route::get('kelola/karyawan/{userId}/kontrak', [KT::class, 'index'])->where('userId', $uid);
    Route::post('kelola/karyawan/{userId}/kontrak', [KT::class, 'store'])->where('userId', $uid);
    Route::patch('kelola/kontrak/{id}', [KT::class, 'update'])->where('id', $ulid);
    Route::post('kelola/kontrak/{id}/batal', [KT::class, 'batal'])->where('id', $ulid);
    Route::get('kelola/kontrak/{id}/berkas', [KT::class, 'berkas'])->where('id', $ulid);
    // F12: approval delegation while a Kepala Divisi is away (HR only).
    Route::get('kelola/delegasi', [DL::class, 'index']);
    Route::post('kelola/delegasi', [DL::class, 'store']);
    Route::get('kelola/delegasi/kepala', [DL::class, 'kepala']);
    Route::post('kelola/delegasi/{id}/batal', [DL::class, 'batal'])->where('id', $ulid);
    Route::get('kelola/karyawan/{userId}/dokumen', [DK::class, 'index'])->where('userId', $uid);
    Route::post('kelola/karyawan/{userId}/dokumen', [DK::class, 'store'])->where('userId', $uid);
    Route::patch('kelola/dokumen/{id}', [DK::class, 'update'])->where('id', $ulid);
    Route::delete('kelola/dokumen/{id}', [DK::class, 'destroy'])->where('id', $ulid);
    Route::get('kelola/dokumen/{id}/berkas', [DK::class, 'berkas'])->where('id', $ulid);
    Route::get('kelola/struktur', [W::class, 'struktur']);

    // Kotak keputusan badge: counts per kind in one call (scope per kind as its own list endpoint).
    Route::get('kelola/keputusan/jumlah', [KP::class, 'jumlah']);

    // Profile change approvals (issue #344): Admin Modul HRIS only.
    Route::get('kelola/perubahan-profil', [V::class, 'indexKelola']);
    Route::get('kelola/perubahan-profil/{id}', [V::class, 'showKelola'])->where('id', '[A-Za-z0-9]+');
    Route::post('kelola/perubahan-profil/{id}/decision', [V::class, 'decideKelola'])->where('id', '[A-Za-z0-9]+');

    Route::get('kelola/divisi', [W::class, 'divisiIndex']);
    Route::post('kelola/divisi', [W::class, 'divisiStore']);
    Route::patch('kelola/divisi/{id}', [W::class, 'divisiUpdate'])->where('id', $ulid);
    Route::delete('kelola/divisi/{id}', [W::class, 'divisiDestroy'])->where('id', $ulid);
    Route::put('kelola/divisi/{id}/kepala', [W::class, 'divisiKepala'])->where('id', $ulid);
    Route::post('kelola/divisi/{id}/pindahkan', [W::class, 'divisiPindahkan'])->where('id', $ulid);

    Route::get('kelola/jabatan', [W::class, 'jabatanIndex']);
    Route::post('kelola/jabatan', [W::class, 'jabatanStore']);
    Route::patch('kelola/jabatan/{id}', [W::class, 'jabatanUpdate'])->where('id', $ulid);
    Route::delete('kelola/jabatan/{id}', [W::class, 'jabatanDestroy'])->where('id', $ulid);
    Route::post('kelola/jabatan-level', [W::class, 'levelStore']);
    Route::patch('kelola/jabatan-level/{id}', [W::class, 'levelUpdate'])->where('id', $ulid);
    Route::delete('kelola/jabatan-level/{id}', [W::class, 'levelDestroy'])->where('id', $ulid);

    // Tim from Divisi + Jabatan (HR): preview, labels per Jabatan, apply.
    Route::get('kelola/tim-otomatis', [TO::class, 'index']);
    Route::put('kelola/tim-otomatis/label', [TO::class, 'label']);
    Route::post('kelola/tim-otomatis/terapkan', [TO::class, 'terapkan']);

    // Master shift (J1–J4), stored in the Jadwal setting.
    Route::get('kelola/shift', [W::class, 'shiftIndex']);
    Route::post('kelola/shift', [W::class, 'shiftStore']);
    Route::patch('kelola/shift/{kode}', [W::class, 'shiftUpdate'])->where('kode', '[A-Za-z0-9_-]+');
    Route::delete('kelola/shift/{kode}', [W::class, 'shiftDestroy'])->where('kode', '[A-Za-z0-9_-]+');

    // Roster history for HR (issue #346): append-only cell events plus the
    // shift changes waiting for the HR fallback decider.
    Route::get('kelola/roster/riwayat', [Y::class, 'riwayat']);
    // One row per roster save (Kepala Divisi publish directly; HR follows).
    Route::get('kelola/roster/aktivitas', [Y::class, 'aktivitas']);
    Route::get('kelola/roster/ringkasan', [Y::class, 'ringkasan']);
    Route::post('kelola/roster/selesai', [Y::class, 'selesai']);
    Route::get('kelola/ubah-shift/{id}', [C::class, 'showUbahKelola'])->where('id', '[A-Za-z0-9]+');
    // HR fallback decider (division without a head, or a head's own request).
    // Same service rule as the head route; Kotak keputusan posts here.
    Route::post('kelola/ubah-shift/{id}/putuskan', [C::class, 'putuskanUbah'])->where('id', '[A-Za-z0-9]+');

    // Attendance corrections for HR: full list plus the rows waiting for
    // the HR fallback decider. Approval writes the punch row.
    Route::get('kelola/koreksi-absen', [C::class, 'indexKoreksiKelola']);
    Route::get('kelola/koreksi-absen/{id}', [C::class, 'showKoreksiKelola'])->where('id', '[A-Za-z0-9]+');
    Route::post('kelola/koreksi-absen/{id}/putuskan', [C::class, 'putuskanKoreksiKelola'])->where('id', '[A-Za-z0-9]+');

    // Roster (J6–J7): planned in HRIS, stored by Jadwal.
    Route::get('roster', [Y::class, 'index']);
    Route::put('roster', [Y::class, 'simpan']);
    Route::get('roster/selisih-cuti', [Y::class, 'selisihCuti']);
    Route::get('roster/rekap', [Y::class, 'rekap']);
    Route::get('roster/aturan', [Y::class, 'aturan']);
    Route::put('roster/aturan', [Y::class, 'simpanAturan']);
    Route::get('me/jadwal', [Y::class, 'saya']);

    // Crew team roster, shift changes, attendance corrections and head
    // approvals (issue #346 + koreksi absen).
    Route::get('tim/divisi', [C::class, 'divisi']);
    Route::get('tim/roster', [C::class, 'roster']);
    Route::get('tim/ubah-shift', [C::class, 'indexUbah']);
    Route::post('tim/ubah-shift', [C::class, 'storeUbah']);
    Route::get('tim/ubah-shift/{id}', [C::class, 'showUbah'])->where('id', '[A-Za-z0-9]+');
    Route::get('tim/persetujuan/ubah-shift/{id}', [C::class, 'showUbahPersetujuan'])->where('id', '[A-Za-z0-9]+');
    Route::post('tim/ubah-shift/{id}/batal', [C::class, 'batalUbah'])->where('id', '[A-Za-z0-9]+');
    Route::get('tim/persetujuan', [C::class, 'persetujuan']);
    Route::post('tim/ubah-shift/{id}/putuskan', [C::class, 'putuskanUbah'])->where('id', '[A-Za-z0-9]+');
    Route::get('tim/koreksi-absen', [C::class, 'indexKoreksi']);
    Route::post('tim/koreksi-absen', [C::class, 'storeKoreksi']);
    Route::get('tim/koreksi-absen/{id}', [C::class, 'showKoreksi'])->where('id', '[A-Za-z0-9]+');
    Route::get('tim/persetujuan/koreksi-absen/{id}', [C::class, 'showKoreksiPersetujuan'])->where('id', '[A-Za-z0-9]+');
    Route::post('tim/koreksi-absen/{id}/batal', [C::class, 'batalKoreksi'])->where('id', '[A-Za-z0-9]+');
    Route::post('tim/koreksi-absen/{id}/putuskan', [C::class, 'putuskanKoreksi'])->where('id', '[A-Za-z0-9]+');
});

/*
 * Public career website (recruitment Phase 4). No auth, no module grant: the
 * website is a guest. `karir.header` sets no-store (and no-referrer on the
 * invitation routes); CORS for this path is KarirCors; the limits are named in
 * HrisServiceProvider. The invitation token in the path is a secret, so those
 * routes also send no-referrer and have a tighter limit.
 */
// Called by the laksamana-push service every minute (shared key, no login).
Route::post('hris/pengingat-absen/jalankan', [PA::class, 'jalankan'])->middleware('throttle:60,1');

Route::middleware('karir.header')->prefix('karir')->group(function () {
    Route::middleware('throttle:karir-baca')->group(function () {
        Route::get('lowongan', [KR::class, 'daftar']);
        Route::get('lowongan/{slug}', [KR::class, 'detail'])->where('slug', '[A-Za-z0-9-]+');
        Route::get('persetujuan', [KR::class, 'persetujuan']);
    });
    Route::post('lamaran', [KR::class, 'lamaran'])->middleware('throttle:karir-kirim');
});
Route::middleware(['karir.header:undangan', 'throttle:karir-undangan'])->prefix('karir')->group(function () {
    Route::get('undangan/{token}', [KR::class, 'infoUndangan'])->where('token', '[A-Za-z0-9_-]+');
    Route::post('undangan/{token}', [KR::class, 'kirimUndangan'])->where('token', '[A-Za-z0-9_-]+')->middleware('throttle:karir-kirim');
    // A receipt number and a phone number are guessable secrets: same limit and headers as the invitation routes,
    // plus the failed-attempt counter inside HrisKarirService::status().
    Route::post('status', [KR::class, 'status']);
});
