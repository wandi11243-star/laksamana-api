<?php

declare(strict_types=1);

namespace App\Modules\Bd\Services;

use App\Auth\OfficeAccess;
use App\Modules\Bd\Models\BdTiket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tickets about the system. A reporter sees only their own tickets; a Task
 * Management admin sees and handles all of them. The rule lives here, so no
 * endpoint (attachments included) can show somebody else's report.
 */
class BdTiketService
{
    public function __construct(private readonly OfficeAccess $access, private readonly BdFiles $files) {}

    public function isAdmin(string $userId): bool
    {
        return $this->access->isModuleAdmin($userId, 'bd');
    }

    /** @return Collection<int, BdTiket> newest first */
    public function list(string $userId): Collection
    {
        return BdTiket::query()
            ->when(! $this->isAdmin($userId), fn ($q) => $q->where('pelapor_id', $userId))
            ->orderByDesc('created_at')->orderByDesc('id')->get();
    }

    /** null = unknown, or not this caller's to see. */
    public function find(string $userId, string $id, bool $lock = false): ?BdTiket
    {
        $t = BdTiket::query()->when($lock, fn ($q) => $q->lockForUpdate())->find($id);

        return $t && ($t->pelapor_id === $userId || $this->isAdmin($userId)) ? $t : null;
    }

    /** The reporter may still correct or withdraw a ticket nobody has picked up. */
    public function mayEdit(string $userId, BdTiket $t): bool
    {
        return $this->isAdmin($userId) || ($t->pelapor_id === $userId && $t->status === 'Baru');
    }

    /** @param array{judul:string,deskripsi?:?string,files?:array} $f */
    public function create(string $userId, array $f): BdTiket
    {
        return BdTiket::query()->create([
            'judul' => $f['judul'],
            'deskripsi' => $f['deskripsi'] ?? '',
            'files' => $f['files'] ?? [],
            'status' => 'Baru',
            'pelapor_id' => $userId,
            'pelapor_nama' => mb_substr((string) ($this->access->userById($userId)['name'] ?? $userId), 0, 120),
        ]);
    }

    /**
     * Run a write on the locked row. $write gets the ticket; null = not found
     * for this caller; throws BdConflict('stale') when $version is not current.
     */
    public function write(string $userId, string $id, int $version, \Closure $write): mixed
    {
        return DB::connection('core')->transaction(function () use ($userId, $id, $version, $write) {
            $t = $this->find($userId, $id, true);
            if (! $t) {
                return null;
            }
            if ($t->version !== $version) {
                throw new BdConflict('stale', ['row' => $t]);
            }

            return $write($t);
        });
    }

    /** May the caller open this ticket attachment? A key on no ticket yet is a fresh upload being previewed. */
    public function fileAllowed(string $userId, string $key): bool
    {
        $owners = $this->withFile($key)->pluck('pelapor_id');

        return $owners->isEmpty() || $owners->contains($userId) || $this->isAdmin($userId);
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
