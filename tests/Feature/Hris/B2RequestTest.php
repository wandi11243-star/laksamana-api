<?php

use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisPeriode;
use App\Modules\Hris\Models\HrisSaldoMutasi;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisRequestService;
use App\Modules\Jadwal\Services\JadwalService;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/helpers.php';

/*
 * CUTI/PH/IZIN requests (L1): crew file, Kepala Divisi first, HRD second;
 * approval deducts FIFO and writes Jadwal cells; cancelling an approved
 * request refunds. One HTTP identity per test.
 */

function hrisRequest(array $me, array $in): HrisPengajuan
{
    return app(HrisRequestService::class)->create($me, $in);
}

it('files a CUTI request after a balance grant', function () {
    hrisSettings();
    app(HrisBalanceService::class)->adjust('test', 'u-dwipa', 'CUTI', 12, 'Saldo awal Talenta');
    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];

    $r = test()->postJson('/api/v1/hris/requests',
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-04', 'alasan' => 'Keluarga'],
        $h)->assertCreated()->json('data');

    expect($r)->toMatchArray(['jenis' => 'CUTI', 'hari' => 3, 'status' => 'MENUNGGU']);
    // Filing locks nothing: the balance is deducted at approval.
    expect(app(HrisBalanceService::class)->saldo('u-dwipa', 'CUTI'))->toBe(12);

    $list = test()->getJson('/api/v1/hris/requests', $h)->assertOk()->json('data');
    expect(array_column($list, 'id'))->toContain($r['id']);
    test()->getJson("/api/v1/hris/requests/{$r['id']}", $h)->assertOk()->assertJsonPath('data.hari', 3);
});

it('exposes diajukan_at as the filing time in ms', function () {
    hrisSettings();
    app(HrisBalanceService::class)->adjust('test', 'u-dwipa', 'CUTI', 12, 'Saldo awal Talenta');
    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];

    $sebelum = (int) (microtime(true) * 1000);
    $r = test()->postJson('/api/v1/hris/requests',
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-02', 'alasan' => 'Keluarga'],
        $h)->assertCreated()->json('data');
    $sesudah = (int) (microtime(true) * 1000);

    // `created_at` is second-precision, so the ms value floors to the second.
    expect($r['diajukan_at'])->toBeInt()
        ->toBeGreaterThanOrEqual($sebelum - 1000)->toBeLessThanOrEqual($sesudah);
    $row = HrisPengajuan::query()->find($r['id']);
    expect($row->created_at)->not->toBeNull();
    expect($r['diajukan_at'])->toBe((int) $row->created_at->timestamp * 1000);
});

it('refuses requests without balance or without IZIN proof', function () {
    hrisSettings();
    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];

    test()->postJson('/api/v1/hris/requests',
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-04', 'alasan' => 'Keluarga'], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'saldo_kurang');
    test()->postJson('/api/v1/hris/requests',
        ['jenis' => 'IZIN', 'izin_jenis_id' => hrisIzinJenisId(), 'dari' => '2026-11-02', 'alasan' => 'Sakit'], $h)
        ->assertStatus(422)->assertJsonPath('error.message', 'Izin Sakit wajib melampirkan bukti.');

    $r = test()->postJson('/api/v1/hris/requests',
        ['jenis' => 'IZIN', 'izin_jenis_id' => hrisIzinJenisId(), 'dari' => '2026-11-02', 'alasan' => 'Sakit',
            'lampiran' => hrisFoto(), 'lampiran_nama' => 'surat.jpg'], $h)
        ->assertCreated()->json('data');
    expect($r)->toMatchArray(['jenis' => 'IZIN', 'status' => 'MENUNGGU', 'ada_lampiran' => true]);
});

