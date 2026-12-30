<?php

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/../Dw/helpers.php';

use App\Modules\Account\Services\AccountService;
use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Services\HrisUpahHarianService;
use App\Support\Modules;

function setupDwTestSetting(array|stdClass $overrides = []): void
{
    if ($overrides instanceof stdClass) {
        $st = $overrides;
    } else {
        $st = new stdClass;
        if (! array_key_exists('tarif', $overrides)) {
            $st->tarif = (object) [
                'Waiter/Waitress' => 100000,
                'Cook Helper' => 120000,
            ];
        } elseif ($overrides['tarif'] !== null) {
            $st->tarif = is_array($overrides['tarif']) ? (object) $overrides['tarif'] : $overrides['tarif'];
        }

        if (! array_key_exists('jamDasar', $overrides)) {
            $st->jamDasar = 6;
        } elseif ($overrides['jamDasar'] !== null) {
            $st->jamDasar = $overrides['jamDasar'];
        }

        if (! array_key_exists('tambahanPanjang', $overrides)) {
            $st->tambahanPanjang = 20000;
        } elseif ($overrides['tambahanPanjang'] !== null) {
            $st->tambahanPanjang = $overrides['tambahanPanjang'];
        }

        if (! array_key_exists('hr', $overrides)) {
            $st->hr = ['u-rizkiarfan'];
        } elseif ($overrides['hr'] !== null) {
            $st->hr = $overrides['hr'];
        }

        if (! array_key_exists('bayarLunas', $overrides)) {
            $st->bayarLunas = (object) [];
        } elseif ($overrides['bayarLunas'] !== null) {
            $st->bayarLunas = is_array($overrides['bayarLunas']) ? (object) $overrides['bayarLunas'] : $overrides['bayarLunas'];
        }
    }

    $kid = DwService::onCore() ? 'legacy_id' : 'id';
    Modules::db('dw')->update("UPDATE dw_setting SET `data` = ? WHERE `$kid` = '1'", [
        json_encode($st),
    ]);
}

it('calculates durasiJam correctly with overnight support', function () {
    expect(HrisUpahHarianService::durasiJam('10:00', '16:00'))->toBe(6.0)
        ->and(HrisUpahHarianService::durasiJam('17:00', '01:00'))->toBe(8.0)
        ->and(HrisUpahHarianService::durasiJam('17:00', '23:45'))->toBe(6.8);
});

it('normalizes kunciBayar correctly', function () {
    $p1 = ['bayar_jenis' => 'BANK', 'bayar_nomor' => '1234 5678-90'];
    $p2 = ['bayar_jenis' => 'GOPAY', 'bayar_nomor' => '0812-3456-7890'];
    $p3 = ['bayar_jenis' => 'BANK', 'bayar_nomor' => ''];

    expect(HrisUpahHarianService::kunciBayar($p1, 'dw1'))->toBe('BANK|1234567890')
        ->and(HrisUpahHarianService::kunciBayar($p2, 'dw2'))->toBe('GOPAY|081234567890')
        ->and(HrisUpahHarianService::kunciBayar($p3, 'dw3'))->toBe('KOSONG|dw3')
        ->and(HrisUpahHarianService::kunciBayar(null, 'dw4'))->toBe('KOSONG|dw4');
});

it('neutralises formula injection in csvEscape', function () {
    expect(HrisUpahHarianService::csvEscape('=SUM(A1:A10)'))->toBe("'=SUM(A1:A10)")
        ->and(HrisUpahHarianService::csvEscape('+62812345'))->toBe("'+62812345")
        ->and(HrisUpahHarianService::csvEscape('-1234'))->toBe("'-1234")
        ->and(HrisUpahHarianService::csvEscape('@admin'))->toBe("'@admin")
        ->and(HrisUpahHarianService::csvEscape('Budi, Santoso'))->toBe('"Budi, Santoso"')
        ->and(HrisUpahHarianService::csvEscape('Normal Name'))->toBe('Normal Name');
});

