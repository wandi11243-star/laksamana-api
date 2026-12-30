<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisKandidat;
use App\Modules\Hris\Models\HrisKarirUndangan;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use Illuminate\Support\Facades\DB;

/**
 * HR side of the personal career links (recruitment Phase 4). The raw token
 * exists only in the answer of buat(); the table keeps its SHA-256, so HR
 * cannot read an old link back. Making a link again revokes the waiting one
 * for the same Kandidat and target. Callers have passed the HR gate.
 */
final class HrisKarirUndanganService
{
    public const TUJUAN = ['LAMAR', 'LENGKAPI'];

    public function __construct(private readonly HrisAuditService $audit) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    /** @return array<int,array<string,mixed>> newest first, at most 100 */
    public function daftar(string $kandidatId, string $lamaranId): array
    {
        $q = HrisKarirUndangan::query()->orderByDesc('created_at')->orderByDesc('id')->limit(100);
        if ($kandidatId !== '') {
            $q->where('kandidat_id', $kandidatId);
        }
        if ($lamaranId !== '') {
            // A LENGKAPI link points at the Lamaran; a LAMAR link only ever becomes one once spent.
            $q->where('lamaran_id', $lamaranId);
        }
        $rows = $q->get();
        $posisi = HrisLowongan::query()->whereIn('id', $rows->pluck('lowongan_id')->filter()->unique()->all())
            ->pluck('posisi', 'id')->all();

        return $rows->map(fn (HrisKarirUndangan $u) => $this->bentuk($u, $posisi[$u->lowongan_id] ?? null))->all();
    }

    public function bentuk(HrisKarirUndangan $u, ?string $posisi = null): array
    {
        if ($posisi === null && $u->lowongan_id !== null) {
            $posisi = HrisLowongan::query()->whereKey($u->lowongan_id)->value('posisi');
        }

        return ['id' => $u->id, 'tujuan' => $u->tujuan, 'kandidat_id' => $u->kandidat_id,
            'lowongan_id' => $u->lowongan_id, 'lowongan_posisi' => $posisi, 'lamaran_id' => $u->lamaran_id,
            'status' => $u->status, 'dibuat_oleh' => $u->dibuat_oleh,
            'created_at' => $u->created_at?->getTimestampMs(),
            'terpakai_at' => $u->terpakai_at === null ? null : (int) $u->terpakai_at,
            'dicabut_at' => $u->dicabut_at === null ? null : (int) $u->dicabut_at];
    }

    /**
     * @param  array{id:string,name:string}  $me
     * @param  array{tujuan?:mixed,kandidat_id?:mixed,lowongan_id?:mixed,lamaran_id?:mixed}  $in
     * @return array<string,mixed> the invitation plus `url` and `wa_url`, shown this once
     */
    public function buat(array $me, array $in): array
    {
        $tujuan = strtoupper(self::s($in['tujuan'] ?? ''));
        if (! in_array($tujuan, self::TUJUAN, true)) {
            throw new HrisError('validation_failed', 'Tujuan undangan harus LAMAR atau LENGKAPI.', 422);
        }
        $k = HrisKandidat::query()->find(self::s($in['kandidat_id'] ?? ''));
        if (! $k) {
            throw new HrisError('not_found', 'Kandidat tidak ada.', 404);
        }
        $lowonganId = null;
        $lamaranId = null;
        $kalimat = '';
        if ($tujuan === 'LAMAR') {
            $low = HrisLowongan::query()->find(self::s($in['lowongan_id'] ?? ''));
            if (! $low) {
                throw new HrisError('validation_failed', 'Pilih lowongan yang dibuka untuk undangan melamar.', 422);
            }
            if (! HrisKarirService::terbuka($low)) {
                throw new HrisError('lowongan_tutup', 'Lowongan ini tidak sedang dibuka. Undangan melamar hanya untuk lowongan yang dibuka.', 409);
            }
            if (HrisLamaran::query()->where('kandidat_id', $k->id)->where('lowongan_id', $low->id)->exists()) {
                throw new HrisError('lamaran_sudah_ada', $k->nama.' sudah tercatat di lowongan ini.', 409);
            }
            $lowonganId = $low->id;
            $kalimat = 'melamar sebagai '.$low->posisi;
        } else {
            $lam = HrisLamaran::query()->find(self::s($in['lamaran_id'] ?? ''));
            if (! $lam || $lam->kandidat_id !== $k->id) {
                throw new HrisError('validation_failed', 'Pilih lamaran milik kandidat ini untuk undangan melengkapi.', 422);
            }
            $lamaranId = $lam->id;
            $lowonganId = $lam->lowongan_id;
            $kalimat = rtrim('melengkapi CV dan persetujuan lamaran '.(string) HrisLowongan::query()->whereKey($lam->lowongan_id)->value('posisi'));
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $u = DB::connection('core')->transaction(function () use ($me, $tujuan, $k, $lowonganId, $lamaranId, $token) {
            $lama = HrisKarirUndangan::query()->lockForUpdate()->where('kandidat_id', $k->id)->where('tujuan', $tujuan)
                ->where('status', 'MENUNGGU')
                ->where($tujuan === 'LAMAR' ? 'lowongan_id' : 'lamaran_id', $tujuan === 'LAMAR' ? $lowonganId : $lamaranId)->get();
            foreach ($lama as $x) {
                $x->fill(['status' => 'DICABUT', 'dicabut_at' => PunchRules::ms()])->save();
            }
            $u = HrisKarirUndangan::query()->create([
                'kandidat_id' => $k->id, 'lowongan_id' => $lowonganId, 'lamaran_id' => $lamaranId, 'tujuan' => $tujuan,
                'token_hash' => hash('sha256', $token), 'status' => 'MENUNGGU',
                'dibuat_oleh' => mb_substr(self::s($me['name'] ?? ''), 0, 120),
            ]);
            // Never the token or the link in the audit: ids and the revoked count only.
            $this->audit->record(self::s($me['name'] ?? ''), 'karir_undangan_dibuat', 'hris_karir_undangan', $u->id,
                ['tujuan' => $tujuan, 'kandidat_id' => $k->id, 'lowongan_id' => $lowonganId, 'lamaran_id' => $lamaranId,
                    'dicabut' => $lama->count()]);

            return $u;
        });

        $url = (string) config('laksamana.karir.url').'/undangan/'.$token;
        $pesan = 'Halo '.$k->nama.', ini link dari Laksamana Muda untuk '.$kalimat.': '.$url;

        return $this->bentuk($u) + ['url' => $url,
            'wa_url' => PesanRekrutmen::waUrl((string) $k->hp, $pesan)];
    }

    public function cabut(array $me, string $id): array
    {
        return DB::connection('core')->transaction(function () use ($me, $id) {
            $u = HrisKarirUndangan::query()->lockForUpdate()->find($id);
            if (! $u) {
                throw new HrisError('not_found', 'Undangan tidak ada.', 404);
            }
            if ($u->status !== 'MENUNGGU') {
                throw new HrisError('undangan_tidak_menunggu', 'Undangan ini sudah terpakai atau sudah dicabut.', 409);
            }
            $u->fill(['status' => 'DICABUT', 'dicabut_at' => PunchRules::ms()])->save();
            $this->audit->record(self::s($me['name'] ?? ''), 'karir_undangan_dicabut', 'hris_karir_undangan', $u->id, []);

            return $this->bentuk($u->fresh());
        });
    }
}
