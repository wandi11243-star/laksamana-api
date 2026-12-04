<?php

namespace App\Auth;

use App\Modules\Automation\Http\Middleware\RequireAutomationToken;

/**
 * Ends the logins of one Office account: its old session tokens (`sesi`) and
 * its Sanctum tokens. Checking the account's active flag on every request is
 * not enough: without this a token issued earlier works again after the account
 * is reactivated, and keeps working after the PIN was changed or reset.
 */
class UserSessions
{
    public function __construct(private readonly AccountRepository $users) {}

    /**
     * @param  string  $keepSesi  old session token that stays signed in (the caller's own)
     * @param  int|string|null  $keepTokenId  Sanctum token id that stays signed in
     * @param  bool  $automation  also drop machine tokens (ability automation:read only); false on a
     *                            PIN change, which says nothing about an integration's token
     */
    public function revoke(string $userId, string $keepSesi = '', int|string|null $keepTokenId = null, bool $automation = true): void
    {
        if (trim($userId) === '') {
            return;
        }
        $this->users->deleteUserSessions($userId, $keepSesi);

        foreach ($this->users->tokenOwner($userId)->tokens()->get() as $token) {
            if ($keepTokenId !== null && (string) $token->getKey() === (string) $keepTokenId) {
                continue;
            }
            if (! $automation && $token->abilities === [RequireAutomationToken::ABILITY]) {
                continue;
            }
            $token->delete();
        }
    }
}