it('rejects non-Monday dates with 422', function () {
    hrisMakeHr('u-admin');
    $token = hrisToken('u-admin');

    // 2026-11-10 is Tuesday
    $this->withToken($token)
        ->getJson('/api/v1/hris/upah-harian/2026-11-10')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonPath('error.message', 'Minggu harus diawali hari Senin (YYYY-MM-DD).');
});

it('rejects non-HR with 403', function () {
    // Crew user without HR and without DW-HRD
    $token = hrisToken('u-yuzaalfarel');
    setupDwTestSetting(['hr' => ['u-rizkiarfan']]);

    $this->withToken($token)
        ->getJson('/api/v1/hris/upah-harian/2026-11-09')
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'forbidden')
        ->assertJsonPath('error.message', 'Upah harian hanya untuk HR.');
});

it('calculates weekly pay with overnight shift, bonus, alfa, unconfirmed, merged destinations, and empty numbers', function () {
    setupDwTestSetting([
        'tarif' => [
            'Waiter/Waitress' => 100000,
            'Cook Helper' => 120000,
        ],
        'jamDasar' => 6,
        'tambahanPanjang' => 20000,
        'hr' => ['u-rizkiarfan'],
    ]);

    // Seed workers
    // DW1: Budi, account "1234 5678 90"
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_pekerja (id,nama,no_hp,gender,area,bank,bayar_jenis,bayar_bank,bayar_nomor,bayar_nama,divisi,posisi,status,dibuat_at) VALUES ('DWu1','Budi','0811111111','L','Sleman','BCA','BANK','BCA','1234 5678 90','Budi','FNB','Waiter/Waitress','AKTIF',1700000000000)"));
    // DW2: Siti, same account as DW1 with hyphens "1234-5678-90"
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_pekerja (id,nama,no_hp,gender,area,bank,bayar_jenis,bayar_bank,bayar_nomor,bayar_nama,divisi,posisi,status,dibuat_at) VALUES ('DWu2','Siti','0822222222','P','Sleman','BCA','BANK','BCA','1234-5678-90','Budi','FNB','Cook Helper','AKTIF',1700000000000)"));
    // DW3: Joko, no account number (stands alone as KOSONG|DWu3)
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_pekerja (id,nama,no_hp,gender,area,bank,bayar_jenis,bayar_bank,bayar_nomor,bayar_nama,divisi,posisi,status,dibuat_at) VALUES ('DWu3','Joko','0833333333','L','Sleman','','BANK','','','','Kitchen','Cook Helper','AKTIF',1700000000000)"));
    // DW4: Agus, position without tarif (Barista)
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_pekerja (id,nama,no_hp,gender,area,bank,bayar_jenis,bayar_bank,bayar_nomor,bayar_nama,divisi,posisi,status,dibuat_at) VALUES ('DWu4','Agus','0844444444','L','Sleman','BCA','BANK','BCA','9876543210','Agus','Bar','Barista','AKTIF',1700000000000)"));
    // DW5: Rahmat, only ALFA shift
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_pekerja (id,nama,no_hp,gender,area,bank,bayar_jenis,bayar_bank,bayar_nomor,bayar_nama,divisi,posisi,status,dibuat_at) VALUES ('DWu5','Rahmat','0855555555','L','Sleman','BCA','BANK','BCA','5555666677','Rahmat','FNB','Waiter/Waitress','AKTIF',1700000000000)"));

    // Seed shifts for week 2026-11-09 .. 2026-11-15:
    // DW1 shift 1: 17:00-01:00 (8h -> 100k + 20k bonus = 120k, HADIR)
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_ajuan (id,dw_id,tgl,jam_mulai,jam_selesai,divisi,posisi,status,hadir,dibuat_at,dibuat_oleh) VALUES ('AJu1','DWu1','2026-11-09','17:00','01:00','FNB','Waiter/Waitress','DISETUJUI','HADIR',1700000000000,'test')"));
    // DW2 shift 1: 10:00-16:00 (6h -> 120k + 0 bonus = 120k, unconfirmed/empty hadir)
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_ajuan (id,dw_id,tgl,jam_mulai,jam_selesai,divisi,posisi,status,hadir,dibuat_at,dibuat_oleh) VALUES ('AJu2','DWu2','2026-11-10','10:00','16:00','FNB','Cook Helper','DISETUJUI','',1700000000000,'test')"));
    // DW3 shift 1: 10:00-16:00 (6h -> 120k, HADIR)
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_ajuan (id,dw_id,tgl,jam_mulai,jam_selesai,divisi,posisi,status,hadir,dibuat_at,dibuat_oleh) VALUES ('AJu3','DWu3','2026-11-11','10:00','16:00','Kitchen','Cook Helper','DISETUJUI','HADIR',1700000000000,'test')"));
    // DW4 shift 1: 10:00-16:00 (6h -> tarif missing Barista = 0, HADIR)
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_ajuan (id,dw_id,tgl,jam_mulai,jam_selesai,divisi,posisi,status,hadir,dibuat_at,dibuat_oleh) VALUES ('AJu4','DWu4','2026-11-12','10:00','16:00','Bar','Barista','DISETUJUI','HADIR',1700000000000,'test')"));
    // DW5 shift 1: 17:00-01:00 (ALFA -> 0 upah, not paid)
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_ajuan (id,dw_id,tgl,jam_mulai,jam_selesai,divisi,posisi,status,hadir,dibuat_at,dibuat_oleh) VALUES ('AJu5','DWu5','2026-11-13','17:00','01:00','FNB','Waiter/Waitress','DISETUJUI','ALFA',1700000000000,'test')"));

    // DW-HRD login
    app(AccountService::class)->setModuleAccessCore('test', 'u-rizkiarfan', 'hris', true);
    $token = loginAs(officeUser('u-rizkiarfan'));

    $r = $this->withToken($token)
        ->getJson('/api/v1/hris/upah-harian/2026-11-09')
        ->assertOk()
        ->json();

    $data = $r['data'];
    expect($data['senin'])->toBe('2026-11-09')
        ->and($data['sampai'])->toBe('2026-11-15')
        ->and($data['boleh_tandai'])->toBeTrue()
        ->and($data['jam_dasar'])->toBe(6)
        ->and($data['tambahan_panjang'])->toBe(20000)
        ->and($data['tarif_kosong'])->toBe(['Barista']);

    // Summary assertions
    $ringkasan = $data['ringkasan'];
    // Total workers with shifts in the week = 5
    expect($ringkasan['orang'])->toBe(5)
        // Destinations with total > 0: DW1+DW2 (240k), DW3 (120k) => 2 (DW4 is 0k, DW5 is 0k)
        ->and($ringkasan['transfer'])->toBe(2)
        // Paid shifts: DW1(1) + DW2(1) + DW3(1) + DW4(1) = 4 paid shifts
        ->and($ringkasan['shift'])->toBe(4)
        // Total money: DW1(120k) + DW2(120k) + DW3(120k) + DW4(0) = 360,000
        ->and($ringkasan['total'])->toBe(360000)
        ->and($ringkasan['sudah_transfer'])->toBe(0)
        ->and($ringkasan['sisa'])->toBe(360000)
        ->and($ringkasan['alfa'])->toBe(1)
        ->and($ringkasan['belum_dikonfirmasi'])->toBe(1);

    // Verify destination merge for DW1 + DW2
    $merged = collect($data['tujuan'])->firstWhere('kunci', 'BANK|1234567890');
    expect($merged)->not->toBeNull()
        ->and($merged['total'])->toBe(240000)
        ->and($merged['shift'])->toBe(2)
        ->and($merged['lengkap'])->toBeTrue()
        ->and($merged['orang'])->toHaveCount(2);

    // Verify stand-alone KOSONG key for DW3
    $kosong = collect($data['tujuan'])->firstWhere('kunci', 'KOSONG|DWu3');
    expect($kosong)->not->toBeNull()
        ->and($kosong['total'])->toBe(120000)
        ->and($kosong['lengkap'])->toBeFalse()
        ->and($kosong['orang'])->toHaveCount(1);

    // Verify zero total destinations appear at the end
    $zeroDest = collect($data['tujuan'])->where('total', 0);
    expect($zeroDest)->toHaveCount(2);

    // One page at a time: the summary still covers the whole week.
    $hal = $this->withToken($token)->getJson('/api/v1/hris/upah-harian/2026-11-09?per_page=3&page=2')->assertOk()->json();
    expect($hal['data']['tujuan'])->toHaveCount(count($data['tujuan']) - 3)
        ->and($hal['data']['ringkasan'])->toBe($ringkasan)
        ->and($hal['meta']['total'])->toBe(count($data['tujuan']))
        ->and($hal['meta']['semua'])->toBe(count($data['tujuan']));
    $this->withToken($token)->getJson('/api/v1/hris/upah-harian/2026-11-09?per_page=101')->assertStatus(422);
});

