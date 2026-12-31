<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OfficeAccess;
use App\Modules\Account\Services\AccountService;
use App\Modules\Hris\Services\HrisSettingsService;
use Illuminate\Console\Command;

/**
 * `php artisan hris:akun-agen "Agent Curator" --username=agent.curator` —
 * creates the account of a recruitment agent and lists it in the HRIS setting
 * `agenRekrutmen`, which is what limits its login (BatasiAgenRekrutmen).
 *
 * Always a new account: turning a person's account into an agent would take
 * their own screens away. The PIN is shown once.
 */
final class HrisAkunAgenCommand extends Command
{
    protected $signature = 'hris:akun-agen
        {nama : Account name, e.g. "Agent Curator"}
        {--username= : Login name}';

    protected $description = 'Create a bot account that may only screen applicants and move them into the Pipeline';

    public function handle(AccountService $akun, HrisSettingsService $settings, OfficeAccess $access): int
    {
        $username = trim((string) $this->option('username'));
        if ($username === '') {
            $this->error('Sebutkan username: --username=agent.curator');

            return self::FAILURE;
        }
        $pin = (string) random_int(10_000_000, 99_999_999);
        $r = $akun->saveUserCore(['name' => (string) $this->argument('nama'), 'username' => $username, 'pin' => $pin]);
        if (empty($r['ok'])) {
            $this->error('Akun tidak dibuat: '.($r['error'] ?? 'gagal').(isset($r['takenBy']) ? ' ('.$r['takenBy'].')' : ''));

            return self::FAILURE;
        }
        $id = (string) $r['id'];
        // Listed before anything else, so the account never logs in unrestricted.
        $settings->save(['agenRekrutmen' => [...(array) $settings->get('agenRekrutmen', []), $id]]);
        $akun->setModuleAccessCore('artisan hris:akun-agen', $id, 'hris', true);
        $akun->setModuleAccessCore('artisan hris:akun-agen', $id, 'radar', false);
        $access->forgetUser($id);

        $this->info('Akun agen dibuat.');
        $this->line("Id      : {$id}");
        $this->line("Username: {$username}");
        $this->line("PIN     : {$pin}");
        $this->comment('Salin sekarang; PIN tidak ditampilkan lagi.');

        return self::SUCCESS;
    }
}
