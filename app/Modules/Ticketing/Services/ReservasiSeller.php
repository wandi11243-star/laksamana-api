<?php

namespace App\Modules\Ticketing\Services;

use App\Auth\OfficeAccess;
use App\Modules\Reservasi\Services\ReservasiState;

/**
 * May this person change ticket orders from Reservasi › Tiket event, without the
 * Event module? The right is the panel's own row "Input Reservasi" at level Ubah
 * (`master.perms.input`), read as the screen reads it: laksamana-office-vue
 * app/utils/layar/reservasi.ts roleReservasi() + pagePerm().
 */
class ReservasiSeller
{
    private const EDIT = 2;

    private const ROLES = ['host', 'marketing', 'cashier', 'manager', 'viewer', 'admin'];

    /** Who may edit while no matrix has been saved. */
    private const DEFAULT = ['host', 'marketing', 'manager', 'admin'];

    public function __construct(private readonly OfficeAccess $access, private readonly ReservasiState $state) {}

    public function may(string $userId): bool
    {
        if (! $this->access->hasModule($userId, 'reservasi')) {
            return false;
        }
        if ($this->access->isModuleAdmin($userId, 'reservasi')) {
            return true;
        }
        $role = $this->state->role($userId, (string) ($this->access->userById($userId)['name'] ?? ''));
        if (! in_array($role, self::ROLES, true)) {
            $role = $this->access->hasModule($userId, 'marketing') ? 'marketing' : 'host';
        }
        if ($role === 'admin') {
            return true;
        }
        if ($role === 'viewer') {
            return false;
        }
        $perms = ($this->state->readMaster() ?? [])['perms'] ?? null;
        if (! is_array($perms)) {
            return in_array($role, self::DEFAULT, true);
        }

        return is_numeric($perms['input'][$role] ?? null) && (int) $perms['input'][$role] >= self::EDIT;
    }
}