it('rejects tick from HR who is not DW-HRD with 403', function () {
    setupDwTestSetting([
        'tarif' => ['Waiter/Waitress' => 100000],
        'hr' => ['u-rizkiarfan'],
    ]);

    Modules::db('dw')->insert(dwSql("INSERT INTO dw_pekerja (id,nama,no_hp,gender,area,bank,bayar_jenis,bayar_bank,bayar_nomor,bayar_nama,divisi,posisi,status,dibuat_at) VALUES ('DWt0','Budi','0811111111','L','Sleman','BCA','BANK','BCA','123456','Budi','FNB','Waiter/Waitress','AKTIF',1700000000000)"));
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_ajuan (id,dw_id,tgl,jam_mulai,jam_selesai,divisi,posisi,status,hadir,dibuat_at,dibuat_oleh) VALUES ('AJt0','DWt0','2026-11-09','10:00','16:00','FNB','Waiter/Waitress','DISETUJUI','HADIR',1700000000000,'test')"));

    hrisMakeHr('u-yuzaalfarel');
    $hrToken = hrisToken('u-yuzaalfarel');

    $this->withToken($hrToken)
        ->postJson('/api/v1/hris/upah-harian/2026-11-09/tandai', [
            'kunci' => 'BANK|123456',
            'nyala' => true,
        ])
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'forbidden')
        ->assertJsonPath('error.message', 'Menandai transfer hanya bisa dilakukan HRD Panel DW.');
});

