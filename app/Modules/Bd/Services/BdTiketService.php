<?php

declare(strict_types=1);

namespace App\Modules\Bd\Services;

use App\Auth\OfficeAccess;
use App\Modules\Bd\Models\BdTiket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tickets about the system. Everyone with Task Management sees all of them
 * (owner request, 17 Dec 2026); only the reporter, while it is still Baru, or
 * a Task Management admin may change one.
 */
class BdTiketService
{
    public function __construct(private readonly OfficeAccess $access, private readonly BdFiles $files) {}

    public function isAdmin(string $userId): bool
    {
        return $this->access->isModuleAdmin($userId, 'bd');
    }

    /** @return Collection<int, BdTiket> newest first */
    public function list(): Collection
    {
        return BdTiket::query()
            ->orderByDesc('created_at')->orderByDesc('id')->get();
    }

    /** The reporter may still correct or withdraw a ticket nobody has picked up. */
    public function mayEdit(string $userId, BdTiket $t): bool
    {
        return $this->isAdmin($userId) || ($t->pelapor_id === $userId && $t->status === 'Baru');
    }

    /** @param array{judul:string,deskripsi?:?string,label?:array,files?:array} $f */
    public function create(string $userId, array $f): BdTiket
    {
        return BdTiket::query()->create([
            'judul' => $f['judul'],
            'deskripsi' => $f['deskripsi'] ?? '',
            'files' => $f['files'] ?? [],
            'status' => 'Baru',
            'pelapor_id' => $userId,
            'pelapor_nama' => mb_substr((string) ($this->access->userById($userId)['name'] ?? $userId), 0, 120),
        ] + (isset($f['label']) ? ['label' => $f['label']] : []));
    }

    /**
     * Run a write on the locked row. $write gets the ticket and decides whether
     * the caller may; null = not found; throws BdConflict('stale') when $version is not current.
     */
    public function write(string $id, int $version, \Closure $write): mixed
    {
        return DB::connection('core')->transaction(function () use ($id, $version, $write) {
            $t = BdTiket::query()->lockForUpdate()->find($id);
            if (! $t) {
                return null;
            }
            if ($t->version !== $version) {
                throw new BdConflict('stale', ['row' => $t]);
            }

            return $write($t);
        });
    }

    /** Remove from disk the attachments of $old that are not in $kept and on no other ticket. */
    public function dropFiles(array $old, array $kept = []): void
    {
        foreach (array_diff(array_column($old, 'key'), array_column($kept, 'key')) as $key) {
            if (BdFiles::isTicketKey($key) && $this->withFile($key)->doesntExist()) {
                @unlink($this->files->path($key));
            }
        }
    }

    /** @return Builder<BdTiket> */
    private function withFile(string $key): Builder
    {
        return BdTiket::query()->whereJsonContains('files', [['key' => $key]]);
    }
}
