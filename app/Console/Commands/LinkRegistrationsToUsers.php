<?php

namespace App\Console\Commands;

use App\Models\Registration;
use App\Support\ProgramAccess;
use Illuminate\Console\Command;

class LinkRegistrationsToUsers extends Command
{
    protected $signature = 'registrations:link-users';

    protected $description = 'Backfill registration.user_id from the VERIFIED users.email where user_id is null';

    public function handle(): int
    {
        $updated = 0;

        Registration::query()
            ->whereNull('user_id')
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->orderBy('id')
            ->chunkById(200, function ($chunk) use (&$updated) {
                foreach ($chunk as $registration) {
                    // only an account that PROVED it owns the address claims a guest registration of it; an unverified account keeps
                    // only the registrations made under its own user_id
                    $userId = ProgramAccess::verifiedAccountIdForEmail($registration->email);

                    if ($userId !== null) {
                        $registration->forceFill(['user_id' => $userId])->save();
                        $updated++;
                    }
                }
            });

        $this->info("Linked {$updated} registration(s) to users by email.");

        return self::SUCCESS;
    }
}