it('allows DW-HRD to tick and untick transfer, and validates unknown kunci', function () {
    setupDwTestSetting([
        'tarif' => ['Waiter/Waitress' => 100000],
        'hr' => ['u-rizkiarfan'],
    ]);

    Modules::db('dw')->insert(dwSql("INSERT INTO dw_pekerja (id,nama,no_hp,gender,area,bank,bayar_jenis,bayar_bank,bayar_nomor,bayar_nama,divisi,posisi,status,dibuat_at) VALUES ('DWt1','Budi','0811111111','L','Sleman','BCA','BANK','BCA','123456','Budi','FNB','Waiter/Waitress','AKTIF',1700000000000)"));
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_ajuan (id,dw_id,tgl,jam_mulai,jam_selesai,divisi,posisi,status,hadir,dibuat_at,dibuat_oleh) VALUES ('AJt1','DWt1','2026-11-09','10:00','16:00','FNB','Waiter/Waitress','DISETUJUI','HADIR',1700000000000,'test')"));

    app(AccountService::class)->setModuleAccessCore('test', 'u-rizkiarfan', 'hris', true);
    $hrdToken = loginAs(officeUser('u-rizkiarfan'));

    // Unknown kunci gives 422
    $this->withToken($hrdToken)
        ->postJson('/api/v1/hris/upah-harian/2026-11-09/tandai', [
            'kunci' => 'BANK|999999999',
            'nyala' => true,
        ])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonPath('error.message', 'Tujuan transfer tidak ada di minggu ini.');

    // Valid tick
    $tickRes = $this->withToken($hrdToken)
        ->postJson('/api/v1/hris/upah-harian/2026-11-09/tandai', [
            'kunci' => 'BANK|123456',
            'nyala' => true,
        ])
        ->assertOk()
        ->json();

    expect($tickRes['data']['kunci'])->toBe('BANK|123456')
        ->and($tickRes['data']['nyala'])->toBeTrue()
        ->and($tickRes['data']['lunas'])->not->toBeNull()
        ->and($tickRes['data']['lunas'])->toHaveKeys(['at', 'oleh']);

    // GET now shows lunas and updated summary
    $getRes = $this->withToken($hrdToken)
        ->getJson('/api/v1/hris/upah-harian/2026-11-09')
        ->assertOk()
        ->json();

    expect($getRes['data']['ringkasan']['sudah_transfer'])->toBe(1)
        ->and($getRes['data']['ringkasan']['sisa'])->toBe(0)
        ->and($getRes['data']['tujuan'][0]['lunas'])->not->toBeNull();

    // Untick
    $untickRes = $this->withToken($hrdToken)
        ->postJson('/api/v1/hris/upah-harian/2026-11-09/tandai', [
            'kunci' => 'BANK|123456',
            'nyala' => false,
        ])
        ->assertOk()
        ->json();

    expect($untickRes['data']['nyala'])->toBeFalse()
        ->and($untickRes['data']['lunas'])->toBeNull();

    $getRes2 = $this->withToken($hrdToken)
        ->getJson('/api/v1/hris/upah-harian/2026-11-09')
        ->assertOk()
        ->json();

    expect($getRes2['data']['ringkasan']['sudah_transfer'])->toBe(0)
        ->and($getRes2['data']['ringkasan']['sisa'])->toBe(100000)
        ->and($getRes2['data']['tujuan'][0]['lunas'])->toBeNull();
});

