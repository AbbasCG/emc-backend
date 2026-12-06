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
 *   - what identifies the person on those retained financial records is kept AS THE RECORD: the buyer's name and email are
 *     snapshotted on each order (an invoice must still say who the customer was), and a registration that has a payment keeps its
 *     contact copy; everything else that identifies the person is removed (name, email, phone, place, photo, sign-in credentials,
 *     push subscriptions, notification choices, the contact copies on other registrations and support tickets, AI conversations,
 *     and the name / email / device in the audit, security and notification trails).
 *
 * Self-service erasure is deliberately narrow: only a plain student account whose financial position is settled (see blockers()).
 * Anyone else (staff, instructors, leaders, partners, volunteers, ambassadors) asks the administration, who can hand over what that
 * account is responsible for first.
 */
final class AccountErasureService
{
    public const DELETED_NAME = 'حساب محذوف';

    public const DELETED_DOMAIN = 'deleted.invalid';

    /**
     * Why this account cannot erase itself right now, or null when it can.
     *
     * @return array{code: string, message: string}|null
     */
    public function blockers(User $user): ?array
    {
        if ($user->anonymized_at !== null) {
            return ['code' => 'already_erased', 'message' => 'هذا الحساب محذوف مسبقًا.'];
        }
        if ($user->role !== 'student') {
            return ['code' => 'role_not_self_service', 'message' => 'حسابات المدربين والفريق والشركاء والمتطوعين والسفراء والإدارة تُحذف بطلب إلى الإدارة (info@edumc.nl)، لتسليم ما يرتبط بها من مسؤوليات أولًا. يمكنك تنزيل بياناتك الآن.'];
        }
        if (Schema::hasTable('manual_payments') && DB::table('manual_payments')->where('student_id', $user->id)->where('status', 'pending_review')->whereNull('deleted_at')->exists()) {
            return ['code' => 'pending_payment', 'message' => 'لديك تحويل بنكي قيد المراجعة؛ لا يمكن حذف الحساب قبل اعتماده أو رفضه حتى لا يضيع المبلغ المدفوع.'];
        }
        if (Schema::hasTable('orders') && DB::table('orders')->where('user_id', $user->id)->where('status', 'pending')->exists()) {
            return ['code' => 'pending_order', 'message' => 'لديك طلب دفع غير مكتمل؛ أكمله أو ألغِه أولًا.'];
        }
        if (Schema::hasTable('payment_reconciliations') && DB::table('payment_reconciliations')->where('user_id', $user->id)->where('status', 'open')->exists()) {
            return ['code' => 'open_reconciliation', 'message' => 'لديك دفعة قيد التسوية لدى الإدارة؛ لا يمكن حذف الحساب حتى تُغلق.'];
        }

        return null;
    }

    /** What this account is still responsible for (shown to the operator of `users:erase`; the self-service route refuses staff instead). @return list<string> */
    public function responsibilities(User $user): array
    {
        $lines = [];
        if (Schema::hasTable('departments') && DB::table('departments')->where(fn ($q) => $q->where('leader_id', $user->id)->orWhere('deputy_leader_id', $user->id))->exists()) {
            $lines[] = 'leads (or deputizes for) a department';
        }
        if (Schema::hasTable('instructors') && DB::table('instructors')->where('user_id', $user->id)->exists()) {
            $lines[] = 'has an instructor profile (courses, classes, submissions)';
        }
        if (Schema::hasTable('tasks') && Schema::hasColumn('tasks', 'assigned_to') && DB::table('tasks')->where('assigned_to', $user->id)->whereNotIn('status', ['completed', 'cancelled'])->exists()) {
            $lines[] = 'has open tasks assigned';
        }

        return $lines;
    }