it('rejects hostile proof bytes despite a lying data-URL header', function () {
    hrisSettings();
    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];

    // HTML mengaku JPEG: isi yang disimpan yang menentukan, bukan header.
    test()->postJson('/api/v1/hris/requests',
        ['jenis' => 'IZIN', 'izin_jenis_id' => hrisIzinJenisId(), 'dari' => '2026-11-02', 'alasan' => 'Sakit',
            'lampiran' => 'data:image/jpeg;base64,'.base64_encode('<html><script>alert(1)</script>'),
            'lampiran_nama' => 'bukti.jpg'], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonPath('error.message', 'Lampiran harus PDF, JPG, atau PNG.');

    // Byte EXE mengaku PDF: tetap ditolak dari magic bytes-nya.
    test()->postJson('/api/v1/hris/requests',
        ['jenis' => 'IZIN', 'izin_jenis_id' => hrisIzinJenisId(), 'dari' => '2026-11-02', 'alasan' => 'Sakit',
            'lampiran' => 'data:application/pdf;base64,'.base64_encode('MZ'.str_repeat("\0", 64)),
            'lampiran_nama' => 'bukti.pdf'], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonPath('error.message', 'Lampiran harus PDF, JPG, atau PNG.');
});

it('accepts jpeg, png, and pdf proof bytes', function () {
    hrisSettings();
    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];
    $png1x1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    foreach ([
        ['lampiran' => hrisFoto(), 'lampiran_nama' => 'bukti.jpg'],
        ['lampiran' => $png1x1, 'lampiran_nama' => 'bukti.png'],
        ['lampiran' => base64_encode("%PDF-1.4\n%uji\n"), 'lampiran_nama' => 'bukti.pdf'],
    ] as $i => $bukti) {
        $r = test()->postJson('/api/v1/hris/requests',
            ['jenis' => 'IZIN', 'izin_jenis_id' => hrisIzinJenisId(), 'dari' => '2026-11-0'.($i + 2), 'alasan' => 'Sakit'] + $bukti, $h)
            ->assertCreated()->json('data');
        expect($r)->toMatchArray(['status' => 'MENUNGGU', 'ada_lampiran' => true]);
    }
});

it('rejects an 11th pending attachment with the server quota message', function () {
    hrisSettings();
    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];

    for ($i = 0; $i < 10; $i++) {
        test()->postJson('/api/v1/hris/requests',
            ['jenis' => 'IZIN', 'izin_jenis_id' => hrisIzinJenisId(), 'dari' => '2026-11-'.sprintf('%02d', $i + 1), 'alasan' => "Sakit {$i}",
                'lampiran' => hrisFoto(), 'lampiran_nama' => 'bukti.jpg'], $h)
            ->assertCreated();
    }
    test()->postJson('/api/v1/hris/requests',
        ['jenis' => 'IZIN', 'izin_jenis_id' => hrisIzinJenisId(), 'dari' => '2026-11-20', 'alasan' => 'Sakit lagi',
            'lampiran' => hrisFoto(), 'lampiran_nama' => 'bukti.jpg'], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonPath('error.message',
            'Terlalu banyak lampiran menunggu (maks 10). Selesaikan atau batalkan pengajuan lama dulu.');
});