it('exports CSV with BOM, header row, and formula injection guard', function () {
    setupDwTestSetting([
        'tarif' => ['Waiter/Waitress' => 100000],
        'hr' => ['u-rizkiarfan'],
    ]);

    // Name with potential formula injection
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_pekerja (id,nama,no_hp,gender,area,bank,bayar_jenis,bayar_bank,bayar_nomor,bayar_nama,divisi,posisi,status,dibuat_at) VALUES ('DWcsv1','=CMD(\'calc\')','+62812345678','L','Sleman','BCA','BANK','BCA','123456','=CMD(\'calc\')','FNB','Waiter/Waitress','AKTIF',1700000000000)"));
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_ajuan (id,dw_id,tgl,jam_mulai,jam_selesai,divisi,posisi,status,hadir,dibuat_at,dibuat_oleh) VALUES ('AJcsv1','DWcsv1','2026-11-09','10:00','16:00','FNB','Waiter/Waitress','DISETUJUI','HADIR',1700000000000,'test')"));

    app(AccountService::class)->setModuleAccessCore('test', 'u-rizkiarfan', 'hris', true);
    $token = loginAs(officeUser('u-rizkiarfan'));

    $res = $this->withToken($token)
        ->get('/api/v1/hris/upah-harian/2026-11-09/export')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertHeader('Content-Disposition', 'attachment; filename="upah-harian-2026-11-09.csv"');

    $content = $res->getContent();

    // Check UTF-8 BOM
    expect(str_starts_with($content, "\xEF\xBB\xBF"))->toBeTrue();

    // Check Header row
    $lines = explode("\n", substr($content, 3));
    expect($lines[0])->toBe('No,Jenis,Bank,Nomor,Atas nama,Untuk,Shift,Jumlah,Status');

    // Check formula neutralization in data row
    // '=CMD('calc') gets a leading single quote '=CMD('calc')
    expect($lines[1])->toContain("'=CMD('calc')")
        ->and($lines[1])->toContain('Sudah ditransfer' === false ? 'Sudah ditransfer' : 'Belum');
});

