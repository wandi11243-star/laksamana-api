<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisKandidat;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisWawancara;

/**
 * "Perlu dicek": facts HR should look at before calling someone. Each one says
 * why; none of them changes a score or moves a stage.
 */
final class HrisTandaPelamar
{
    public function __construct(private readonly AccountRepository $users) {}

    /**
     * @param  iterable<HrisLamaran>  $lamaran
     * @return array<string,array<int,array{kode:string,alasan:string}>> by Lamaran id
     */
    public function untuk(iterable $lamaran, int $nowMs): array
    {
        $rows = collect($lamaran);
        if ($rows->isEmpty()) {
            return [];
        }
        $orang = HrisKandidat::query()->whereIn('id', $rows->pluck('kandidat_id')->unique()->all())->get(['id', 'nama', 'hp_hash', 'domisili'])->keyBy('id');
        // One phone number is one person here, however often they were typed in.
        $senomor = HrisKandidat::query()->whereIn('hp_hash', $orang->pluck('hp_hash')->filter()->unique()->all())->get(['id', 'nama', 'hp_hash'])->groupBy('hp_hash');
        $riwayat = HrisLamaran::query()->whereIn('kandidat_id', $senomor->flatten(1)->pluck('id')->merge($orang->keys())->unique()->all())
            ->get(['id', 'kandidat_id', 'konversi'])->groupBy('kandidat_id');
        $wawancara = HrisWawancara::query()->whereIn('lamaran_id', $riwayat->flatten(1)->pluck('id')->all())
            ->where('status', '!=', 'DIBATALKAN')->orderByDesc('mulai_at')->get(['id', 'lamaran_id', 'jenis', 'mulai_at', 'status'])->groupBy('lamaran_id');
        $karyawan = $this->karyawan();

        $out = [];
        foreach ($rows as $l) {
            $k = $orang->get($l->kandidat_id);
            $kembar = $k === null ? collect() : $senomor->get($k->hp_hash, collect());
            $miliknya = $kembar->pluck('id')->push($l->kandidat_id)->unique()->flatMap(fn ($id) => $riwayat->get($id, collect()));
            $tanda = [];

            $domisili = trim((string) (($l->formulir['domisili'] ?? '') ?: $k?->domisili));
            if ($domisili === '' && trim((string) $l->teks_cv) !== '') {
                $domisili = (string) HrisCvPemindai::kontak((string) $l->teks_cv)['domisili'];
            }
            if (HrisWilayah::cek($domisili, HrisSaringCepat::KOTA) === HrisWilayah::BELUM_JELAS) {
                $tanda[] = ['kode' => 'DOMISILI', 'alasan' => $domisili === '' ? 'Domisili belum diisi.' : "Domisili belum jelas kotanya: \"{$domisili}\"."];
            }
            $hari = $l->created_at === null ? 0 : HrisSaringCepat::hari($l->created_at->getTimestampMs(), $nowMs);
            if ($hari > HrisSaringCepat::HARI_LAMA) {
                $tanda[] = ['kode' => 'LAMARAN_LAMA', 'alasan' => "Lamaran sudah {$hari} hari, lebih dari 6 bulan."];
            }
            array_push($tanda, ...self::undangan($l, $miliknya->flatMap(fn ($x) => $wawancara->get($x->id, collect()))));
            $lain = $kembar->where('id', '!=', $l->kandidat_id);
            if ($lain->isNotEmpty() || $l->nomor_sama) {
                $tanda[] = ['kode' => 'HP_DOBEL', 'alasan' => $lain->isEmpty() ? 'Nomor HP ini pernah dipakai data lain.'
                    : 'Nomor HP juga dipakai: '.$lain->pluck('nama')->take(3)->implode(', ').($lain->count() > 3 ? ' dan lainnya' : '').'.'];
            }
            $akun = $k === null ? null : ($karyawan[$k->hp_hash] ?? null);
            if ($akun !== null) {
                $tanda[] = ['kode' => 'KARYAWAN', 'alasan' => "Nomor HP sama dengan karyawan aktif: {$akun}."];
            } elseif ($miliknya->contains(fn ($x) => $x->id !== $l->id && ($x->konversi ?? 'BELUM') !== 'BELUM')) {
                $tanda[] = ['kode' => 'KARYAWAN', 'alasan' => 'Pernah diterima dan didaftarkan lewat lamaran lain.'];
            }
            $out[(string) $l->id] = $tanda;
        }

        return $out;
    }

    /** @return array<int,array{kode:string,alasan:string}> a missed interview, else an earlier one from another application */
    private static function undangan(HrisLamaran $l, iterable $wawancara): array
    {
        $semua = collect($wawancara)->sortByDesc('mulai_at');
        $tgl = fn ($w) => date('d-m-Y', intdiv((int) $w->mulai_at, 1000) + 7 * 3600);
        if ($w = $semua->firstWhere('status', 'TIDAK_DATANG')) {
            return [['kode' => 'TIDAK_HADIR', 'alasan' => 'Pernah tidak hadir saat diundang tanggal '.$tgl($w).'.']];
        }
        // The interview of this same application is its normal course, not a warning, once it is in the pipeline.
        $w = $semua->first(fn ($w) => $w->lamaran_id !== $l->id || $l->tahap === HrisLamaranService::PRASELEKSI);

        return $w === null ? [] : [['kode' => 'PERNAH_DIUNDANG', 'alasan' => 'Pernah diundang tanggal '.$tgl($w).'.']];
    }

    /** @return array<string,string> phone hash => name, active accounts only */
    private function karyawan(): array
    {
        $out = [];
        foreach ($this->users->allUsers() as $u) {
            if ((int) ($u['active'] ?? 0) !== 1 || trim((string) ($u['no_hp'] ?? '')) === '') {
                continue;
            }
            try {
                $out[NomorHp::hash((string) $u['no_hp'])] = (string) $u['name'];
            } catch (HrisError) {
                // A number typed wrong on an account matches nobody.
            }
        }

        return $out;
    }
}
