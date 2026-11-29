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
 *   php artisan ambassadors:link-accounts --application=12 --user=345 --apply
 *                                                                links one record to one chosen account (for an applicant who signs
 *                                                                in with a different email); refuses an inactive / already-linked account
 *
 * Never changes anybody's role, password or other data: it only sets user_id. Idempotent (a linked record is skipped).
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

        AmbassadorApplication::query()->whereNotNull('ambassador_status')->whereNull('user_id')->orderBy('id')->each(function (AmbassadorApplication $a) use ($service, $apply, &$linked, &$missing) {
            $user = User::query()
                ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $a->email))])
                ->where('is_active', true)->whereNotNull('email_verified_at')->first();

            if (! $user || AmbassadorApplication::query()->where('user_id', $user->id)->exists()) {
                $missing[] = [$a->id, $a->ambassador_number, $a->email];

                return;
            }

            $this->line(($apply ? 'LINK  ' : 'would link  ')."{$a->ambassador_number}  {$a->email}  →  user #{$user->id}");
            if ($apply) {
                $service->linkByEmail($a);
            }
            $linked++;
        });

        $this->info(($apply ? 'Linked: ' : 'Would link: ').$linked);
        if ($missing !== []) {
            $this->warn('No single verified, active, unlinked account with the same email ('.count($missing).'): link these by hand with --application= --user=');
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
        if (AmbassadorApplication::query()->where('user_id', $user->id)->exists()) {
            $this->error("User #{$user->id} is already linked to another ambassador record.");

            return self::FAILURE;
        }

        $this->line(($apply ? 'LINK  ' : 'would link  ')."{$record->ambassador_number}  →  user #{$user->id} ({$user->email})");
        if ($apply) {
            $record->update(['user_id' => $user->id]);
        } else {
            $this->comment('Dry run: nothing was changed. Re-run with --apply to write the link.');
        }

        return self::SUCCESS;
    }
}
