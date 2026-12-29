<?php

namespace App\Modules\Reservasi\Services;

use App\Support\NamedLock;

/**
 * Reservation guests who joined as members (v1 only). One entry per phone number, written as the
 * guest summary writes it (62…). A crew member registers the guest; the server gives the number
 * (MB-00001 onwards), and a number is never given twice, also after a membership is removed.
 */
final class ReservasiMembers
{
    public function __construct(
        private readonly ReservasiState $state,
        private readonly ReservasiGuests $guests,
    ) {}

    /** Every member with what the whole history says about that number, newest member first. */
    public function all(): array
    {
        $anggota = $this->state->readMembers()['anggota'] ?? [];
        $tamu = $anggota === [] ? [] : $this->guests->summary(null)['tamu'];
        $out = [];
        foreach ($anggota as $k => $a) {
            $t = $tamu[$k] ?? null;
            $out[] = [
                'kode' => $a['kode'], 'phone' => substr($k, 1), 'nama' => $a['nama'],
                'sejak' => $a['sejak'], 'oleh' => $a['oleh'],
                'reservasi' => $t[0] ?? 0, 'datang' => $t[1] ?? 0, 'noshow' => $t[2] ?? 0, 'terakhir' => $t[6] ?? '',
            ];
        }
        usort($out, fn (array $x, array $y) => strcmp($y['kode'], $x['kode']));

        return $out;
    }

    /** phone (62…) => member code, nothing else: what Database Klien marks its clients with. */
    public function codes(): array
    {
        $out = [];
        foreach ($this->state->readMembers()['anggota'] ?? [] as $k => $a) {
            $out[$k] = $a['kode'];
        }

        return $out;
    }

    /** "MB-00001 · name" of one number, however it is written; null when not a member. */
    public function label(string $phone): ?string
    {
        $a = $this->state->readMembers()['anggota']['k'.ReservasiGuests::normPhone($phone)] ?? null;

        return $a ? $a['kode'].' · '.$a['nama'] : null;
    }

    /**
     * Registers a number; a number that is already a member keeps its code.
     *
     * @return array{0: array, 1: bool} the member and whether it is new; [] when the number is too short
     */
    public function register(string $phone, string $nama, string $oleh): array
    {
        $hp = ReservasiGuests::normPhone($phone);
        if (strlen($hp) < 10 || strlen($hp) > 16) {
            return [[], false];
        }

        return $this->locked(function () use ($hp, $nama, $oleh) {
            $d = $this->state->readMembers() + ['nomor' => 0, 'anggota' => []];
            $k = 'k'.$hp;
            $baru = ! isset($d['anggota'][$k]);
            if ($baru) {
                $d['nomor']++;
                $d['anggota'][$k] = [
                    'kode' => sprintf('MB-%05d', $d['nomor']),
                    'nama' => mb_substr(trim($nama), 0, 120),
                    'sejak' => now('Asia/Jakarta')->format('Y-m-d'),
                    'oleh' => $oleh,
                ];
                $this->state->writeMembers($d);
            }

            return [['phone' => $hp] + $d['anggota'][$k], $baru];
        });
    }

    public function remove(string $phone): bool
    {
        $k = 'k'.ReservasiGuests::normPhone($phone);

        return $this->locked(function () use ($k) {
            $d = $this->state->readMembers();
            if (! isset($d['anggota'][$k])) {
                return false;
            }
            unset($d['anggota'][$k]);
            $this->state->writeMembers($d);

            return true;
        });
    }

    private function locked(\Closure $fn): mixed
    {
        return NamedLock::run('reservasi', 'reservasi_member', $fn);
    }
}