    /**
     * @param bool $selfService true: the account erases itself, so every blocker applies (including «only a student»); false: the administration
     *                          erases it by request, so the role rule is waived and the financial ones still hold
     * @return array{code: string, message: string}|null the blocker found under the lock (nothing was changed), else null
     */
    public function erase(User $user, string $by = 'self_service', bool $selfService = true): ?array
    {
        if ($user->anonymized_at !== null) {
            return null;
        }

        $avatar = $user->avatar;
        $blocked = null;

        DB::transaction(function () use ($user, $by, $selfService, &$blocked) {
            // two parallel requests (a double click) must not both erase: lock the row and look again
            $locked = User::withTrashed()->lockForUpdate()->find($user->id);
            if (! $locked || $locked->anonymized_at !== null) {
                return;
            }

            // eligibility is decided HERE, with the row locked and read fresh: not from the instance the request started with
            $blocker = $this->blockers($locked);
            if ($blocker !== null && ! (! $selfService && $blocker['code'] === 'role_not_self_service')) {
                $blocked = $blocker;

                return;
            }

            $oldEmail = (string) $locked->email;
            $identity = [
                'name' => (string) $locked->name, 'email' => $oldEmail, 'country_code' => $locked->country_code,
                'captured_at' => now()->toIso8601String(), 'reason' => 'account_erased',
            ];
            $user = $locked;

            // the buyer on a retained order/invoice, kept as the record (legal duty), BEFORE the account loses its name
            if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'buyer_snapshot')) {
                DB::table('orders')->where('user_id', $user->id)->whereNull('buyer_snapshot')->update(['buyer_snapshot' => json_encode($identity, JSON_UNESCAPED_UNICODE)]);
            }

            // events off: the Auditable trait would otherwise copy the old name and email into the audit log
            // the saved time zone is personal data too (it says where the person lives)
            $zone = Schema::hasColumn('users', 'timezone') ? ['timezone' => null, 'timezone_confirmed_at' => null] : [];

            User::withoutEvents(function () use ($user, $zone) {
                $user->forceFill($zone + [
                    'name'                      => self::DELETED_NAME,
                    // the reserved .invalid TLD never resolves; the random part keeps the unique index happy and lets the person register again later
                    'email'                     => 'deleted-'.$user->id.'-'.Str::lower(Str::random(10)).'@'.self::DELETED_DOMAIN,
                    'email_verified_at'         => null,
                    'phone'                     => null,
                    'phone_country_code'        => null,
                    'country'                   => null,
                    'country_code'              => null,
                    'city'                      => null,
                    'gender'                    => null,
                    'department'                => null,
                    'how_did_you_hear_about_us' => null,
                    'avatar'                    => null,
                    'password'                  => Hash::make(Str::random(64)),
                    'remember_token'            => null,
                    'must_change_password'      => false,
                    'is_active'                 => false,
                    'anonymized_at'             => now(),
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
            if (Schema::hasTable('ai_conversations')) {
                DB::table('ai_conversations')->where('user_id', $user->id)->delete();
            }

            // ids of the records whose audit rows also carry the person's details (their e-mail is the record's label there)
            $registrationIds = Schema::hasTable('registrations') ? DB::table('registrations')->where('user_id', $user->id)->pluck('id')->all() : [];
            $certificateIds = Schema::hasTable('certificates') ? DB::table('certificates')->where('user_id', $user->id)->pluck('id')->all() : [];

            // the contact copies other tables keep of the same person. A registration that has a payment IS part of the financial record
            // (a legacy payment has no order, so the registration is the only payer identity): it is kept. The rest are scrubbed.
            if (Schema::hasTable('registrations')) {
                $query = DB::table('registrations')->where('user_id', $user->id);
                if (Schema::hasTable('payments')) {
                    $query->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('payments')->whereColumn('payments.registration_id', 'registrations.id'));
                }
                $query->update([
                    'full_name' => self::DELETED_NAME, 'phone' => null, 'email' => 'deleted@'.self::DELETED_DOMAIN, 'city' => null, 'notes' => null,
                ]);
                // a registration with a payment keeps only the payer's name and email (the legal record); phone, place and notes go
                DB::table('registrations')->where('user_id', $user->id)->where('full_name', '!=', self::DELETED_NAME)->update(['phone' => null, 'city' => null, 'notes' => null]);
            }
            $this->scrubProgramJourney($user->id, $oldEmail);

            if (Schema::hasTable('certificates') && Schema::hasColumn('certificates', 'recipient_email')) {
                // the certificate stays verifiable by its code (with the holder's name); the holder's email address does not
                DB::table('certificates')->where('user_id', $user->id)->update(['recipient_email' => null]);
            }
            if (Schema::hasTable('support_tickets')) {
                DB::table('support_tickets')->where('user_id', $user->id)->update([
                    'name' => self::DELETED_NAME, 'full_name' => self::DELETED_NAME, 'email' => 'deleted@'.self::DELETED_DOMAIN, 'phone' => null,
                ]);
            }

            // the account.erased row is written first, so the scrub below also removes the request's own IP and device from it
            AuditLogService::log('account.erased', 'User', $user->id, null, null, null, [
                'by'             => $by,
                'financial_rows' => 'kept for '.config('legal.financial_retention_years', 7).' years',
            ]);
            $this->scrubTrails($user->id, $oldEmail, $registrationIds, $certificateIds);

            // soft delete: sign-in is impossible, the row (and what points at it) stays; never forceDelete() this model
            User::withoutEvents(fn () => $user->delete());
        });

        // files are removed after the commit, so a rolled-back erasure never loses a photo
        if ($avatar) {
            try {
                Storage::disk('public')->delete($avatar);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Erased account: photo file could not be removed', ['user_id' => $user->id, 'path' => $avatar]);
            }
        }

        return $blocked;
    }

    /**
     * The program journey's traces of the person:
     *   - the mail ledger keeps WHAT was sent and when (the exactly-once dedupe keys carry only ids), but not to whom: the address, the
     *     account link, the schedule snapshot and any error text go;
     *   - «حاولوا الانضمام» (join attempts) is telemetry about the person: deleted;
     *   - the evaluation invitation (it is the link between the person and what they answered) and the answers with it: deleted;
     *   - confirmed attendance stays as a record of the meeting (like the legacy attendance rows) minus its free-text note.
     */
    private function scrubProgramJourney(int $userId, string $oldEmail): void
    {
        if (Schema::hasTable('program_notifications')) {
            DB::table('program_notifications')
                ->where(fn ($q) => $q->where('recipient_user_id', $userId)->orWhere('recipient_email', $oldEmail))
                ->update(['recipient_email' => 'deleted@'.self::DELETED_DOMAIN, 'recipient_user_id' => null, 'payload' => null, 'error' => null]);
        }
        if (Schema::hasTable('program_join_attempts')) {
            DB::table('program_join_attempts')->where('user_id', $userId)->delete();
        }
        // round 7: the dashboard suggestion views (and, round 8, the suggestion clicks on the same rows) are product measurement about
        // this person, nothing to keep
        if (Schema::hasTable('program_suggestion_views')) {
            DB::table('program_suggestion_views')->where('user_id', $userId)->delete();
        }
        if (Schema::hasTable('program_evaluation_invitations')) {
            $invitationIds = DB::table('program_evaluation_invitations')->where('user_id', $userId)->pluck('id')->all();
            if ($invitationIds !== []) {
                if (Schema::hasTable('program_evaluation_responses')) {
                    DB::table('program_evaluation_responses')->whereIn('invitation_id', $invitationIds)->delete();
                }
                DB::table('program_evaluation_invitations')->whereIn('id', $invitationIds)->delete();
            }
        }
        if (Schema::hasTable('program_attendances')) {
            DB::table('program_attendances')->where('user_id', $userId)->update(['notes' => null]);
        }
    }

    /** Keys that identify a person inside the old/new values copied into an audit row. */
    private const PII_KEYS = ['name', 'email', 'phone', 'phone_country_code', 'city', 'country', 'country_code', 'gender', 'avatar', 'full_name', 'recipient_name', 'recipient_email'];

    /**
     * What the trails remember about WHO (name, email, address, device); the actions stay. Only the erased person's OWN identity is
     * removed: the IP address and device of someone else who acted on this account (an administrator, an impersonation) is evidence
     * about that other person and stays.
     */
    private function scrubTrails(int $userId, string $oldEmail, array $registrationIds = [], array $certificateIds = []): void
    {
        foreach (['audit_logs', 'audit_logs_archive'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            // rows where the person is the one who acted
            DB::table($table)->where('user_id', $userId)->update(['user_name' => null, 'user_email' => null, 'ip_address' => null, 'user_agent' => null]);
            // rows about the person's own account: the label and the copies of their details go; who changed it and from where stays
            // the person's registrations and certificates: their audit rows are labelled with the person's e-mail and hold the form details
            $about = fn ($q) => $q->where(fn ($w) => $w->where('entity_type', 'User')->where('entity_id', $userId))
                ->when($registrationIds !== [], fn ($qq) => $qq->orWhere(fn ($w) => $w->where('entity_type', 'Registration')->whereIn('entity_id', $registrationIds)))
                ->when($certificateIds !== [], fn ($qq) => $qq->orWhere(fn ($w) => $w->where('entity_type', 'Certificate')->whereIn('entity_id', $certificateIds)));
            DB::table($table)->where($about)->update(['entity_name' => null, 'description' => null]);
            DB::table($table)->where($about)->orderBy('id')->each(function ($row) use ($table) {
                $update = [];
                foreach (['old_values', 'new_values'] as $column) {
                    $decoded = is_string($row->{$column} ?? null) ? json_decode($row->{$column}, true) : null;
                    if (is_array($decoded)) {
                        $update[$column] = json_encode(array_diff_key($decoded, array_flip(self::PII_KEYS)), JSON_UNESCAPED_UNICODE);
                    }
                }
                if ($update !== []) {
                    DB::table($table)->where('id', $row->id)->update($update);
                }
            });
        }
        if (Schema::hasTable('activity_logs')) {
            DB::table('activity_logs')->where('user_id', $userId)->update([
                'ip_address' => null, 'user_agent' => null, 'changes' => null, 'old_values' => null, 'new_values' => null,
            ]);
        }
        if (Schema::hasTable('security_logs')) {
            // as the actor: all of it. As the target of someone else's action: only the free-text details (names), not the other person's IP / device.
            DB::table('security_logs')->where('actor_id', $userId)->update(['metadata' => null, 'ip_address' => null, 'user_agent' => null]);
            DB::table('security_logs')->where('target_user_id', $userId)->where(fn ($q) => $q->whereNull('actor_id')->orWhere('actor_id', '!=', $userId))->update(['metadata' => null]);
        }
        if (Schema::hasTable('notification_logs')) {
            $clear = ['recipient' => 'deleted@'.self::DELETED_DOMAIN, 'recipient_name' => null, 'payload' => null, 'subject' => null];
            foreach (['error_message', 'smtp_response'] as $column) {
                if (Schema::hasColumn('notification_logs', $column)) {
                    $clear[$column] = null;
                }
            }
            // by account AND by the old address (a message sent before the account existed / without it carries no user id)
            DB::table('notification_logs')->where(fn ($q) => $q->where('user_id', $userId)->orWhere('recipient', $oldEmail))->update($clear);
        }
    }
}