it('walks CUTI from filing to Jadwal cells', function () {
    Http::fake();
    $crew = hrisBarCrew();
    if ($crew === null) {
        $this->markTestSkipped('no bar crew in the restored roster');
    }
    hrisSettings();
    hrisMakeHr('u-admin');
    app(HrisBalanceService::class)->adjust('test', $crew, 'CUTI', 12, 'Saldo awal Talenta');

    $req = hrisRequest(hrisMe($crew),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-03', 'alasan' => 'Keluarga']);

    // Step 1: the Kepala Divisi (u-arif heads bar).
    $t = hrisToken('u-arif');
    $h = ['Authorization' => 'Bearer '.$t];
    $r = test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DISETUJUI', 'nota' => 'ok'], $h)->assertOk()->json('data');
    expect($r['status'])->toBe('MENUNGGU_HRD');
    $req = HrisPengajuan::query()->find($req->id);
    expect($req->head_oleh_id)->toBe('u-arif');
});

it('finishes HRD approval with deduction and cells', function () {
    Http::fake();
    $crew = hrisBarCrew();
    if ($crew === null) {
        $this->markTestSkipped('no bar crew in the restored roster');
    }
    hrisSettings();
    hrisMakeHr('u-admin');
    app(HrisBalanceService::class)->adjust('test', $crew, 'CUTI', 12, 'Saldo awal Talenta');
    $req = hrisRequest(hrisMe($crew),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-03', 'alasan' => 'Keluarga']);
    app(HrisRequestService::class)->decide(hrisMe('u-arif'), $req, 'DISETUJUI', 'ok');

    // Step 2: HRD, through HTTP (one identity).
    $t = hrisToken('u-admin');
    $h = ['Authorization' => 'Bearer '.$t];
    $r = test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DISETUJUI', 'nota' => 'acc'], $h)->assertOk()->json('data');
    expect($r['status'])->toBe('DISETUJUI');

    expect(app(HrisBalanceService::class)->saldo($crew, 'CUTI'))->toBe(10);
    $cells = app(JadwalService::class)->shiftRange($crew, '2026-11-02', '2026-11-03')['rows'] ?? [];
    expect(array_column($cells, 't'))->toBe(['CUTI', 'CUTI']);
});

it('writes OFF cells with a PH note for approved PH', function () {
    Http::fake();
    $crew = hrisBarCrew();
    if ($crew === null) {
        $this->markTestSkipped('no bar crew in the restored roster');
    }
    hrisSettings();
    hrisMakeHr('u-admin');
    app(HrisBalanceService::class)->adjust('test', $crew, 'PH', 2, 'Saldo awal Talenta');
    $req = hrisRequest(hrisMe($crew),
        ['jenis' => 'PH', 'dari' => '2026-12-28', 'sampai' => '2026-12-28', 'alasan' => 'Ganti libur']);
    app(HrisRequestService::class)->decide(hrisMe('u-arif'), $req, 'DISETUJUI', 'ok');

    $t = hrisToken('u-admin');
    test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DISETUJUI'], ['Authorization' => 'Bearer '.$t])->assertOk();

    expect(app(HrisBalanceService::class)->saldo($crew, 'PH'))->toBe(1);
    $cells = app(JadwalService::class)->shiftRange($crew, '2026-12-28', '2026-12-28')['rows'] ?? [];
    expect($cells[0]['t'])->toBe('OFF');
});

it('lets HR take the head step when the division has none', function () {
    Http::fake();
    hrisSettings();
    hrisMakeHr('u-admin');
    // u-andry has an empty Tim (nonshift): no head will ever own the request.
    app(HrisBalanceService::class)->adjust('test', 'u-andry', 'CUTI', 12, 'Saldo awal Talenta');
    $req = hrisRequest(hrisMe('u-andry'),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-02', 'alasan' => 'Urusan']);

    $t = hrisToken('u-admin');
    $r = test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DISETUJUI'], ['Authorization' => 'Bearer '.$t])->assertOk()->json('data');
    expect($r['status'])->toBe('MENUNGGU_HRD');
});

it('refuses the HRD cell write without Jadwal rights', function () {
    Http::fake();
    hrisSettings(['hr' => ['u-mella']]);
    app(HrisBalanceService::class)->adjust('test', 'u-andry', 'CUTI', 12, 'Saldo awal Talenta');
    $req = hrisRequest(hrisMe('u-andry'),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-02', 'alasan' => 'Urusan']);

    // u-mella is HR by settings (not a jadwal admin): head step passes (no
    // head for nonshift), the cell write is refused with guidance.
    $t = hrisToken('u-mella');
    $h = ['Authorization' => 'Bearer '.$t];
    test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DISETUJUI'], $h)->assertOk()->assertJsonPath('data.status', 'MENUNGGU_HRD');
    test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DISETUJUI'], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'jadwal_tulis_ditolak');
    expect(HrisPengajuan::query()->find($req->id)->status)->toBe('MENUNGGU_HRD');
    expect(app(HrisBalanceService::class)->saldo('u-andry', 'CUTI'))->toBe(12);
});

it('reports and audits an unexpected Jadwal write failure', function () {
    hrisSettings();
    hrisMakeHr('u-admin');
    app(HrisBalanceService::class)->adjust('test', 'u-andry', 'CUTI', 12, 'Saldo awal Talenta');
    $req = hrisRequest(hrisMe('u-andry'),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-02', 'alasan' => 'Urusan']);

    // u-andry has an empty Tim (nonshift): HR takes the head step too.
    $t = hrisToken('u-admin');
    $h = ['Authorization' => 'Bearer '.$t];
    test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DISETUJUI'], $h)->assertOk()->assertJsonPath('data.status', 'MENUNGGU_HRD');

    // A programming error or storage failure (not tidak_berhak, not
    // HrisError) still answers jadwal_tulis_ditolak, but leaves a trail.
    HrisRequestService::$ujiGagalTulis = static function (): void {
        throw new RuntimeException('tulis rusak uji');
    };
    try {
        test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
            ['status' => 'DISETUJUI'], $h)
            ->assertStatus(422)->assertJsonPath('error.code', 'jadwal_tulis_ditolak');
    } finally {
        HrisRequestService::$ujiGagalTulis = null;
    }

    expect(HrisPengajuan::query()->find($req->id)->status)->toBe('MENUNGGU_HRD');
    expect(app(HrisBalanceService::class)->saldo('u-andry', 'CUTI'))->toBe(12);
    expect(HrisAudit::query()->where('aksi', 'pengajuan_gagal_tulis')->where('ref_id', $req->id)->count())->toBe(1);
});

it('forbids self-approval, ends on rejection, and refuses twice', function () {
    $crew = hrisBarCrew();
    if ($crew === null) {
        $this->markTestSkipped('no bar crew in the restored roster');
    }
    hrisSettings();
    app(HrisBalanceService::class)->adjust('test', 'u-arif', 'CUTI', 12, 'Saldo awal Talenta');
    app(HrisBalanceService::class)->adjust('test', $crew, 'CUTI', 12, 'Saldo awal Talenta');
    $sendiri = hrisRequest(hrisMe('u-arif'),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-02', 'alasan' => 'Cuti head']);
    $orang = hrisRequest(hrisMe($crew),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-02', 'alasan' => 'Keluarga']);

    $t = hrisToken('u-arif');
    $h = ['Authorization' => 'Bearer '.$t];
    test()->postJson("/api/v1/hris/requests/{$sendiri->id}/decision", ['status' => 'DISETUJUI'], $h)
        ->assertStatus(403);
    test()->postJson("/api/v1/hris/requests/{$orang->id}/decision", ['status' => 'DITOLAK', 'nota' => 'Rame'], $h)
        ->assertOk()->assertJsonPath('data.status', 'DITOLAK');
    test()->postJson("/api/v1/hris/requests/{$orang->id}/decision", ['status' => 'DISETUJUI'], $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'already_decided');
});

it('lets the requester cancel while waiting, never after approval', function () {
    hrisSettings();
    app(HrisBalanceService::class)->adjust('test', 'u-dwipa', 'CUTI', 12, 'Saldo awal Talenta');
    $req = hrisRequest(hrisMe('u-dwipa'),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-03', 'alasan' => 'Keluarga']);

    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];
    $r = test()->deleteJson("/api/v1/hris/requests/{$req->id}", [], $h)->assertOk()->json('data');
    expect($r['status'])->toBe('DIBATALKAN');
    expect(app(HrisBalanceService::class)->saldo('u-dwipa', 'CUTI'))->toBe(12);
});

it('lets HR cancel an approved request with refund and cell cleanup', function () {
    $crew = hrisBarCrew();
    if ($crew === null) {
        $this->markTestSkipped('no bar crew in the restored roster');
    }
    hrisSettings();
    hrisMakeHr('u-admin');
    app(HrisBalanceService::class)->adjust('test', $crew, 'CUTI', 12, 'Saldo awal Talenta');
    $req = hrisRequest(hrisMe($crew),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-03', 'alasan' => 'Keluarga']);
    app(HrisRequestService::class)->decide(hrisMe('u-arif'), $req->fresh(), 'DISETUJUI', 'ok');
    app(HrisRequestService::class)->decide(hrisMe('u-admin'), $req->fresh(), 'DISETUJUI', 'acc');
    expect(app(HrisBalanceService::class)->saldo($crew, 'CUTI'))->toBe(10);

    $t = hrisToken('u-admin');
    $r = test()->deleteJson("/api/v1/hris/requests/{$req->id}", [],
        ['Authorization' => 'Bearer '.$t])->assertOk()->json('data');
    expect($r['status'])->toBe('DIBATALKAN');
    expect(app(HrisBalanceService::class)->saldo($crew, 'CUTI'))->toBe(12);
    $cells = app(JadwalService::class)->shiftRange($crew, '2026-11-02', '2026-11-03')['rows'] ?? [];
    expect($cells)->toBe([]);
});

it('refuses HR cancel of an approved request inside a locked period', function () {
    $crew = hrisBarCrew();
    if ($crew === null) {
        $this->markTestSkipped('no bar crew in the restored roster');
    }
    hrisSettings();
    hrisMakeHr('u-admin');
    app(HrisBalanceService::class)->adjust('test', $crew, 'CUTI', 12, 'Saldo awal Talenta');
    $req = hrisRequest(hrisMe($crew),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-03', 'alasan' => 'Keluarga']);
    app(HrisRequestService::class)->decide(hrisMe('u-arif'), $req->fresh(), 'DISETUJUI', 'ok');
    app(HrisRequestService::class)->decide(hrisMe('u-admin'), $req->fresh(), 'DISETUJUI', 'acc');
    expect(app(HrisBalanceService::class)->saldo($crew, 'CUTI'))->toBe(10);

    HrisPeriode::query()->updateOrCreate(['bulan' => '2026-11'], ['status' => 'TERKUNCI']);

    $t = hrisToken('u-admin');
    test()->deleteJson("/api/v1/hris/requests/{$req->id}", [],
        ['Authorization' => 'Bearer '.$t])
        ->assertStatus(409)->assertJsonPath('error.code', 'periode_terkunci');
    expect(HrisPengajuan::query()->find($req->id)->status)->toBe('DISETUJUI');
    expect(app(HrisBalanceService::class)->saldo($crew, 'CUTI'))->toBe(10);
    $cells = app(JadwalService::class)->shiftRange($crew, '2026-11-02', '2026-11-03')['rows'] ?? [];
    expect(array_column($cells, 't'))->toBe(['CUTI', 'CUTI']);
});

it('rejects a stale berubah on decide with 409 version_conflict', function () {
    Http::fake();
    $crew = hrisBarCrew();
    if ($crew === null) {
        $this->markTestSkipped('no bar crew in the restored roster');
    }
    hrisSettings();
    hrisMakeHr('u-admin');
    app(HrisBalanceService::class)->adjust('test', $crew, 'CUTI', 12, 'Saldo awal Talenta');
    $req = hrisRequest(hrisMe($crew),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-03', 'alasan' => 'Keluarga']);
    // Head step first: both deciders see MENUNGGU_HRD at the same version.
    app(HrisRequestService::class)->decide(hrisMe('u-arif'), $req, 'DISETUJUI', 'ok');
    $v = (int) HrisPengajuan::query()->find($req->id)->version;

    $t = hrisToken('u-admin');
    $h = ['Authorization' => 'Bearer '.$t];
    test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DISETUJUI', 'nota' => 'acc', 'berubah' => $v], $h)
        ->assertOk()->assertJsonPath('data.status', 'DISETUJUI');
    // Second decider with the same (now stale) token: 409, first decision stands.
    test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DITOLAK', 'nota' => 'batal', 'berubah' => $v], $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'version_conflict');
    $row = HrisPengajuan::query()->find($req->id);
    expect($row->status)->toBe('DISETUJUI');
    expect($row->hrd_nota)->toBe('acc');
});

it('rejects cancel with a stale berubah after a decision', function () {
    Http::fake();
    $crew = hrisBarCrew();
    if ($crew === null) {
        $this->markTestSkipped('no bar crew in the restored roster');
    }
    hrisSettings();
    hrisMakeHr('u-admin');
    app(HrisBalanceService::class)->adjust('test', $crew, 'CUTI', 12, 'Saldo awal Talenta');
    $req = hrisRequest(hrisMe($crew),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-03', 'alasan' => 'Keluarga']);
    $v0 = (int) HrisPengajuan::query()->find($req->id)->version;
    app(HrisRequestService::class)->decide(hrisMe('u-arif'), $req, 'DISETUJUI', 'ok');

    // The requester cancels with the filing-time token (?berubah=, like the
    // PWA sends): someone moved the request on, so this is a 409.
    $t = hrisToken($crew);
    test()->deleteJson("/api/v1/hris/requests/{$req->id}?berubah={$v0}", [],
        ['Authorization' => 'Bearer '.$t])
        ->assertStatus(409)->assertJsonPath('error.code', 'version_conflict');
    expect(HrisPengajuan::query()->find($req->id)->status)->toBe('MENUNGGU_HRD');
});

it('refuses DITOLAK without a crew note', function () {
    $crew = hrisBarCrew();
    if ($crew === null) {
        $this->markTestSkipped('no bar crew in the restored roster');
    }
    hrisSettings();
    app(HrisBalanceService::class)->adjust('test', $crew, 'CUTI', 12, 'Saldo awal Talenta');
    $req = hrisRequest(hrisMe($crew),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-02', 'alasan' => 'Keluarga']);

    $t = hrisToken('u-arif');
    test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DITOLAK'], ['Authorization' => 'Bearer '.$t])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonPath('error.message', 'Penolakan wajib disertai catatan untuk kru.');
    expect(HrisPengajuan::query()->find($req->id)->status)->toBe('MENUNGGU');
});

it('rolls back the deduction when the Jadwal cell write fails', function () {
    $crew = hrisBarCrew();
    if ($crew === null) {
        $this->markTestSkipped('no bar crew in the restored roster');
    }
    hrisSettings();
    hrisMakeHr('u-admin');
    app(HrisBalanceService::class)->adjust('test', $crew, 'CUTI', 12, 'Saldo awal Talenta');
    $req = hrisRequest(hrisMe($crew),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-03', 'alasan' => 'Keluarga']);
    app(HrisRequestService::class)->decide(hrisMe('u-arif'), $req->fresh(), 'DISETUJUI', 'ok');
    $t = hrisToken('u-admin');

    // The roster refuses the write after the deduction: the approval fails
    // and the ledger is left untouched.
    $blob = app(JadwalService::class)->setting();
    $this->mock(JadwalService::class, function ($m) use ($blob): void {
        $m->shouldReceive('divisiUser')->andReturn('bar');
        $m->shouldReceive('divHasHead')->andReturn(true);
        $m->shouldReceive('setting')->andReturn($blob);
        $m->shouldReceive('saveCells')->andThrow(new RuntimeException('roster down'));
    });

    test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DISETUJUI', 'nota' => 'acc'], ['Authorization' => 'Bearer '.$t])
        ->assertStatus(422)->assertJsonPath('error.code', 'jadwal_tulis_ditolak');
    expect(HrisPengajuan::query()->find($req->id)->status)->toBe('MENUNGGU_HRD');
    expect(app(HrisBalanceService::class)->saldo($crew, 'CUTI'))->toBe(12);
    expect(HrisSaldoMutasi::query()->where('sumber_tipe', 'PENGAJUAN')
        ->where(fn ($q) => $q->where('sumber_id', $req->id)->orWhere('sumber_id', 'like', $req->id.'#%'))
        ->count())->toBe(0);
});

it('skips legacy CUTI the balance cannot cover', function () {
    hrisSettings();
    $this->mock(JadwalService::class, function ($m): void {
        $m->shouldReceive('listRequests')->andReturn([[
            'id' => 'JL-UJI', 'userId' => 'u-dwipa', 'jenis' => 'CUTI',
            'dari' => '2026-11-02', 'sampai' => '2026-11-03', 'alasan' => 'Cuti lama',
            'status' => 'DISETUJUI',
        ]]);
    });

    $out = app(HrisRequestService::class)->syncCutiJadwalLama();

    expect($out)->toMatchArray(['dipakai' => 0, 'terlewat' => ['JL-UJI']]);
    expect(app(HrisBalanceService::class)->saldo('u-dwipa', 'CUTI'))->toBe(0);
});

it('keeps the legacy list shape without meta when no paging params are given', function () {
    hrisSettings();
    app(HrisBalanceService::class)->adjust('test', 'u-dwipa', 'CUTI', 12, 'Saldo awal Talenta');
    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];
    hrisRequest(hrisMe('u-dwipa'),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-02', 'alasan' => 'Keluarga']);

    $body = test()->getJson('/api/v1/hris/requests', $h)->assertOk()->json();
    expect($body)->toHaveKey('data')->not->toHaveKey('meta');
    expect($body['data'])->toHaveCount(1);
});

it('pages the request list with an accurate total', function () {
    hrisSettings();
    app(HrisBalanceService::class)->adjust('test', 'u-dwipa', 'CUTI', 12, 'Saldo awal Talenta');
    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];
    $ids = [];
    foreach (['2026-11-02', '2026-11-03', '2026-11-04'] as $tgl) {
        $ids[] = hrisRequest(hrisMe('u-dwipa'),
            ['jenis' => 'CUTI', 'dari' => $tgl, 'sampai' => $tgl, 'alasan' => 'Keluarga'])->id;
    }

    $p1 = test()->getJson('/api/v1/hris/requests?per_page=2', $h)->assertOk()->json();
    expect($p1['data'])->toHaveCount(2);
    expect($p1['meta'])->toMatchArray(['total' => 3, 'page' => 1, 'per_page' => 2]);
    expect(array_column($p1['data'], 'id'))->toBe([$ids[2], $ids[1]]);

    $p2 = test()->getJson('/api/v1/hris/requests?page=2&per_page=2', $h)->assertOk()->json();
    expect(array_column($p2['data'], 'id'))->toBe([$ids[0]]);
    expect($p2['meta'])->toMatchArray(['total' => 3, 'page' => 2, 'per_page' => 2]);

    // `page` alone still pages, with the legacy 500 cap as the default.
    $def = test()->getJson('/api/v1/hris/requests?page=1', $h)->assertOk()->json();
    expect($def['meta'])->toMatchArray(['total' => 3, 'page' => 1, 'per_page' => 500]);
    expect($def['data'])->toHaveCount(3);
});

it('rejects out-of-range paging params', function () {
    hrisSettings();
    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];

    test()->getJson('/api/v1/hris/requests?per_page=501', $h)->assertStatus(422);
    test()->getJson('/api/v1/hris/requests?page=0', $h)->assertStatus(422);
    test()->getJson('/api/v1/hris/requests?per_page=0', $h)->assertStatus(422);
});

it('replays a retried filing with the same idempotency key', function () {
    hrisSettings();
    app(HrisBalanceService::class)->adjust('test', 'u-dwipa', 'CUTI', 12, 'Saldo awal Talenta');
    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];
    $body = ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-04',
        'alasan' => 'Keluarga', 'idempotency_key' => 'k-030-ajukan-ulang'];

    $satu = test()->postJson('/api/v1/hris/requests', $body, $h)->assertCreated()->json('data');
    $dua = test()->postJson('/api/v1/hris/requests', $body, $h)->assertOk()->json('data');

    expect($dua['id'])->toBe($satu['id']);
    expect(HrisPengajuan::query()->where('user_id', 'u-dwipa')
        ->where('idempotency_key', 'k-030-ajukan-ulang')->count())->toBe(1);
    // A replay files nothing new: the balance is still deducted at approval.
    expect(app(HrisBalanceService::class)->saldo('u-dwipa', 'CUTI'))->toBe(12);
});

it('rejects key reuse with a different payload', function () {
    hrisSettings();
    app(HrisBalanceService::class)->adjust('test', 'u-dwipa', 'CUTI', 12, 'Saldo awal Talenta');
    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];
    $body = ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-04',
        'alasan' => 'Keluarga', 'idempotency_key' => 'k-030-bentrok'];

    test()->postJson('/api/v1/hris/requests', $body, $h)->assertCreated();
    test()->postJson('/api/v1/hris/requests', array_merge($body, ['alasan' => 'Liburan']), $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_bentrok');
});

it('files twice without a key, like old clients', function () {
    hrisSettings();
    app(HrisBalanceService::class)->adjust('test', 'u-dwipa', 'CUTI', 12, 'Saldo awal Talenta');
    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];
    $body = ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-04', 'alasan' => 'Keluarga'];

    $satu = test()->postJson('/api/v1/hris/requests', $body, $h)->assertCreated()->json('data');
    $dua = test()->postJson('/api/v1/hris/requests', $body, $h)->assertCreated()->json('data');

    expect($dua['id'])->not->toBe($satu['id']);
});