it('handles DW setting with no tarif, jamDasar or tambahanPanjang keys', function () {
    $st = new stdClass;
    $st->hr = ['u-rizkiarfan'];
    setupDwTestSetting($st);

    Modules::db('dw')->insert(dwSql("INSERT INTO dw_pekerja (id,nama,no_hp,gender,area,bank,bayar_jenis,bayar_bank,bayar_nomor,bayar_nama,divisi,posisi,status,dibuat_at) VALUES ('DWk1','Budi','0811111111','L','Sleman','BCA','BANK','BCA','123456','Budi','FNB','Cook Helper','AKTIF',1700000000000)"));
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_ajuan (id,dw_id,tgl,jam_mulai,jam_selesai,divisi,posisi,status,hadir,dibuat_at,dibuat_oleh) VALUES ('AJk1','DWk1','2026-11-09','10:00','18:00','FNB','Cook Helper','DISETUJUI','HADIR',1700000000000,'test')"));

    app(AccountService::class)->setModuleAccessCore('test', 'u-rizkiarfan', 'hris', true);
    $token = loginAs(officeUser('u-rizkiarfan'));

    $res = $this->withToken($token)
        ->getJson('/api/v1/hris/upah-harian/2026-11-09')
        ->assertStatus(200)
        ->json();

    $data = $res['data'];
    expect($data['tarif_kosong'])->toContain('Cook Helper')
        ->and($data['tambahan_panjang'])->toBe(20000)
        ->and($data['tujuan'][0]['orang'][0]['rincian'][0]['upah'])->toBe(20000);
});

it('normalizes empty string tambahanPanjang to 0', function () {
    setupDwTestSetting([
        'tarif' => ['Waiter/Waitress' => 100000],
        'jamDasar' => 6,
        'tambahanPanjang' => '',
        'hr' => ['u-rizkiarfan'],
    ]);

    Modules::db('dw')->insert(dwSql("INSERT INTO dw_pekerja (id,nama,no_hp,gender,area,bank,bayar_jenis,bayar_bank,bayar_nomor,bayar_nama,divisi,posisi,status,dibuat_at) VALUES ('DWk2','Siti','0822222222','P','Sleman','BCA','BANK','BCA','654321','Siti','FNB','Waiter/Waitress','AKTIF',1700000000000)"));
    Modules::db('dw')->insert(dwSql("INSERT INTO dw_ajuan (id,dw_id,tgl,jam_mulai,jam_selesai,divisi,posisi,status,hadir,dibuat_at,dibuat_oleh) VALUES ('AJk2','DWk2','2026-11-09','17:00','01:00','FNB','Waiter/Waitress','DISETUJUI','HADIR',1700000000000,'test')"));

    app(AccountService::class)->setModuleAccessCore('test', 'u-rizkiarfan', 'hris', true);
    $token = loginAs(officeUser('u-rizkiarfan'));

    $res = $this->withToken($token)
        ->getJson('/api/v1/hris/upah-harian/2026-11-09')
        ->assertStatus(200)
        ->json();

    $data = $res['data'];
    expect($data['tambahan_panjang'])->toBe(0)
        ->and($data['tujuan'][0]['orang'][0]['rincian'][0]['tambahan'])->toBe(0);
});

it('groups other wallets by their name as well as the number', function () {
    $a = ['bayar_jenis' => 'LAINNYA', 'bayar_bank' => 'LinkAja', 'bayar_nomor' => '0812'];
    $b = ['bayar_jenis' => 'LAINNYA', 'bayar_bank' => 'Flip', 'bayar_nomor' => '0812'];

    expect(HrisUpahHarianService::kunciBayar($a, 'dw1'))->toBe('LAINNYA:linkaja|0812')
        ->and(HrisUpahHarianService::kunciBayar($b, 'dw2'))->toBe('LAINNYA:flip|0812')
        ->and(HrisUpahHarianService::kunciBayar(['bayar_jenis' => 'ShopeePay', 'bayar_nomor' => '0812'], 'dw3'))->toBe('SHOPEEPAY|0812');
});
