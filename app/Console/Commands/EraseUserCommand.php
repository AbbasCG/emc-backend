<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AccountErasureService;
use App\Support\ProtectedAuthority;
use Illuminate\Console\Command;

/**
 * «حذف حساب بطلب» for the accounts that cannot erase themselves (staff, instructors, leaders, partners, volunteers, ambassadors):
 * the administration hands over what the account is responsible for first, then runs this. It is the same anonymization as the
 * self-service route (financial records kept 7 years, identity removed) and is audited with the operator that ran it.
 *
 *   php artisan users:erase 123            shows what would happen and asks to confirm
 *   php artisan users:erase 123 --force    no question (for a script)
 */
class EraseUserCommand extends Command
{
    protected $signature = 'users:erase {id : the user id} {--force : do not ask for confirmation} {--by= : who asked for it / ticket reference, written to the audit log}';

    protected $description = 'Erase (anonymize) a user account at the owner\'s request; financial records are kept for 7 years';

    public function handle(AccountErasureService $erasure): int
    {
        $user = User::withTrashed()->find((int) $this->argument('id'));
        if (! $user) {
            $this->error('No such user.');

            return self::FAILURE;
        }
        if ($user->anonymized_at !== null) {
            $this->info('Already erased.');

            return self::SUCCESS;
        }

        $this->line("User #{$user->id} · role {$user->role} · ".($user->is_active ? 'active' : 'inactive'));
        $this->warn('The account is anonymized for good (name, email, phone, photo, sign-in, and the name/email/device in the audit, security and notification trails). Orders, invoices and payments are kept.');
        $this->warn('NOT touched here: profiles kept in other tables (ambassador / volunteer / team / instructor / HR applications, form submissions, queued jobs). Handle those separately if the person asked for them.');

        // the platform must never lose its last owner or a protected account through this command
        if (ProtectedAuthority::isProtectedUser($user)) {
            $this->error('Refused: this is a protected account.');

            return self::FAILURE;
        }
        if ($user->role === 'super_admin' && ! User::query()->where('role', 'super_admin')->where('is_active', true)->whereKeyNot($user->id)->exists()) {
            $this->error('Refused: this is the only active super admin.');

            return self::FAILURE;
        }

        // what the person is still responsible for: shown, never silently ignored (self-service refuses these; here the operator decides)
        $blocker = $erasure->blockers($user);
        if ($blocker !== null && $blocker['code'] !== 'role_not_self_service') {
            $this->error('Refused: '.$blocker['message']);

            return self::FAILURE;
        }
        foreach ($erasure->responsibilities($user) as $line) {
            $this->warn('Still assigned to this account: '.$line);
        }

        if (! $this->option('force') && ! $this->confirm('Erase this account?')) {
            $this->line('Nothing changed.');

            return self::SUCCESS;
        }

        $blocked = $erasure->erase($user, 'admin_request'.($this->option('by') ? ':'.$this->option('by') : ''), selfService: false);
        if ($blocked !== null) {
            $this->error('Refused: '.$blocked['message']);

            return self::FAILURE;
        }
        $this->info('Erased.');

        return self::SUCCESS;
    }
}
