<?php

namespace App\Services;

use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Erases a person from their account: AVG/GDPR art. 17, with the Dutch financial-administration duty (7 years, AWR art. 52 /
 * BW 2:10) as the lawful exception (art. 17(3)(b)).
 *
 * It ANONYMIZES instead of deleting the row, on purpose:
 *   - orders, invoices, payments and bookkeeping rows point at users.id (some with ON DELETE CASCADE): the row must stay, and must
 *     never be force-deleted, or the cascade would destroy records we are obliged to keep;
 *   - everything that identifies the person is removed: name, email, phone, place, photo, sign-in credentials, push subscriptions,
 *     notification choices, and the personal copies kept on registrations and support tickets.
 * Nothing here writes name / email into the audit log.
 */
final class AccountErasureService
{
    public const DELETED_NAME = 'حساب محذوف';

    /** What the audit and activity trails remember about WHO (name, email, address, device, copies of the old values); the actions stay. */
    private function scrubTrails(int $userId): void
    {
        if (Schema::hasTable('audit_logs')) {
            DB::table('audit_logs')->where('entity_type', 'User')->where('entity_id', $userId)->update([
                'entity_name' => null, 'old_values' => null, 'new_values' => null, 'description' => null, 'ip_address' => null, 'user_agent' => null,
            ]);
            DB::table('audit_logs')->where('user_id', $userId)->update([
                'user_name' => null, 'user_email' => null, 'ip_address' => null, 'user_agent' => null,
            ]);
        }
        if (Schema::hasTable('activity_logs')) {
            DB::table('activity_logs')->where('user_id', $userId)->update([
                'ip_address' => null, 'user_agent' => null, 'changes' => null, 'old_values' => null, 'new_values' => null,
            ]);
        }
    }

    public function erase(User $user): void
    {
        if ($user->anonymized_at !== null) {
            return;
        }

        $oldEmail = (string) $user->email;
        $avatar = $user->avatar;

        DB::transaction(function () use ($user, $oldEmail) {
            // events off: the Auditable trait would otherwise copy the old name and email into the audit log
            User::withoutEvents(function () use ($user) {
                $user->forceFill([
                    'name'                     => self::DELETED_NAME,
                    // the reserved .invalid TLD never resolves; the random part keeps the unique index happy and lets the person register again later
                    'email'                    => 'deleted-'.$user->id.'-'.Str::lower(Str::random(10)).'@deleted.invalid',
                    'email_verified_at'        => null,
                    'phone'                    => null,
                    'phone_country_code'       => null,
                    'country'                  => null,
                    'country_code'             => null,
                    'city'                     => null,
                    'gender'                   => null,
                    'department'               => null,
                    'how_did_you_hear_about_us' => null,
                    'avatar'                   => null,
                    'password'                 => Hash::make(Str::random(64)),
                    'remember_token'           => null,
                    'must_change_password'     => false,
                    'is_active'                => false,
                    'anonymized_at'            => now(),
                ])->save();
            });

            $user->tokens()->delete();

            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            if (Schema::hasTable('password_reset_tokens')) {
                DB::table('password_reset_tokens')->where('email', $oldEmail)->delete();
            }

            PushSubscription::query()->where('user_id', $user->id)->delete();
            NotificationPreference::query()->where('user_id', $user->id)->delete();

            // the personal copies other tables keep of the same person (the rows themselves stay: they are part of the service record)
            if (Schema::hasTable('registrations')) {
                DB::table('registrations')->where('user_id', $user->id)->update([
                    'full_name' => self::DELETED_NAME, 'phone' => null, 'email' => 'deleted@deleted.invalid',
                    'city' => null, 'notes' => null,
                ]);
            }
            if (Schema::hasTable('support_tickets')) {
                DB::table('support_tickets')->where('user_id', $user->id)->update([
                    'name' => self::DELETED_NAME, 'full_name' => self::DELETED_NAME, 'email' => 'deleted@deleted.invalid', 'phone' => null,
                ]);
            }

            $this->scrubTrails($user->id);

            AuditLogService::log('account.erased', 'User', $user->id, null, null, null, [
                'self_service'   => true,
                'financial_rows' => 'kept for '.config('legal.financial_retention_years', 7).' years',
            ]);

            // soft delete: sign-in is impossible, the row (and what points at it) stays; never forceDelete() this model
            User::withoutEvents(fn () => $user->delete());
        });

        // files are removed after the commit, so a rolled-back erasure never loses a photo
        if ($avatar) {
            Storage::disk('public')->delete($avatar);
        }
    }
}
