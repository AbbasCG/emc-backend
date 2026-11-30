<?php

namespace App\Console\Commands;

use App\Models\AmbassadorApplication;
use App\Models\User;
use App\Services\AmbassadorProfileService;
use Illuminate\Console\Command;

/**
 * Links already-approved ambassadors (ambassador_applications.user_id) to the accounts they sign in with, so «ملف السفير» opens for them.
 *
 *   php artisan ambassadors:link-accounts                        DRY RUN (default): lists who WOULD be linked and who has no match
 *   php artisan ambassadors:link-accounts --apply                links every record whose email matches ONE verified, active account
 *                                                                whose match is trustworthy (see AmbassadorProfileService::canAutoLink)
 *   php artisan ambassadors:link-accounts --application=12 --user=345 --apply
 *                                                                links one record to one account a PERSON chose (an applicant who signs
 *                                                                in with a different email, or whose account was verified after applying);
 *                                                                refuses an inactive account or one that is a live ambassador already
 *
 * Never changes anybody's role, password or other data: it only sets user_id, and each link is written to the audit log. A former
 * ambassador's record gives its account up to a new record. Idempotent (a linked record is skipped).
 */
class LinkAmbassadorAccountsCommand extends Command
{
    protected $signature = 'ambassadors:link-accounts {--apply : Write the links (without it nothing is changed)} {--application= : One ambassador record id} {--user= : The account to link it to (with --application)}';

    protected $description = 'Link approved ambassadors to their accounts by verified email (dry run unless --apply)';

    public function handle(AmbassadorProfileService $service): int
    {
        $apply = (bool) $this->option('apply');

        if ($this->option('application') !== null || $this->option('user') !== null) {
            return $this->linkOne($service, $apply);
        }

        $linked = 0;
        $missing = [];
        $claimed = [];   // accounts this run has already given (or, in a dry run, would give) to a record

        AmbassadorApplication::query()->whereNotNull('ambassador_status')->whereNull('user_id')->lazyById(200)->each(function (AmbassadorApplication $a) use ($service, $apply, &$linked, &$missing, &$claimed) {
            $user = User::query()
                ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $a->email))])
                ->where('is_active', true)->whereNotNull('email_verified_at')->first();

            // A live record (active / paused) keeps its account; a retired one (deleted, never approved, «لم يعد سفيرًا») gives it up.
            $holder = $user ? AmbassadorApplication::withTrashed()->where('user_id', $user->id)->first() : null;
            if (! $user
                || isset($claimed[$user->id])
                || ! AmbassadorProfileService::canAutoLink($user, $a)
                || ($holder && ! AmbassadorProfileService::isRetired($holder))) {
                $missing[] = [$a->id, $a->ambassador_number, $a->email];

                return;
            }

            if ($apply && ! $service->linkAccount($a, $user, 'command')) {
                $missing[] = [$a->id, $a->ambassador_number, $a->email];

                return;
            }

            $claimed[$user->id] = true;
            $this->line(($apply ? 'LINK  ' : 'would link  ')."{$a->ambassador_number}  {$a->email}  →  user #{$user->id}");
            $linked++;
        });

        $this->info(($apply ? 'Linked: ' : 'Would link: ').$linked);
        $this->line('Linking never changes a role: activating each ambassador (role + profile) is the admin action «تفعيل حساب السفير», which asks for an ownership confirmation when the application was not submitted from inside the account.');
        if ($missing !== []) {
            $this->warn('Not linked automatically ('.count($missing).'): no single verified, active account with the same email that was verified before the application, or the account is already a live ambassador. Link these by hand with --application= --user=');
            $this->table(['record id', 'number', 'email'], $missing);
        }
        if (! $apply) {
            $this->comment('Dry run: nothing was changed. Re-run with --apply to write the links.');
        }

        return self::SUCCESS;
    }

    private function linkOne(AmbassadorProfileService $service, bool $apply): int
    {
        $record = AmbassadorApplication::query()->whereNotNull('ambassador_status')->find((int) $this->option('application'));
        $user = User::query()->find((int) $this->option('user'));

        if (! $record || ! $user) {
            $this->error('Both --application (an approved ambassador record) and --user (an existing account) must exist.');

            return self::FAILURE;
        }
        if ($record->user_id) {
            $this->error("Record {$record->ambassador_number} is already linked to user #{$record->user_id}.");

            return self::FAILURE;
        }
        if (! $user->is_active) {
            $this->error("User #{$user->id} is inactive.");

            return self::FAILURE;
        }

        $holder = AmbassadorApplication::withTrashed()->where('user_id', $user->id)->first();
        if ($holder && ! AmbassadorProfileService::isRetired($holder)) {
            $this->error("User #{$user->id} is already the ambassador of record {$holder->ambassador_number}.");

            return self::FAILURE;
        }

        $this->line(($apply ? 'LINK  ' : 'would link  ')."{$record->ambassador_number}  →  user #{$user->id} ({$user->email})".($holder ? "  (moved from retired record #{$holder->id})" : ''));
        if (! $apply) {
            $this->comment('Dry run: nothing was changed. Re-run with --apply to write the link.');

            return self::SUCCESS;
        }

        if (! $service->linkAccount($record, $user, 'manual')) {
            $this->error('The account was taken meanwhile.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
