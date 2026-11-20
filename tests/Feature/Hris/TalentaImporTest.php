<?php

require_once __DIR__.'/helpers.php';

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKaryawanRiwayat;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisPeriode;
use App\Modules\Hris\Models\HrisRosterEvent;
use App\Modules\Hris\Models\HrisRosterSimpan;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisPenempatanTanggal;
use App\Modules\Hris\Services\HrisRosterService;
use App\Modules\Hris\Services\HrisTalentaImporService;
use App\Modules\Jadwal\Services\JadwalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function talentaImporFixture(string $name, string $talentaId = 'talenta-preview-test', string $firstDate = '2026-12-01'): string
{
    $path = tempnam(sys_get_temp_dir(), 'talenta-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $schedule = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    $lastDate = (new DateTimeImmutable($firstDate))->modify('+30 days');
    $schedule .= '<row r="1"><c r="A1" t="inlineStr"><is><t>Schedule '.(new DateTimeImmutable($firstDate))->format('D d/m/y').' to '.$lastDate->format('D d/m/y').'</t></is></c></row><row r="3">';
    foreach (['A3' => 'ID', 'B3' => 'Employee', 'C3' => 'Scheduled hour'] as $ref => $value) {
        $schedule .= '<c r="'.$ref.'" t="inlineStr"><is><t>'.$value.'</t></is></c>';
    }
    for ($i = 0; $i < 31; $i++) {
        $date = (new DateTimeImmutable($firstDate))->modify('+'.$i.' days');
        $schedule .= '<c r="'.talentaImporCol($i + 4).'3" t="inlineStr"><is><t>'.$date->format('D d/m/y').'</t></is></c>';
    }
    $schedule .= '</row><row r="4"><c r="A4" t="inlineStr"><is><t>'.$talentaId.'</t></is></c><c r="B4" t="inlineStr"><is><t>'.$name.'</t></is></c>';
    $schedule .= '<c r="D4" t="inlineStr"><is><t>M&#10;11:00 - 21:00</t></is></c></row></sheetData></worksheet>';
    $shift = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="3">';
    foreach (['A3' => 'Name', 'B3' => 'Work Start', 'C3' => 'Work End', 'D3' => 'Break start', 'E3' => 'Break end'] as $ref => $value) {
        $shift .= '<c r="'.$ref.'" t="inlineStr"><is><t>'.$value.'</t></is></c>';
    }
    $shift .= '</row><row r="4"><c r="A4" t="inlineStr"><is><t>M | MIDDLE</t></is></c><c r="B4" t="inlineStr"><is><t>11:00</t></is></c><c r="C4" t="inlineStr"><is><t>21:00</t></is></c></row></sheetData></worksheet>';
    $zip->addFromString('xl/worksheets/sheet1.xml', $schedule);
    $zip->addFromString('xl/worksheets/sheet2.xml', $shift);
    $zip->close();

    return $path;
}

function talentaImporCol(int $number): string
{
    $column = '';
    while ($number > 0) {
        $number--;
        $column = chr(65 + $number % 26).$column;
        $number = intdiv($number, 26);
    }

    return $column;
}

function talentaImporAddDayCell(string $path, string $cellRef, string $value): void
{
    $zip = new ZipArchive;
    $zip->open($path);
    $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
    $xml = str_replace('</row></sheetData>', '<c r="'.$cellRef.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c></row></sheetData>', $xml);
    $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
    $zip->close();
}

it('does not treat HR settings membership as import authority', function () {
    hrisSettings(['hr' => ['u-yuzaalfarel']]);
    $token = hrisToken('u-yuzaalfarel');

    $this->withToken($token)->postJson('/api/v1/hris/kelola/roster-impor/preview')
        ->assertForbidden()->assertJsonPath('error.code', 'forbidden');
});

it('allows an HRIS module admin through to XLSX validation', function () {
    hrisMakeHr('u-rizkiarfan');
    $token = hrisToken('u-rizkiarfan');

    $this->withToken($token)->postJson('/api/v1/hris/kelola/roster-impor/preview')
        ->assertStatus(422);
});

it('builds a mappable preview from the workbook and keeps blank days untouched', function () {
    $uid = 'u-yuzaalfarel';
    hrisMakeHr('u-rizkiarfan');
    $user = officeUser($uid);
    $division = HrisDivisi::query()->create(['id' => (string) Str::ulid(), 'kode' => 'impor-bar', 'nama' => 'Bar Impor', 'jenis' => 'shift', 'aktif' => true]);
    $employee = HrisKaryawan::query()->create(['id' => (string) Str::ulid(), 'user_id' => $uid, 'divisi_id' => $division->id,
        'status_kerja' => 'TETAP', 'tanggal_gabung' => '2025-01-01']);
    HrisKaryawanRiwayat::query()->create(['karyawan_id' => $employee->id, 'kolom' => 'divisi', 'nilai_lama' => null,
        'nilai_baru' => $division->id, 'berlaku_dari' => '2025-01-01', 'dibuat_oleh' => 'Uji']);

    $cellState = null;
    $jadwal = Mockery::mock(JadwalService::class)->makePartial();
    $jadwal->shouldReceive('setting')->andReturn((object) ['shifts' => (object) ['M' => ['n' => 'MIDDLE', 'm' => '11:00', 's' => '21:00', 'libur' => false]]]);
    $jadwal->shouldReceive('readCell')->andReturnUsing(function () use (&$cellState) {
        return $cellState;
    });
    app()->instance(JadwalService::class, $jadwal);
    $file = talentaImporFixture($user['name']);

    try {
        $actor = ['id' => 'u-rizkiarfan', 'name' => 'HR Uji'];
        $service = app(HrisTalentaImporService::class);
        $preview = $service->preview($file, $actor, app(HrisLingkup::class));
        expect($preview['jumlah_isu'])->toBe(1)
            ->and($preview['sel'])->toBe(0);

        $mapped = $service->pemetaan($preview['id'], $actor, ['shift' => ['M' => 'M']], app(HrisLingkup::class));
        expect($mapped['jumlah_isu'])->toBe(0)
            ->and($mapped['sel'])->toBe(1)
            ->and(count($mapped['rows'][0]['cells']))->toBe(1);

        $target = ['t' => 'M', 'm' => '11:00', 's' => '21:00', 'n' => 'Talenta'];
        $date = '2026-12-01';
        $cellKey = $uid.'|'.$date;
        $jadwal->shouldReceive('applyCellBatchIfUnchanged')->once()->andReturn(['state' => 'written', 'receipt' => [
            $cellKey => ['u' => $uid, 'd' => $date, 'before' => null, 'target' => $target, 'marker' => 'HRIS-IMPORT:'.$preview['id']],
        ]]);
        $committed = $service->commit($preview['id'], $mapped['token'], $preview['id'], $actor, app(HrisLingkup::class));
        expect($committed['status'])->toBe('APPLIED')->and($committed['jumlah_sel'])->toBe(1);
        expect($service->commit($preview['id'], $mapped['token'], $preview['id'], $actor, app(HrisLingkup::class))['idempotent'])->toBeTrue();

        $jadwal->shouldReceive('undoCellBatch')->once()->andReturn('undone');
        expect($service->undo($preview['id'], $actor, app(HrisLingkup::class))['status'])->toBe('UNDONE')
            ->and(HrisRosterEvent::query()->whereIn('simpan_id', [$committed['simpan_id'], DB::connection('core')->table('hris_roster_impor')->where('id', $preview['id'])->value('undo_simpan_id')])->count())->toBe(2);

        $staleMappingPreview = $service->preview($file, $actor, app(HrisLingkup::class));
        DB::connection('core')->table('hris_roster_impor_pemetaan')->where('jenis', 'SHIFT')->where('kunci_sumber', 'M')->update(['version' => 2]);
        $staleMapping = hrisError(fn () => $service->commit($staleMappingPreview['id'], $staleMappingPreview['token'], $staleMappingPreview['id'], $actor, app(HrisLingkup::class)));
        expect($staleMapping->errorCode)->toBe('preview_kedaluwarsa');

        $staleCellPreview = $service->preview($file, $actor, app(HrisLingkup::class));
        $cellState = ['u' => $uid, 'd' => $date, 't' => 'M', 'm' => '11:00', 's' => '21:00', 'n' => 'Other editor',
            'updated_by' => 'HR', 'updated_at' => '2026-11-20 10:00:00', 'version' => 2];
        $staleCell = hrisError(fn () => $service->commit($staleCellPreview['id'], $staleCellPreview['token'], $staleCellPreview['id'], $actor, app(HrisLingkup::class)));
        expect($staleCell->errorCode)->toBe('preview_kedaluwarsa');
    } finally {
        unlink($file);
    }
});

it('recovers APPLYING only from its durable before snapshot and parks interrupted undo', function () {
    hrisMakeHr('u-rizkiarfan');
    $actor = ['id' => 'u-rizkiarfan', 'name' => 'HR Uji'];
    $id = strtolower((string) Str::ulid());
    $token = hash('sha256', 'preview');
    $target = ['t' => 'M', 'm' => '11:00', 's' => '21:00', 'n' => 'Talenta'];
    $current = ['u' => 'u-yuzaalfarel', 'd' => '2026-12-01'] + $target + [
        'updated_by' => 'HRIS-IMPORT:'.$id, 'updated_at' => '2026-11-20 10:00:00', 'version' => 1,
    ];
    DB::connection('core')->table('hris_roster_impor')->insert([
        'id' => $id, 'operation_id' => $id, 'payload_hash' => hash('sha256', 'workbook'), 'actor_id' => $actor['id'], 'actor_name' => $actor['name'],
        'tanggal_dari' => '2026-12-01', 'tanggal_sampai' => '2026-12-31', 'status' => 'APPLYING', 'source_rows' => '[]', 'mappings' => '[]',
        'issues' => '[]', 'preview_version' => 1, 'preview_token' => $token, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::connection('core')->table('hris_roster_impor_sel')->insert([
        'id' => strtolower((string) Str::ulid()), 'impor_id' => $id, 'user_id' => 'u-yuzaalfarel', 'tanggal' => '2026-12-01',
        'expected_hash' => hash('sha256', 'null'), 'before_cell' => null, 'target_cell' => json_encode($target), 'divisi' => 'bar',
        'sumber_kode' => 'M', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $jadwal = Mockery::mock(JadwalService::class)->makePartial();
    $jadwal->shouldReceive('cellHasTargetForImport')->once()->with($current, $target, $id)->andReturnTrue();
    $jadwal->shouldReceive('withImportCellsLocked')->once()->andReturnUsing(fn ($cells, $callback) => $callback(['u-yuzaalfarel|2026-12-01' => $current]));
    app()->instance(JadwalService::class, $jadwal);
    $service = app(HrisTalentaImporService::class);
    $recovered = $service->commit($id, $token, $id, $actor, app(HrisLingkup::class));
    expect($recovered['status'])->toBe('APPLIED')->and($recovered['pulih'])->toBeTrue();

    $changedId = strtolower((string) Str::ulid());
    $changedToken = hash('sha256', 'changed-marker');
    DB::connection('core')->table('hris_roster_impor')->insert([
        'id' => $changedId, 'operation_id' => $changedId, 'payload_hash' => hash('sha256', 'changed-workbook'), 'actor_id' => $actor['id'], 'actor_name' => $actor['name'],
        'tanggal_dari' => '2026-12-01', 'tanggal_sampai' => '2026-12-31', 'status' => 'APPLYING', 'source_rows' => '[]', 'mappings' => '[]',
        'issues' => '[]', 'preview_version' => 1, 'preview_token' => $changedToken, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::connection('core')->table('hris_roster_impor_sel')->insert([
        'id' => strtolower((string) Str::ulid()), 'impor_id' => $changedId, 'user_id' => 'u-yuzaalfarel', 'tanggal' => '2026-12-02',
        'expected_hash' => hash('sha256', 'null'), 'before_cell' => null, 'target_cell' => json_encode($target), 'divisi' => 'bar',
        'sumber_kode' => 'M', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $changedCell = ['u' => 'u-yuzaalfarel', 'd' => '2026-12-02', 't' => 'M', 'm' => '10:00', 's' => '20:00', 'n' => 'Editor lain',
        'updated_by' => 'Editor lain', 'updated_at' => '2026-11-20 10:00:00', 'version' => 2];
    $jadwal->shouldReceive('cellHasTargetForImport')->once()->with($changedCell, $target, $changedId)->andReturnFalse();
    $jadwal->shouldReceive('withImportCellsLocked')->once()->andReturnUsing(fn ($cells, $callback) => $callback(['u-yuzaalfarel|2026-12-02' => $changedCell]));
    $jadwal->shouldNotReceive('applyCellBatchIfUnchanged');
    $changed = hrisError(fn () => $service->commit($changedId, $changedToken, $changedId, $actor, app(HrisLingkup::class)));
    expect($changed->errorCode)->toBe('needs_review')
        ->and(DB::connection('core')->table('hris_roster_impor')->where('id', $changedId)->value('status'))->toBe('NEEDS_REVIEW');

    $undoId = strtolower((string) Str::ulid());
    DB::connection('core')->table('hris_roster_impor')->insert([
        'id' => $undoId, 'operation_id' => $undoId, 'payload_hash' => hash('sha256', 'workbook'), 'actor_id' => $actor['id'], 'actor_name' => $actor['name'],
        'tanggal_dari' => '2026-12-01', 'tanggal_sampai' => '2026-12-31', 'status' => 'UNDOING', 'source_rows' => '[]', 'mappings' => '[]',
        'issues' => '[]', 'preview_version' => 1, 'preview_token' => hash('sha256', 'undo'), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $error = hrisError(fn () => $service->undo($undoId, $actor, app(HrisLingkup::class)));
    expect($error->errorCode)->toBe('undo_needs_review')
        ->and(DB::connection('core')->table('hris_roster_impor')->where('id', $undoId)->value('status'))->toBe('NEEDS_REVIEW');
});

it('returns APPLYING recovery credentials only to the batch owner after reloading detail', function () {
    hrisMakeHr('u-yuzaalfarel');
    hrisMakeHr('u-rizkiarfan');
    $owner = 'u-yuzaalfarel';
    $id = strtolower((string) Str::ulid());
    $token = hash('sha256', 'durable-recovery');
    DB::connection('core')->table('hris_roster_impor')->insert([
        'id' => $id, 'operation_id' => $id, 'payload_hash' => hash('sha256', 'workbook'), 'actor_id' => $owner, 'actor_name' => 'Pemilik Batch',
        'tanggal_dari' => '2026-12-01', 'tanggal_sampai' => '2026-12-31', 'status' => 'APPLYING', 'source_rows' => '[]', 'mappings' => '[]',
        'issues' => '[]', 'preview_version' => 2, 'preview_token' => $token, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->withToken(hrisToken($owner))->getJson('/api/v1/hris/kelola/roster-impor/'.$id)
        ->assertOk()->assertJsonPath('data.can_recover', true)
        ->assertJsonPath('data.recovery.token', $token)->assertJsonPath('data.recovery.operation_id', $id);
    expect(DB::connection('core')->table('hris_roster_impor')->where('id', $id)->value('status'))->toBe('APPLYING');
});

it('does not return another owners recovery credentials to an HRIS admin', function () {
    hrisMakeHr('u-rizkiarfan');
    $id = strtolower((string) Str::ulid());
    DB::connection('core')->table('hris_roster_impor')->insert([
        'id' => $id, 'operation_id' => $id, 'payload_hash' => hash('sha256', 'workbook'), 'actor_id' => 'u-yuzaalfarel', 'actor_name' => 'Pemilik Batch',
        'tanggal_dari' => '2026-12-01', 'tanggal_sampai' => '2026-12-31', 'status' => 'APPLYING', 'source_rows' => '[]', 'mappings' => '[]',
        'issues' => '[]', 'preview_version' => 1, 'preview_token' => hash('sha256', 'private-token'), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $foreignToken = hrisToken('u-rizkiarfan');
    $this->withToken($foreignToken)->getJson('/api/v1/hris/kelola/roster-impor/'.$id)
        ->assertOk()->assertJsonPath('data.can_recover', false)->assertJsonPath('data.recovery', null);
    $this->withToken($foreignToken)->postJson('/api/v1/hris/kelola/roster-impor/'.$id.'/impor', [
        'token' => hash('sha256', 'private-token'), 'operation_id' => $id,
    ])->assertNotFound()->assertJsonPath('error.code', 'not_found');
    expect(DB::connection('core')->table('hris_roster_impor')->where('id', $id)->value('status'))->toBe('APPLYING');
});

it('imports and undoes a real Jadwal batch while preserving every source row for mapping', function () {
    $uid = 'u-yuzaalfarel';
    hrisMakeHr('u-rizkiarfan');
    $user = officeUser($uid);
    $division = HrisDivisi::query()->create(['id' => (string) Str::ulid(), 'kode' => 'talenta-real-bar', 'nama' => 'Bar Talenta', 'jenis' => 'shift', 'aktif' => true]);
    $employee = HrisKaryawan::query()->create(['id' => (string) Str::ulid(), 'user_id' => $uid, 'divisi_id' => $division->id,
        'status_kerja' => 'TETAP', 'tanggal_gabung' => '2025-01-01']);
    HrisKaryawanRiwayat::query()->create(['karyawan_id' => $employee->id, 'kolom' => 'divisi', 'nilai_lama' => null,
        'nilai_baru' => $division->id, 'berlaku_dari' => '2025-01-01', 'dibuat_oleh' => 'Uji']);
    $jadwal = app(JadwalService::class);
    $jadwal->saveSetting(['shifts' => ['M' => ['n' => 'MIDDLE', 'm' => '11:00', 's' => '21:00', 'libur' => 0, 'aktif' => 1, 'divisi' => ['talenta-real-bar']]]], 'Uji');
    $file = talentaImporFixture('Nama Belum Dipetakan');

    try {
        $actor = ['id' => 'u-rizkiarfan', 'name' => 'HR Uji'];
        $service = app(HrisTalentaImporService::class);
        $preview = $service->preview($file, $actor, app(HrisLingkup::class));
        expect($preview['rows'])->toHaveCount(1)
            ->and($preview['rows'][0]['user_id'])->toBeNull()
            ->and($preview['rows'][0]['sumber_sel'][0]['status'])->toBe('SHIFT_BELUM_DIPETAKAN')
            ->and($preview['opsi']['sumber_shift'])->toContain('M');
        $this->withToken(hrisToken($actor['id']))->getJson('/api/v1/hris/kelola/roster-impor/'.$preview['id'])
            ->assertOk()->assertJsonPath('data.id', $preview['id'])->assertJsonPath('data.rows.0.talenta_id', 'talenta-preview-test');

        $mapped = $service->pemetaan($preview['id'], $actor, ['karyawan' => ['talenta-preview-test' => $uid], 'shift' => ['M' => 'M']], app(HrisLingkup::class));
        expect($mapped['jumlah_isu'])->toBe(0)->and($mapped['sel'])->toBe(1);
        $result = $service->commit($preview['id'], $mapped['token'], $preview['id'], $actor, app(HrisLingkup::class));
        expect($result['status'])->toBe('APPLIED')->and($result['jumlah_sel'])->toBe(1)
            ->and($jadwal->readCell($uid, '2026-12-01')['t'])->toBe('M');
        $foreign = hrisError(fn () => $service->undo($preview['id'], ['id' => 'u-mella', 'name' => 'Kepala Lain'], app(HrisLingkup::class)));
        expect($foreign->errorCode)->toBe('not_found');
        $undo = $service->undo($preview['id'], $actor, app(HrisLingkup::class));
        expect($undo['status'])->toBe('UNDONE')->and($undo['simpan_id'])->not->toBe($result['simpan_id'])
            ->and($jadwal->readCell($uid, '2026-12-01'))->toBeNull()
            ->and(DB::connection('core')->table('hris_roster_impor')->where('id', $preview['id'])->value('receipt'))->not->toBeNull();

        $jadwal->saveCells([['u' => $uid, 'd' => '2026-12-01', 't' => 'M', 'm' => '11:00', 's' => '21:00', 'n' => 'Jadwal awal']], [], 'Jadwal awal',
            ['id' => 'u-rizkiarfan', 'name' => 'HR Uji', 'adminModules' => ['*']]);
        $noOp = $service->preview($file, $actor, app(HrisLingkup::class));
        expect($noOp['jumlah_isu'])->toBe(0)->and($noOp['sel'])->toBe(0)
            ->and($noOp['rows'][0]['sumber_sel'][0]['status'])->toBe('TIDAK_BERUBAH');
        $noOpResult = $service->commit($noOp['id'], $noOp['token'], $noOp['id'], $actor, app(HrisLingkup::class));
        expect($noOpResult['status'])->toBe('NO_CHANGES')->and($noOpResult['simpan_id'])->toBeNull()
            ->and(HrisRosterSimpan::query()->whereKey($noOp['id'])->exists())->toBeFalse();

        $jadwal->saveCells([], [['u' => $uid, 'd' => '2026-12-01']], 'Hapus untuk uji',
            ['id' => 'u-rizkiarfan', 'name' => 'HR Uji', 'adminModules' => ['*']]);
        $staleShift = $service->preview($file, $actor, app(HrisLingkup::class));
        $jadwal->saveSetting(['shifts' => ['M' => ['n' => 'MIDDLE berubah', 'm' => '12:00', 's' => '22:00', 'libur' => 0, 'aktif' => 1,
            'divisi' => ['talenta-real-bar']]]], 'Uji ubah shift');
        $shiftError = hrisError(fn () => $service->commit($staleShift['id'], $staleShift['token'], $staleShift['id'], $actor, app(HrisLingkup::class)));
        expect($shiftError->errorCode)->toBe('preview_kedaluwarsa')
            ->and($jadwal->readCell($uid, '2026-12-01'))->toBeNull();
    } finally {
        unlink($file);
    }
});

it('keeps incomplete-history cells visible and lets HR exclude one blocked date before checks', function () {
    $uid = 'u-yuzaalfarel';
    hrisMakeHr('u-rizkiarfan');
    $user = officeUser($uid);
    $division = HrisDivisi::query()->create(['id' => (string) Str::ulid(), 'kode' => 'talenta-no-history', 'nama' => 'No History', 'jenis' => 'shift', 'aktif' => true]);
    HrisKaryawan::query()->create(['id' => (string) Str::ulid(), 'user_id' => $uid, 'divisi_id' => $division->id,
        'status_kerja' => 'TETAP', 'tanggal_gabung' => '2025-01-01']);
    $jadwal = app(JadwalService::class);
    $jadwal->saveSetting(['shifts' => ['M' => ['n' => 'MIDDLE', 'm' => '11:00', 's' => '21:00', 'libur' => 0, 'aktif' => 1]]], 'Uji');
    $file = talentaImporFixture($user['name']);
    try {
        $actor = ['id' => 'u-rizkiarfan', 'name' => 'HR Uji'];
        $service = app(HrisTalentaImporService::class);
        $preview = $service->preview($file, $actor, app(HrisLingkup::class));
        expect($preview['rows'])->toHaveCount(1)->and($preview['rows'][0]['user_id'])->toBe($uid);

        $blocked = $service->pemetaan($preview['id'], $actor, ['shift' => ['M' => 'M']], app(HrisLingkup::class));
        expect($blocked['jumlah_isu'])->toBe(1)
            ->and($blocked['isu'][0]['kode'])->toBe('RIWAYAT_DIVISI_TIDAK_LENGKAP')
            ->and($blocked['rows'][0]['sumber_sel'][0]['status'])->toBe('RIWAYAT_DIVISI_TIDAK_LENGKAP');
        $mapped = $service->pemetaan($preview['id'], $actor, ['pilihan' => ['talenta-preview-test|2026-12-01' => 'EXCLUDE']], app(HrisLingkup::class));
        expect($mapped['jumlah_isu'])->toBe(0)->and($mapped['sel'])->toBe(0)
            ->and($mapped['rows'][0]['sumber_sel'][0]['status'])->toBe('DIKECUALIKAN');
        expect($service->commit($preview['id'], $mapped['token'], $preview['id'], $actor, app(HrisLingkup::class))['status'])->toBe('NO_CHANGES')
            ->and($jadwal->readCell($uid, '2026-12-01'))->toBeNull();
    } finally {
        unlink($file);
    }
});

it('authorizes a transferred User by work date and returns only allowed membership dates to the head', function () {
    $uid = 'u-yuzaalfarel';
    $user = officeUser($uid);
    $bar = HrisDivisi::query()->firstOrCreate(['kode' => 'bar'], ['id' => (string) Str::ulid(), 'nama' => 'Bar', 'jenis' => 'shift', 'aktif' => true]);
    $floor = HrisDivisi::query()->firstOrCreate(['kode' => 'floor'], ['id' => (string) Str::ulid(), 'nama' => 'Floor', 'jenis' => 'shift', 'aktif' => true]);
    $employee = HrisKaryawan::query()->create(['id' => (string) Str::ulid(), 'user_id' => $uid, 'divisi_id' => $floor->id,
        'status_kerja' => 'TETAP', 'tanggal_gabung' => '2025-01-01']);
    HrisKaryawanRiwayat::query()->create(['karyawan_id' => $employee->id, 'kolom' => 'divisi', 'nilai_lama' => null,
        'nilai_baru' => $bar->id, 'berlaku_dari' => '2025-01-01', 'dibuat_oleh' => 'Uji']);
    HrisKaryawanRiwayat::query()->create(['karyawan_id' => $employee->id, 'kolom' => 'divisi', 'nilai_lama' => $bar->id,
        'nilai_baru' => $floor->id, 'berlaku_dari' => '2026-12-15', 'dibuat_oleh' => 'Uji']);
    $jadwal = app(JadwalService::class);
    $jadwal->saveSetting(['shifts' => ['M' => ['n' => 'MIDDLE', 'm' => '11:00', 's' => '21:00', 'libur' => 0, 'aktif' => 1,
        'divisi' => ['bar', 'floor']]], 'heads' => ['bar' => ['u-arif']]], 'Uji');
    $jadwal->saveCells([
        ['u' => $uid, 'd' => '2026-12-01', 't' => 'M', 'm' => '11:00', 's' => '21:00'],
        ['u' => $uid, 'd' => '2026-12-15', 't' => 'M', 'm' => '11:00', 's' => '21:00'],
    ], [], 'Uji', ['id' => 'u-rizkiarfan', 'name' => 'HR Uji', 'adminModules' => ['*']]);
    $file = talentaImporFixture($user['name']);
    talentaImporAddDayCell($file, 'R4', 'M'."\n".'11:00 - 21:00');
    try {
        $head = ['id' => 'u-arif', 'name' => 'Kepala Bar'];
        $scope = app(HrisLingkup::class);
        expect($scope->headDivisi($head))->toContain('bar');
        $service = app(HrisTalentaImporService::class);
        $preview = $service->preview($file, $head, $scope);
        $mapped = $service->pemetaan($preview['id'], $head, ['shift' => ['M' => 'M']], $scope);
        $option = collect($mapped['opsi']['karyawan'])->first(fn ($item) => $item['id'] === $uid);
        expect($mapped['rows'][0]['cells'])->toBe([])
            ->and($mapped['rows'][0]['sumber_sel'][0]['tanggal'])->toBe('2026-12-01')
            ->and($mapped['rows'][0]['sumber_sel'][0]['status'])->toBe('TIDAK_BERUBAH')
            ->and($option['allowed_dates'])->toContain(['tanggal' => '2026-12-01', 'divisi' => 'bar'])
            ->and($option['allowed_dates'])->not->toContain(['tanggal' => '2026-12-15', 'divisi' => 'floor']);
        $roster = app(HrisRosterService::class)->bulan('2026-12', 'bar');
        $member = collect($roster['kru'])->first(fn ($item) => $item['user_id'] === $uid);
        $memberCells = array_values(array_filter($roster['sel'], fn ($cell) => $cell['u'] === $uid));
        expect($member['allowed_dates'])->toContain('2026-12-01')->not->toContain('2026-12-15')
            ->and($memberCells)->toHaveCount(1)->and($memberCells[0]['d'])->toBe('2026-12-01');
        $visible = $this->getJson('/api/v1/hris/roster?bulan=2026-12&divisi=bar', ['Authorization' => 'Bearer '.hrisToken('u-arif')])
            ->assertOk()->json('data.kru');
        expect(collect($visible)->firstWhere('user_id', $uid)['allowed_dates'])->toContain('2026-12-01')->not->toContain('2026-12-15');
        $outsideTransfer = [];
        for ($day = 10; $day <= 16; $day++) {
            $outsideTransfer[] = ['u' => $uid, 'd' => sprintf('2026-12-%02d', $day), 't' => 'M', 'm' => '11:00', 's' => '21:00'];
        }
        $jadwal->saveCells($outsideTransfer, [], 'Uji', ['id' => 'u-rizkiarfan', 'name' => 'HR Uji', 'adminModules' => ['*']]);
        expect(app(HrisRosterService::class)->peringatanBulan('2026-12', 'bar'))->toBe([]);
        $wrongDay = hrisError(fn () => app(HrisRosterService::class)->simpan(['floor'], [[
            'u' => $uid, 'd' => '2026-12-01', 't' => 'M', 'm' => '11:00', 's' => '21:00',
        ]], [], 'Kepala Bar', 'u-arif'));
        expect($wrongDay->errorCode)->toBe('forbidden');
    } finally {
        unlink($file);
    }
});

it('blocks approved leave, locked periods, and past dates, with explicit exclusion clearing each blocker', function () {
    hrisMakeHr('u-rizkiarfan');
    $actor = ['id' => 'u-rizkiarfan', 'name' => 'HR Uji'];
    $scope = app(HrisLingkup::class);
    $service = app(HrisTalentaImporService::class);
    foreach ([
        ['u-yuzaalfarel', '2026-12-01', 'ADA_PENGAJUAN_IZIN'],
        ['u-mella', '2026-12-02', 'PERIODE_TERKUNCI'],
        ['u-andry', '2026-11-01', 'TANGGAL_LAMPAU'],
    ] as $index => [$uid, $date, $expectedIssue]) {
        $user = officeUser($uid);
        $division = HrisDivisi::query()->create(['id' => (string) Str::ulid(), 'kode' => 'talenta-guard-'.$index,
            'nama' => 'Guard '.$index, 'jenis' => 'shift', 'aktif' => true]);
        $employee = HrisKaryawan::query()->create(['id' => (string) Str::ulid(), 'user_id' => $uid, 'divisi_id' => $division->id,
            'status_kerja' => 'TETAP', 'tanggal_gabung' => '2025-01-01']);
        HrisKaryawanRiwayat::query()->create(['karyawan_id' => $employee->id, 'kolom' => 'divisi', 'nilai_lama' => null,
            'nilai_baru' => $division->id, 'berlaku_dari' => '2025-01-01', 'dibuat_oleh' => 'Uji']);
        if ($expectedIssue === 'ADA_PENGAJUAN_IZIN') {
            HrisPengajuan::query()->create(['user_id' => $uid, 'jenis' => 'CUTI', 'tgl_mulai' => $date, 'tgl_selesai' => $date,
                'hari' => 1, 'alasan' => 'Uji impor', 'status' => 'DISETUJUI']);
        }
        if ($expectedIssue === 'PERIODE_TERKUNCI') {
            HrisPeriode::query()->create(['bulan' => substr($date, 0, 7), 'status' => 'TERKUNCI']);
        }
        app(JadwalService::class)->saveSetting(['shifts' => ['M' => ['n' => 'MIDDLE', 'm' => '11:00', 's' => '21:00', 'libur' => 0, 'aktif' => 1]]], 'Uji');
        $file = talentaImporFixture($user['name'], 'talenta-guard-'.$index, $date);
        try {
            $preview = $service->preview($file, $actor, $scope);
            $blocked = $service->pemetaan($preview['id'], $actor, ['shift' => ['M' => 'M']], $scope);
            expect($blocked['isu'][0]['kode'])->toBe($expectedIssue);
            $excluded = $service->pemetaan($preview['id'], $actor, ['pilihan' => ['talenta-guard-'.$index.'|'.$date => 'EXCLUDE']], $scope);
            expect($excluded['jumlah_isu'])->toBe(0)->and($excluded['sel'])->toBe(0);
        } finally {
            unlink($file);
        }
    }
});

it('rejects a shared employee mapping inserted after the preview snapshot', function () {
    $uid = 'u-yuzaalfarel';
    hrisMakeHr('u-rizkiarfan');
    $user = officeUser($uid);
    $division = HrisDivisi::query()->create(['id' => (string) Str::ulid(), 'kode' => 'talenta-map-race', 'nama' => 'Map Race', 'jenis' => 'shift', 'aktif' => true]);
    $employee = HrisKaryawan::query()->create(['id' => (string) Str::ulid(), 'user_id' => $uid, 'divisi_id' => $division->id,
        'status_kerja' => 'TETAP', 'tanggal_gabung' => '2025-01-01']);
    HrisKaryawanRiwayat::query()->create(['karyawan_id' => $employee->id, 'kolom' => 'divisi', 'nilai_lama' => null,
        'nilai_baru' => $division->id, 'berlaku_dari' => '2025-01-01', 'dibuat_oleh' => 'Uji']);
    app(JadwalService::class)->saveSetting(['shifts' => ['M' => ['n' => 'MIDDLE', 'm' => '11:00', 's' => '21:00', 'libur' => 0, 'aktif' => 1]]], 'Uji');
    $file = talentaImporFixture($user['name'], 'talenta-new-map-race');
    try {
        $actor = ['id' => 'u-rizkiarfan', 'name' => 'HR Uji'];
        $service = app(HrisTalentaImporService::class);
        $preview = $service->preview($file, $actor, app(HrisLingkup::class));
        $mapped = $service->pemetaan($preview['id'], $actor, ['shift' => ['M' => 'M']], app(HrisLingkup::class));
        DB::connection('core')->table('hris_roster_impor_pemetaan')->insert(['id' => strtolower((string) Str::ulid()), 'jenis' => 'KARYAWAN',
            'kunci_sumber' => 'talenta-new-map-race', 'nilai_target' => $uid, 'version' => 1, 'aktor_user_id' => 'u-rizkiarfan',
            'created_at' => now(), 'updated_at' => now()]);
        $error = hrisError(fn () => $service->commit($preview['id'], $mapped['token'], $preview['id'], $actor, app(HrisLingkup::class)));
        expect($error->errorCode)->toBe('preview_kedaluwarsa')
            ->and(app(JadwalService::class)->readCell($uid, '2026-12-01'))->toBeNull();
    } finally {
        unlink($file);
    }
});

it('blocks an existing attendance punch until its source date is explicitly excluded', function () {
    $uid = 'u-yuzaalfarel';
    hrisMakeHr('u-rizkiarfan');
    $user = officeUser($uid);
    $division = HrisDivisi::query()->create(['id' => (string) Str::ulid(), 'kode' => 'talenta-absen-guard', 'nama' => 'Absen Guard', 'jenis' => 'shift', 'aktif' => true]);
    $employee = HrisKaryawan::query()->create(['id' => (string) Str::ulid(), 'user_id' => $uid, 'divisi_id' => $division->id,
        'status_kerja' => 'TETAP', 'tanggal_gabung' => '2025-01-01']);
    HrisKaryawanRiwayat::query()->create(['karyawan_id' => $employee->id, 'kolom' => 'divisi', 'nilai_lama' => null,
        'nilai_baru' => $division->id, 'berlaku_dari' => '2025-01-01', 'dibuat_oleh' => 'Uji']);
    HrisKetukan::query()->create(['user_id' => $uid, 'tanggal_kerja' => '2026-12-01', 'arah' => 'MASUK', 'blok' => 1,
        'status' => 'VALID', 'waktu' => 1796119200000, 'shift_mulai' => '11:00']);
    app(JadwalService::class)->saveSetting(['shifts' => ['M' => ['n' => 'MIDDLE', 'm' => '11:00', 's' => '21:00', 'libur' => 0, 'aktif' => 1]]], 'Uji');
    $file = talentaImporFixture($user['name']);
    try {
        $actor = ['id' => 'u-rizkiarfan', 'name' => 'HR Uji'];
        $service = app(HrisTalentaImporService::class);
        $preview = $service->preview($file, $actor, app(HrisLingkup::class));
        $blocked = $service->pemetaan($preview['id'], $actor, ['shift' => ['M' => 'M']], app(HrisLingkup::class));
        expect($blocked['jumlah_isu'])->toBe(1)->and($blocked['isu'][0]['kode'])->toBe('SUDAH_ABSEN');
        $excluded = $service->pemetaan($preview['id'], $actor, ['pilihan' => ['talenta-preview-test|2026-12-01' => 'EXCLUDE']], app(HrisLingkup::class));
        expect($excluded['jumlah_isu'])->toBe(0)->and($excluded['rows'][0]['sumber_sel'][0]['status'])->toBe('DIKECUALIKAN');
    } finally {
        unlink($file);
    }
});

it('shows a conflicting Talenta id and employee name as a resolvable mapping issue', function () {
    $targetId = 'u-yuzaalfarel';
    hrisMakeHr('u-rizkiarfan');
    $target = officeUser($targetId);
    $nameOwner = officeUser('u-mella');
    app(AccountRepository::class)->updateUser($targetId, ['talenta_id' => 'talenta-conflict-test']);
    $division = HrisDivisi::query()->create(['id' => (string) Str::ulid(), 'kode' => 'talenta-conflict-div', 'nama' => 'Conflict Div', 'jenis' => 'shift', 'aktif' => true]);
    $employee = HrisKaryawan::query()->create(['id' => (string) Str::ulid(), 'user_id' => $targetId, 'divisi_id' => $division->id,
        'status_kerja' => 'TETAP', 'tanggal_gabung' => '2025-01-01']);
    HrisKaryawanRiwayat::query()->create(['karyawan_id' => $employee->id, 'kolom' => 'divisi', 'nilai_lama' => null,
        'nilai_baru' => $division->id, 'berlaku_dari' => '2025-01-01', 'dibuat_oleh' => 'Uji']);
    app(JadwalService::class)->saveSetting(['shifts' => ['M' => ['n' => 'MIDDLE', 'm' => '11:00', 's' => '21:00', 'libur' => 0, 'aktif' => 1]]], 'Uji');
    $file = talentaImporFixture($nameOwner['name'], 'talenta-conflict-test');
    try {
        $actor = ['id' => 'u-rizkiarfan', 'name' => 'HR Uji'];
        $service = app(HrisTalentaImporService::class);
        $preview = $service->preview($file, $actor, app(HrisLingkup::class));
        expect($preview['rows'][0]['user_id'])->toBeNull()->and($preview['isu'][0]['kode'])->toBe('IDENTITAS_BERTENTANGAN');
        $mapped = $service->pemetaan($preview['id'], $actor, ['karyawan' => ['talenta-conflict-test' => $targetId], 'shift' => ['M' => 'M']], app(HrisLingkup::class));
        expect($mapped['jumlah_isu'])->toBe(0)->and($mapped['rows'][0]['user_id'])->toBe($targetId);
    } finally {
        unlink($file);
    }
});

it('loads historical membership for 49 Users and 31 dates with a fixed query count', function () {
    $division = HrisDivisi::query()->create(['id' => (string) Str::ulid(), 'kode' => 'talenta-volume-bar', 'nama' => 'Bar Volume', 'jenis' => 'shift', 'aktif' => true]);
    $ids = [];
    for ($i = 0; $i < 49; $i++) {
        $uid = 'u-talentavol-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        $ids[] = $uid;
        $employee = HrisKaryawan::query()->create(['id' => (string) Str::ulid(), 'user_id' => $uid, 'divisi_id' => $division->id,
            'status_kerja' => 'TETAP', 'tanggal_gabung' => '2025-01-01']);
        HrisKaryawanRiwayat::query()->create(['karyawan_id' => $employee->id, 'kolom' => 'divisi', 'nilai_lama' => null,
            'nilai_baru' => $division->id, 'berlaku_dari' => '2025-01-01', 'dibuat_oleh' => 'Uji']);
    }
    $dates = [];
    for ($i = 1; $i <= 31; $i++) {
        $dates[] = sprintf('2026-12-%02d', $i);
    }

    DB::connection('core')->flushQueryLog();
    DB::connection('core')->enableQueryLog();
    $resolved = app(HrisPenempatanTanggal::class)->rentang($ids, $dates);
    $queries = count(DB::connection('core')->getQueryLog());
    DB::connection('core')->disableQueryLog();

    expect($resolved)->toHaveCount(49)
        ->and($resolved[$ids[0]])->toHaveCount(31)
        ->and($resolved[$ids[0]]['2026-12-31'])->toMatchArray(['divisi' => 'talenta-volume-bar', 'riwayat_lengkap' => true])
        ->and($queries)->toBeLessThanOrEqual(4);
});
