<?php

namespace App\Services;

use App\Events\InstructorAssignedEvent;
use App\Exceptions\InstructorInvitationException;
use App\Mail\InstructorCourseInvitationMail;
use App\Models\Course;
use App\Models\Instructor;
use App\Models\InstructorCourseInvitation;
use App\Http\Middleware\RoleMiddleware;
use App\Models\NotificationLog;
use App\Models\Registration;
use App\Models\User;
use App\Enums\RegistrationStatus;
use App\Support\InstructorInvitationMailData;
use App\Support\Permissions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * «دعوة مدرب جديد»: from the course create / edit page, programs staff invite a person who has NO account yet to become the instructor of a
 * DRAFT course. Built on the same pattern as the ambassador invitation (hash-only token, 72 hours, single use, the token only in the emailed
 * URL fragment and the POST body, a logged queued message, a rate limiter, lockForUpdate, audit entries without the token) but with its own
 * permission, table and message type.
 *
 *  1. invite(): in one transaction on the locked course, classifies the email. Nobody has it: an invitation is stored (only the hash of the
 *     token) and ONE Arabic message is queued. An existing instructor: refused with the instructor to pick through the usual path. Any other
 *     account (another role, disabled, deleted, several): an invitation is stored in `needs_review`, NO message is sent and the account is
 *     not touched in any way. Pressing twice, or two requests at once, store one invitation and send one message.
 *  2. accept(): the person opens the link, fills in their profile and chooses a password; only then, in ONE transaction, the account
 *     (role instructor, active, email verified), the Instructor profile and the course assignment are created. The course stays a draft.
 *     A link whose course was deleted, whose course got another instructor, or whose email has an account by now changes NOTHING.
 *  3. resend(): a fresh link (the previous one stops working), rate limited. cancel(): closes the invitation.
 *  4. Selecting an instructor for the course or deleting it closes its open invitation (Course model events call closeOpenForCourse()).
 *
 * The invitation never contains a password, and neither does the page.
 */
final class InstructorInvitationService
{
    public const MAIL_TYPE = 'instructor_course_invitation';

    /** The Arabic name of every state the screens show. */
    public const STATE_LABELS = [
        'pending'      => 'بانتظار إكمال البيانات',
        'completed'    => 'اكتملت',
        'expired'      => 'انتهت',
        'cancelled'    => 'أُلغيت',
        'needs_review' => 'بحاجة لمراجعة',
    ];

    public const REVIEW_LABELS = [
        'other_role'       => 'البريد يخص حسابًا قائمًا بدور آخر غير مدرب',
        'disabled'         => 'البريد يخص حسابًا معطّلًا',
        'deleted'          => 'البريد يخص حسابًا محذوفًا',
        'ambiguous'        => 'يوجد أكثر من حساب بهذا البريد',
        'account_appeared' => 'ظهر حساب بهذا البريد بعد إرسال الدعوة',
        'enrolled_as_learner' => 'البريد مسجّل متعلّمًا (تسجيل ضيف) في هذه الدورة',
    ];

    /** The roles the staff routes accept (the admin-courses role list); the permission alone never opens them. */
    public const ROLE_GATE = ['admin', 'super_admin', 'tech_admin', 'department_manager', 'programs_manager'];

    /** One person may start invitations to at most this many DIFFERENT addresses an hour (replaced and cancelled ones count). */
    public const MAX_DISTINCT_RECIPIENTS_PER_HOUR = 30;

    /** The email lookup answers at most this many times an hour per person (it reveals whether an address has an account). */
    public const MAX_LOOKUPS_PER_HOUR = 60;

    /** What the public form asks for and the limits it enforces (mirrors today's instructor profile: name, title, bio, a photo and the password). */
    /** country_code (ISO 3166-1 alpha-2), city and timezone (IANA): where the instructor is, so program times reach them in THEIR time. */
    public const REQUIRED_FIELDS = ['name', 'title', 'bio', 'country_code', 'city', 'timezone', 'password', 'password_confirmation', 'terms_accepted', 'age_confirmed'];

    public const OPTIONAL_FIELDS = ['image'];

    public const LIMITS = ['name' => 255, 'title' => 255, 'bio' => 2000, 'city' => 100, 'password_min' => 8, 'password_max' => 128, 'image_max_kb' => 3072];

    /** The route's rule exactly: a listed role AND the permission (super_admin / tech_admin pass both, as the middleware lets them). */
    public static function canManage(?User $user): bool
    {
        return $user !== null
            && RoleMiddleware::passes($user, self::ROLE_GATE)
            && ($user->isSuperAdmin() || $user->isTechAdmin() || $user->hasPermission(Permissions::INSTRUCTOR_INVITATIONS_MANAGE));
    }

    /** May this viewer see WHICH account an email belongs to (id and role)? Only with the users-list permission. */
    private static function mayViewAccounts(?User $user): bool
    {
        return $user !== null && ($user->isSuperAdmin() || $user->isTechAdmin() || $user->hasPermission(Permissions::VIEW_USERS));
    }

    /**
     * The key every spelling of one mailbox shares for the hourly mail limit: lower case, no «+tag», and for gmail.com / googlemail.com no
     * dots (they all deliver to the same inbox, so they must share one bucket).
     */
    public static function limiterEmail(string $email): string
    {
        $email = self::normalizeEmail($email);
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $local = explode('+', $local, 2)[0];
        if ($domain === 'googlemail.com') {
            $domain = 'gmail.com';
        }
        if ($domain === 'gmail.com') {
            $local = str_replace('.', '', $local);
        }

        return $local.'@'.$domain;
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** a***@gmail.com : the first letter of the local part and the whole domain. */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return ($local === '' ? '' : mb_substr($local, 0, 1).'***').'@'.$domain;
    }

    public static function loginUrl(): string
    {
        return rtrim((string) config('app.frontend_url', config('app.url')), '/').'/login';
    }

    private static function inviteUrl(string $token): string
    {
        // the token is in the URL FRAGMENT: it is never sent to a server, a proxy log or a referrer
        return rtrim((string) config('app.frontend_url', config('app.url')), '/').'/instructor-invitation#t='.$token;
    }

    /** The text of the validity window in the message: «72 ساعة (3 أيام)». */
    public function expiresText(?int $hours = null): string
    {
        $h = max(1, $hours ?? (int) config('instructor_invitations.ttl_hours', 72));

        if ($h % 24 === 0) {
            $d = intdiv($h, 24);
            $days = match (true) {
                $d === 1 => 'يوم واحد',
                $d === 2 => 'يومان',
                $d <= 10 => "{$d} أيام",
                default  => "{$d} يومًا",
            };

            return "{$h} ساعة ({$days})";
        }

        return "{$h} ساعة";
    }

    // ── Panels ───────────────────────────────────────────────────────────────

    public function latestFor(Course $course): ?InstructorCourseInvitation
    {
        return InstructorCourseInvitation::query()->where('course_id', $course->id)->orderByDesc('id')->first();
    }

    /**
     * The state of one invitation for the course page. The delivery state of the MESSAGE is separate from the state of the invitation, so
     * staff can tell «pending» from «the message failed to send». Never contains the token or its hash.
     *
     * @return array<string, mixed>
     */
    public function panel(InstructorCourseInvitation $inv, ?User $viewer): array
    {
        $state = $inv->displayState();
        $manages = self::canManage($viewer);
        $open = in_array($inv->state, [InstructorCourseInvitation::PENDING, InstructorCourseInvitation::NEEDS_REVIEW], true);

        $panel = [
            'id'              => $inv->id,
            'course_id'       => $inv->course_id,
            'email'           => $inv->email,
            'state'           => $state,
            'state_label_ar'  => self::STATE_LABELS[$state] ?? $state,
            'created_at'      => $inv->created_at?->toIso8601String(),
            'created_by'      => $manages && $inv->created_by ? User::query()->whereKey($inv->created_by)->value('name') : null,
            'created_by_id'   => $manages ? $inv->created_by : null,
            'expires_at'      => $inv->state === InstructorCourseInvitation::NEEDS_REVIEW ? null : $inv->expires_at?->toIso8601String(),
            'completed_at'    => $inv->completed_at?->toIso8601String(),
            'cancelled_at'    => $inv->cancelled_at?->toIso8601String(),
            'mail'            => $this->mailState($inv),
            'can'             => [
                'resend' => $manages && $inv->state === InstructorCourseInvitation::PENDING,
                'cancel' => $manages && $open,
            ],
        ];

        if ($inv->state === InstructorCourseInvitation::NEEDS_REVIEW) {
            $account = $inv->review_user_id ? User::withTrashed()->find($inv->review_user_id) : null;
            $panel['review'] = [
                'reason'    => $inv->review_reason,
                'reason_ar' => self::REVIEW_LABELS[$inv->review_reason] ?? 'يحتاج إلى مراجعة',
            ];
            if (self::mayViewAccounts($viewer)) {
                // which account it is (and its role) only for someone who may open the users list anyway
                $panel['review']['account_role'] = $account?->role;
                $panel['review']['account_id'] = $account?->id;
            }
        }

        return $panel;
    }

    /**
     * none (no message was ever queued) | queued | sent | failed | skipped (the settings held it back: a central pause).
     *
     * @return array{state: string, queued_at: ?string, sent_at: ?string, failed_at: ?string, error_ar?: string}
     */
    public function mailState(InstructorCourseInvitation $inv): array
    {
        $log = $inv->email_log_id ? NotificationLog::query()->find($inv->email_log_id) : null;
        $out = ['state' => 'none', 'queued_at' => null, 'sent_at' => null, 'failed_at' => null];
        if (! $log) {
            // a send was attempted (send_count) but nothing was recorded and nothing is waiting (last_sent_at was cleared): the push failed
            if ($inv->state === InstructorCourseInvitation::PENDING && (int) $inv->send_count > 0 && $inv->last_sent_at === null) {
                $out['state'] = 'failed';
                $out['error_ar'] = 'تعذّر إدراج الرسالة في قائمة الإرسال. أعد إرسال الدعوة.';
            }

            return $out;
        }

        $out['queued_at'] = $log->queued_at?->toIso8601String();
        $out['sent_at'] = $log->sent_at?->toIso8601String();
        $out['failed_at'] = $log->failed_at?->toIso8601String();

        $status = (string) $log->status;
        if (in_array($status, ['sent', 'delivered'], true)) {
            $out['state'] = 'sent';
        } elseif ($status === 'failed') {
            $out['state'] = 'failed';
            $out['error_ar'] = 'تعذّر إرسال الرسالة. أعد إرسال الدعوة أو راجع سجل البريد.';
        } elseif (str_starts_with($status, 'skipped')) {
            $out['state'] = 'skipped';
            $out['error_ar'] = 'لم تُرسل الرسالة لأن إرسال هذا النوع من البريد موقوف من الإعدادات.';
        } else {
            $out['state'] = 'queued';
        }

        return $out;
    }

    // ── The email lookup ─────────────────────────────────────────────────────

    /**
     * What is behind an email, for the picker: no account (available), an existing instructor, another role, a disabled account, a deleted
     * one, or an invitation already open for it.
     *
     * @return array<string, mixed>
     */
    public function lookup(string $rawEmail, User $viewer, ?int $courseId = null): array
    {
        $this->spendLookup($viewer);

        $email = self::normalizeEmail($rawEmail);
        $class = $this->classifyEmail($email);

        $open = InstructorCourseInvitation::query()->where('open_email', $email)->first();
        if ($open) {
            // the invitation is described only when it is on the course the screen is asking about; on any other course the answer is just that
            // the address is taken (no panel, no course, no creator)
            return $courseId !== null && (int) $open->course_id === $courseId
                ? ['state' => 'open_invitation', 'invitation' => $this->panel($open, $viewer)]
                : ['state' => 'open_invitation'];
        }

        if ($class['user'] !== null && $class['kind'] !== 'instructor') {
            // this answer tells staff that an address has an account: leave a trace of who asked (masked address, never a role in the answer)
            AuditLogService::log(
                'instructor_invitation.lookup_hit', 'User', $class['user']->id, self::maskEmail($email),
                null, ['kind' => $class['kind']], ['by' => $viewer->id],
            );
        }

        return match ($class['kind']) {
            'available'  => ['state' => 'available'],
            'instructor' => ['state' => 'instructor', 'instructor' => $this->instructorOf($class['user'])],
            // another role, a disabled, a deleted or an ambiguous account: one answer, which never says which
            default      => ['state' => 'needs_review', 'message_ar' => 'هذا البريد يخص حسابًا قائمًا؛ لن تُرسل له دعوة ويُعرض للمراجعة ولا يتغير الحساب.'],
        };
    }

    /** @throws InstructorInvitationException throttled */
    private function spendLookup(User $viewer): void
    {
        $key = 'instructor-invitation-lookup:'.$viewer->id;
        if (RateLimiter::tooManyAttempts($key, self::MAX_LOOKUPS_PER_HOUR)) {
            throw new InstructorInvitationException('throttled', 'تجاوزت حد البحث عن البريد خلال الساعة الأخيرة. حاول لاحقًا.', 429, ['retry_after' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 3600);
    }

    /**
     * available | instructor | other_role | disabled | deleted | ambiguous | guest_learner (no account, but a guest registration of THIS course
     * with the address holds a seat). The email column's collation is case-insensitive, so a plain `=` keeps its index.
     *
     * @return array{kind: string, user: ?User}
     */
    private function classifyEmail(string $email, ?int $courseId = null): array
    {
        $users = User::withTrashed()->where('email', $email)->limit(3)->get();
        if ($users->isEmpty()) {
            if ($courseId !== null && $this->isGuestLearner($email, $courseId)) {
                return ['kind' => 'guest_learner', 'user' => null];
            }

            return ['kind' => 'available', 'user' => null];
        }
        if ($users->count() > 1) {
            return ['kind' => 'ambiguous', 'user' => null];
        }

        $u = $users->first();

        return match (true) {
            $u->trashed() || $u->anonymized_at !== null          => ['kind' => 'deleted', 'user' => $u],
            ! $u->is_active                                      => ['kind' => 'disabled', 'user' => $u],
            in_array($u->role, Instructor::PUBLIC_ROLES, true)   => ['kind' => 'instructor', 'user' => $u],
            default                                              => ['kind' => 'other_role', 'user' => $u],
        };
    }

    /** A guest registration (no account yet) of this course with this address that grants access today: the person is a learner here. */
    private function isGuestLearner(string $email, int $courseId): bool
    {
        return Registration::query()
            ->where('course_id', $courseId)
            ->whereNull('user_id')
            ->where('email', $email)
            ->whereIn('status', RegistrationStatus::activeEnrollment())
            ->exists();
    }

    /** @return array{id: ?int, user_id: int, name: string, email: string} */
    private function instructorOf(User $user): array
    {
        $profile = Instructor::query()->where('user_id', $user->id)->first();

        return ['id' => $profile?->id, 'user_id' => $user->id, 'name' => (string) ($profile?->name ?: $user->name), 'email' => (string) $user->email];
    }

    // ── 1. Invite ────────────────────────────────────────────────────────────

    /**
     * @return array{invitation: InstructorCourseInvitation, created: bool, mail_queued: bool, mail_state: string}  mail_state: queued | skipped (the
     *         mail settings hold this type back) | failed
     *
     * @throws InstructorInvitationException  course_unavailable | course_has_instructor | course_not_draft | instructor_exists | email_has_open_invitation |
     *                                        throttled | account_needs_review (the review invitation is in the context)
     */
    public function invite(Course $course, string $rawEmail, User $actor): array
    {
        $email = self::normalizeEmail($rawEmail);
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InstructorInvitationException('invalid_email', 'البريد الإلكتروني غير صالح.', 422);
        }

        $queue = null;

        // retried (3 attempts) on a rare InnoDB deadlock: everything in here is rolled back with the attempt, and the only outside effects
        // (the queued message, the rate-limit hits) happen after the commit
        $result = DB::transaction(function () use ($course, $email, $actor, &$queue) {
            $queue = null;
            $locked = Course::query()->lockForUpdate()->find($course->id);   // a deleted course is not found
            if (! $locked) {
                throw new InstructorInvitationException('course_unavailable', 'الدورة غير موجودة أو حُذفت.', 404);
            }
            if ($locked->instructor_id) {
                throw new InstructorInvitationException('course_has_instructor', 'للدورة مدرب معيّن بالفعل. أزله أولًا إن كنت تريد دعوة مدرب آخر.', 409);
            }
            if ($locked->status !== 'draft') {
                throw new InstructorInvitationException('course_not_draft', 'تُرسل دعوة المدرب لدورة في حالة مسودة فقط. احفظ الدورة كمسودة ثم أرسل الدعوة؛ وتبقى مسودة حتى يعتمد الفريق نشرها.', 409);
            }

            $open = InstructorCourseInvitation::query()->where('course_id', $locked->id)->whereNotNull('open_course_id')->lockForUpdate()->first();
            if ($open && $open->email === $email) {
                if ($open->state === InstructorCourseInvitation::PENDING && $open->isExpired()) {
                    // the link for this very address ran out: pressing «invite» again renews it (a fresh link, below, after this commit)
                    return ['invitation' => $open, 'created' => false, 'review' => false, 'renew' => true];
                }

                // pressed twice (or two requests at once): the first one stored the invitation and queued the message
                return ['invitation' => $open, 'created' => false, 'review' => $open->state === InstructorCourseInvitation::NEEDS_REVIEW];
            }

            $other = InstructorCourseInvitation::query()->where('open_email', $email)->where('course_id', '!=', $locked->id)->lockForUpdate()->first();
            if ($other) {
                if ($other->state === InstructorCourseInvitation::PENDING && $other->isExpired()) {
                    $this->close($other, 'expired', $actor);   // a dead link must not keep the address away from a new one
                } else {
                    // no panel of the other invitation: only where it is (the course), never who started it or its state
                    $otherCourse = Course::withTrashed()->whereKey($other->course_id)->first(['id', 'title']);
                    throw new InstructorInvitationException('email_has_open_invitation', 'توجد دعوة مفتوحة لهذا البريد على دورة أخرى. أكملها أو ألغها أولًا.', 409, [
                        'course' => $otherCourse ? ['id' => $otherCourse->id, 'title' => (string) $otherCourse->title] : null,
                    ]);
                }
            }

            $this->assertRecipientBudget($actor, $email);

            $class = $this->classifyEmail($email, $locked->id);
            if ($class['kind'] === 'instructor') {
                throw new InstructorInvitationException('instructor_exists', 'هذا البريد لمدرب موجود على المنصة؛ اخترْه من قائمة المدربين بدل الدعوة.', 409, [
                    'instructor' => $this->instructorOf($class['user']),
                ]);
            }

            if ($class['kind'] === 'available') {
                $this->assertEmailMayBeMailed($email);
            }

            if ($open) {
                $this->close($open, 'replaced', $actor);   // a different email for the same course: the earlier invitation is withdrawn
            }

            if ($class['kind'] !== 'available') {
                $inv = $this->store($locked, $email, $actor, InstructorCourseInvitation::NEEDS_REVIEW, $this->reviewReason($class['kind']), $class['user']);
                $this->audit('instructor_invitation.needs_review', $inv, $locked, $actor, ['reason' => $inv->review_reason, 'account_id' => $class['user']?->id, 'account_role' => $class['user']?->role]);

                return ['invitation' => $inv, 'created' => true, 'review' => true];
            }

            [$inv, $token] = $this->storePending($locked, $email, $actor);
            $queue = [$inv->id, $token, $actor->id];
            $this->audit('instructor_invitation.created', $inv, $locked, $actor, ['invitation_id' => $inv->id]);

            return ['invitation' => $inv, 'created' => true, 'review' => false];
        }, 3);

        if ($result['renew'] ?? false) {
            return $this->renewExpired($course, $result['invitation'], $actor);
        }

        if ($result['review']) {
            throw new InstructorInvitationException('account_needs_review', 'هذا البريد يخص حسابًا قائمًا، فلم تُرسل دعوة. عُرض للمراجعة ولم يتغير الحساب.', 409, [
                'invitation' => $this->panel($result['invitation'], $actor),
                'created'    => $result['created'],
            ]);
        }

        $mail = $queue !== null ? $this->queueMail(...$queue) : 'queued';

        return ['invitation' => $result['invitation']->fresh(), 'created' => $result['created'], 'renewed' => false, 'mail_queued' => $mail === 'queued', 'mail_state' => $mail];
    }

    /**
     * «Invite» pressed again for the same address whose link EXPIRED: it goes through the resend path (a fresh link and 72 hours, the old
     * link dies, the same throttles and the paused-mail rule). When that cannot be done right now the answer is `invitation_expired` with the
     * reason, so the screen can say the link ran out and why it was not renewed.
     *
     * @return array{invitation: InstructorCourseInvitation, created: bool, renewed: bool, mail_queued: bool, mail_state: string}
     *
     * @throws InstructorInvitationException
     */
    private function renewExpired(Course $course, InstructorCourseInvitation $expired, User $actor): array
    {
        try {
            $r = $this->resend($course, $expired, $actor);
        } catch (InstructorInvitationException $e) {
            if (! in_array($e->reason, ['throttled', 'mail_paused'], true)) {
                throw $e;   // needs_review / unavailable: the outcome the resend itself explains
            }

            throw new InstructorInvitationException('invitation_expired', 'انتهت صلاحية الدعوة السابقة لهذا البريد ولم يمكن تجديدها الآن: '.$e->getMessage(), $e->httpStatus, [
                'reason'     => $e->reason,
                'invitation' => $this->panel($expired->fresh(), $actor),
            ] + array_intersect_key($e->context, ['retry_after' => true]));
        }

        return ['invitation' => $r['invitation'], 'created' => false, 'renewed' => true, 'mail_queued' => $r['mail_queued'], 'mail_state' => $r['mail_state']];
    }

    // ── 2. Send a fresh link ─────────────────────────────────────────────────

    /**
     * Rotates the token (the previous link stops working) and sends a new message. Only a pending invitation (also an expired one) is sent
     * again; one that was completed, cancelled or is under review is refused. Rate limited so a double click or a retry sends once.
     *
     * @return array{invitation: InstructorCourseInvitation, mail_queued: bool, mail_state: string}
     *
     * @throws InstructorInvitationException
     */
    public function resend(Course $course, InstructorCourseInvitation $invitation, User $actor): array
    {
        $queue = null;
        $review = null;

        $inv = DB::transaction(function () use ($course, $invitation, $actor, &$queue, &$review) {
            $queue = null;
            $review = null;
            $locked = Course::query()->lockForUpdate()->find($course->id);
            $inv = InstructorCourseInvitation::query()->lockForUpdate()->find($invitation->id);
            if (! $inv || (int) $inv->course_id !== (int) $course->id) {
                throw new InstructorInvitationException('not_found', 'الدعوة غير موجودة.', 404);
            }

            match ($inv->state) {
                InstructorCourseInvitation::COMPLETED    => throw new InstructorInvitationException('already_completed', 'اكتملت الدعوة بالفعل؛ لا حاجة لرابط جديد.', 409),
                InstructorCourseInvitation::CANCELLED    => throw new InstructorInvitationException('cancelled', 'أُلغيت هذه الدعوة؛ أنشئ دعوة جديدة.', 409),
                InstructorCourseInvitation::NEEDS_REVIEW => throw new InstructorInvitationException('needs_review', 'هذه الدعوة تنتظر المراجعة ولا تُرسل رسالة قبل ذلك.', 409),
                default => null,
            };

            if (! $locked) {
                $this->close($inv, 'course_deleted', $actor);
                $review = false;

                return $inv;
            }
            if ($locked->instructor_id) {
                $this->close($inv, 'instructor_changed', $actor);
                $review = false;

                return $inv;
            }
            if ($locked->status !== 'draft') {
                $this->close($inv, 'not_draft', $actor);
                $review = false;

                return $inv;
            }

            $class = $this->classifyEmail($inv->email, $locked->id);
            if ($class['kind'] !== 'available') {
                if ($class['kind'] === 'instructor') {
                    $this->close($inv, 'unavailable', $actor);
                    $review = false;

                    return $inv;
                }
                $this->toReview($inv, $this->reviewReason($class['kind']), $class['user'], 'resend');
                $review = true;

                return $inv;
            }

            // held back by the mail settings: refused BEFORE the link is rotated, so the link already sent keeps working and nothing is extended
            $decision = EmailDeliveryPolicy::decide(self::MAIL_TYPE, EmailDeliveryPolicy::resolveUser(null, $inv->email), false);
            if (! $decision['send']) {
                throw new InstructorInvitationException('mail_paused', 'الإرسال موقوف من إعدادات البريد، فلم يُرسل رابط جديد ولم يتغير الرابط الحالي. أعد المحاولة بعد استئناف الإرسال.', 409, [
                    'invitation' => $this->panel($inv, $actor),
                ]);
            }

            // one send at a time: the clock of the last send is read under the invitation's lock, so a double click cannot slip two through
            $key = $this->limiterKey($inv->id);
            $wait = max(0, max(1, (int) config('instructor_invitations.resend_seconds', 60)) - ($inv->last_sent_at ? (int) abs($inv->last_sent_at->diffInSeconds(now(), true)) : PHP_INT_MAX));
            if ($wait > 0 || RateLimiter::tooManyAttempts($key, 1)) {
                throw new InstructorInvitationException('throttled', 'أُرسلت رسالة دعوة قبل قليل. انتظر قليلًا قبل إرسال رابط جديد.', 429, ['retry_after' => max($wait, RateLimiter::availableIn($key))]);
            }

            $this->assertEmailMayBeMailed($inv->email);

            $token = Str::random(64);
            $inv->forceFill([
                'token_hash'   => InstructorCourseInvitation::hashToken($token),
                'expires_at'   => now()->addHours($this->ttlHours()),
                'last_sent_at' => now(),
                'sent_by'      => $actor->id,
                'send_count'   => (int) $inv->send_count + 1,
            ])->save();

            $queue = [$inv->id, $token, $actor->id];
            $this->audit('instructor_invitation.resent', $inv, $locked, $actor, ['invitation_id' => $inv->id, 'send_count' => $inv->send_count]);

            return $inv;
        }, 3);

        if ($review === true) {
            throw new InstructorInvitationException('account_needs_review', 'ظهر حساب بهذا البريد، فلم تُرسل رسالة. عُرضت الدعوة للمراجعة ولم يتغير الحساب.', 409, ['invitation' => $this->panel($inv->fresh(), $actor)]);
        }
        if ($review === false) {
            throw new InstructorInvitationException('unavailable', 'لم تعد هذه الدعوة صالحة (الدورة حُذفت أو لم تعد مسودة أو أُسند لها مدرب أو أصبح البريد لمدرب موجود). أُغلقت الدعوة.', 409, ['invitation' => $this->panel($inv->fresh(), $actor)]);
        }

        $mail = $queue !== null ? $this->queueMail(...$queue) : 'queued';

        return ['invitation' => $inv->fresh(), 'mail_queued' => $mail === 'queued', 'mail_state' => $mail];
    }

    // ── 3. Cancel ────────────────────────────────────────────────────────────

    /** @throws InstructorInvitationException */
    public function cancel(Course $course, InstructorCourseInvitation $invitation, User $actor): InstructorCourseInvitation
    {
        return DB::transaction(function () use ($course, $invitation, $actor) {
            Course::query()->withTrashed()->lockForUpdate()->find($course->id);
            $inv = InstructorCourseInvitation::query()->lockForUpdate()->find($invitation->id);
            if (! $inv || (int) $inv->course_id !== (int) $course->id) {
                throw new InstructorInvitationException('not_found', 'الدعوة غير موجودة.', 404);
            }
            if ($inv->state === InstructorCourseInvitation::COMPLETED) {
                throw new InstructorInvitationException('already_completed', 'اكتملت الدعوة وأُنشئ الحساب؛ لا يمكن إلغاؤها.', 409);
            }
            if ($inv->state === InstructorCourseInvitation::CANCELLED) {
                throw new InstructorInvitationException('cancelled', 'هذه الدعوة ملغاة بالفعل.', 409);
            }

            $this->close($inv, 'staff', $actor);
            $this->audit('instructor_invitation.cancelled', $inv, null, $actor, ['invitation_id' => $inv->id, 'reason' => 'staff']);

            return $inv->fresh();
        });
    }

    /**
     * Called by the Course model when the course is deleted or gets an instructor: its open invitation (pending or under review) is
     * cancelled, so the old link can never change the assignment. Never throws into the course write that triggered it.
     *
     * @return int how many invitations were closed
     */
    public function closeOpenForCourse(int $courseId, string $reason): int
    {
        try {
            $closed = 0;
            DB::transaction(function () use ($courseId, $reason, &$closed) {
                $rows = InstructorCourseInvitation::query()->where('course_id', $courseId)->whereNotNull('open_course_id')->lockForUpdate()->get();
                foreach ($rows as $inv) {
                    $this->close($inv, $reason, null);
                    $this->audit('instructor_invitation.cancelled', $inv, null, null, ['invitation_id' => $inv->id, 'reason' => $reason]);
                    $closed++;
                }
            });

            return $closed;
        } catch (Throwable $e) {
            Log::error('Instructor invitation could not be closed with its course', ['course_id' => $courseId, 'reason' => $reason, 'error' => $e->getMessage()]);

            return 0;
        }
    }

    // ── 4. The invited person ────────────────────────────────────────────────

    /**
     * What the public page may show for a link: whether it can still be used and, only then, the course name and a masked email.
     *
     * @return array<string, mixed>
     */
    public function inspect(string $token): array
    {
        $inv = $this->find($token);
        $state = $inv ? $this->linkState($inv) : 'unavailable';
        if ($state !== 'valid') {
            return ['state' => $state];
        }

        $course = Course::query()->find($inv->course_id);

        return [
            'state'           => 'valid',
            'course_title'    => (string) $course->title,
            'email_masked'    => self::maskEmail($inv->email),
            'expires_at'      => $inv->expires_at?->toIso8601String(),
            'required_fields' => self::REQUIRED_FIELDS,
            'optional_fields' => self::OPTIONAL_FIELDS,
            'limits'          => self::LIMITS,
        ];
    }

    /** valid | expired | used | cancelled | unavailable — decided without any lock, so it can answer a wrong link cheaply. */
    private function linkState(InstructorCourseInvitation $inv): string
    {
        if ($inv->state === InstructorCourseInvitation::COMPLETED) {
            return 'used';
        }
        if ($inv->state === InstructorCourseInvitation::CANCELLED) {
            return 'cancelled';
        }
        if ($inv->state !== InstructorCourseInvitation::PENDING) {
            return 'unavailable';   // under review: no link was ever sent for it
        }
        if ($inv->isExpired()) {
            return 'expired';
        }

        $course = Course::query()->find($inv->course_id);
        if (! $course || $course->instructor_id || $course->status !== 'draft') {
            return 'unavailable';
        }
        if (! $this->inviterMayStillInvite($inv)) {
            return 'unavailable';
        }
        if ($this->classifyEmail($inv->email, $course->id)['kind'] !== 'available') {
            return 'unavailable';
        }

        return 'valid';
    }

    /**
     * Creates the account (role instructor, active, email verified), the Instructor profile and the course assignment in ONE transaction,
     * and burns the link. The course stays whatever it was (a draft). Nothing is created when the link is unusable, or when an account with
     * the email exists by now (the invitation then goes to `needs_review`).
     *
     * @param  array{name: string, title: string, bio: string, country_code: string, city: string, timezone: string, password: string}  $data
     * @return array{user: User, instructor: Instructor, course: Course}
     *
     * @throws InstructorInvitationException  unavailable | expired | used | cancelled | needs_review
     */
    public function accept(string $token, array $data, ?UploadedFile $image = null): array
    {
        $peek = $this->find($token);
        $early = $peek ? $this->linkState($peek) : 'unavailable';
        if ($early !== 'valid' && $early !== 'unavailable') {
            throw $this->refusal($early);
        }
        if (! $peek) {
            throw $this->refusal('unavailable');
        }

        $avatarPath = $image !== null ? AvatarService::store($image) : null;

        try {
            $outcome = DB::transaction(function () use ($peek, $token, $data, $avatarPath) {
                // the same lock order everywhere (course, then invitation), so accept and the staff actions can never deadlock
                $course = Course::withTrashed()->lockForUpdate()->find($peek->course_id);
                $inv = InstructorCourseInvitation::query()->lockForUpdate()->find($peek->id);

                if (! $inv || ! hash_equals((string) $inv->token_hash, InstructorCourseInvitation::hashToken($token))) {
                    return ['refused' => 'unavailable'];   // the link was replaced while we waited
                }
                $state = $inv->state === InstructorCourseInvitation::PENDING && $inv->isExpired() ? 'expired' : match ($inv->state) {
                    InstructorCourseInvitation::COMPLETED => 'used',
                    InstructorCourseInvitation::CANCELLED => 'cancelled',
                    InstructorCourseInvitation::PENDING   => 'valid',
                    default                               => 'unavailable',
                };
                if ($state !== 'valid') {
                    return ['refused' => $state];
                }

                if (! $course || $course->trashed()) {
                    $this->close($inv, 'course_deleted', null);
                    $this->audit('instructor_invitation.cancelled', $inv, null, null, ['invitation_id' => $inv->id, 'reason' => 'course_deleted', 'seen_at' => 'accept']);

                    return ['refused' => 'unavailable'];
                }
                if ($course->instructor_id) {
                    $this->close($inv, 'instructor_changed', null);
                    $this->audit('instructor_invitation.cancelled', $inv, $course, null, ['invitation_id' => $inv->id, 'reason' => 'instructor_changed', 'seen_at' => 'accept']);

                    return ['refused' => 'unavailable'];
                }

                if ($course->status !== 'draft') {
                    $this->close($inv, 'not_draft', null);
                    $this->audit('instructor_invitation.cancelled', $inv, $course, null, ['invitation_id' => $inv->id, 'reason' => 'not_draft', 'seen_at' => 'accept']);

                    return ['refused' => 'unavailable'];
                }

                // the authority of whoever sent it is checked NOW, not when the link was sent: a revoked permission, a disabled or removed account
                if (! $this->inviterMayStillInvite($inv)) {
                    $this->close($inv, 'inviter_revoked', null);
                    $this->audit('instructor_invitation.cancelled', $inv, $course, null, ['invitation_id' => $inv->id, 'reason' => 'inviter_revoked', 'seen_at' => 'accept']);

                    return ['refused' => 'unavailable'];
                }

                $class = $this->classifyEmail($inv->email, $course->id);
                if ($class['kind'] !== 'available') {
                    $this->toReview($inv, $class['kind'] === 'ambiguous' ? 'ambiguous' : ($class['kind'] === 'guest_learner' ? 'enrolled_as_learner' : 'account_appeared'), $class['user'], 'accept');

                    return ['refused' => 'needs_review'];
                }

                try {
                    $user = new User();
                    $user->forceFill([
                        'name'                 => $data['name'],
                        'email'                => $inv->email,
                        'password'             => Hash::make($data['password']),
                        'role'                 => 'instructor',
                        'is_active'            => true,
                        'must_change_password' => false,
                        'email_verified_at'    => now(),   // opening the emailed link proves they control the mailbox
                        'avatar'               => $avatarPath,
                        // where they are: the program mail and screens show times in this zone (they just confirmed it on the form)
                        'country_code'         => strtoupper((string) $data['country_code']),
                        'city'                 => $data['city'],
                        'timezone'             => $data['timezone'],
                        'timezone_confirmed_at' => now(),
                        // what was agreed to and when, exactly as a self-registration records it (the form required both)
                        'terms_accepted_at'    => now(),
                        'terms_version'        => (string) config('legal.documents_version'),
                        'age_confirmed_at'     => now(),
                    ])->save();
                } catch (UniqueConstraintViolationException) {
                    // another request created an account with this email between our check and the insert
                    $this->toReview($inv, 'account_appeared', $this->classifyEmail($inv->email)['user'], 'accept');

                    return ['refused' => 'needs_review'];
                }

                $instructor = Instructor::query()->create([
                    'user_id' => $user->id,
                    'name'    => $data['name'],
                    'title'   => $data['title'],
                    'bio'     => $data['bio'],
                ]);

                // closed BEFORE the course is written, so the model's «instructor chosen» hook finds nothing left to cancel
                $inv->forceFill([
                    'state'          => InstructorCourseInvitation::COMPLETED,
                    'completed_at'   => now(),
                    'user_id'        => $user->id,
                    'instructor_id'  => $instructor->id,
                    'open_course_id' => null,
                    'open_email'     => null,
                ])->save();

                // through the model, so GuardsInstructorAssignment still runs
                $course->update(['instructor_id' => $instructor->id, 'assigned_by' => $inv->sent_by ?? $inv->created_by]);

                AuditLogService::log(
                    'instructor_invitation.accepted', 'InstructorCourseInvitation', $inv->id, $course->title,
                    ['state' => 'pending'], ['state' => 'completed', 'user_id' => $user->id, 'instructor_id' => $instructor->id, 'email_verified' => true],
                    ['via' => 'invitation', 'course_id' => $course->id, 'invited_by' => $inv->created_by, 'sent_by' => $inv->sent_by, 'course_status' => $course->status],
                );
                AuditLogService::log('email_verified', 'User', $user->id, $user->name, null, null, ['via' => 'instructor_invitation']);

                return ['done' => true, 'user' => $user, 'instructor' => $instructor, 'course' => $course, 'invitation' => $inv];
            });
        } catch (Throwable $e) {
            $this->discard($avatarPath);
            throw $e;
        }

        if (isset($outcome['refused'])) {
            $this->discard($avatarPath);
            throw $this->refusal($outcome['refused']);
        }

        $this->afterAccepted($outcome['invitation'], $outcome['course'], $outcome['instructor'], $outcome['user']);

        return ['user' => $outcome['user'], 'instructor' => $outcome['instructor'], 'course' => $outcome['course']];
    }

    /** After the commit: the usual «instructor assigned» event, and ONE notice to the staff member who sent the invitation. Never fails the accept. */
    private function afterAccepted(InstructorCourseInvitation $inv, Course $course, Instructor $instructor, User $user): void
    {
        $senderId = (int) ($inv->sent_by ?? $inv->created_by ?? 0);

        try {
            event(new InstructorAssignedEvent($course->fresh(), $instructor, $senderId));
        } catch (Throwable $e) {
            Log::error('Instructor invitation: the assignment event failed', ['invitation_id' => $inv->id, 'error' => $e->getMessage()]);
        }

        // The program journey: the new instructor now has the program and its schedule (idempotent with the Course model's own hook).
        try {
            ProgramLifecycle::dispatchCourseChanged($course->fresh() ?? $course, ProgramLifecycle::CAUSE_INSTRUCTOR);
        } catch (Throwable $e) {
            Log::error('Instructor invitation: the program journey hook failed', ['invitation_id' => $inv->id, 'error' => $e->getMessage()]);
        }

        try {
            $sender = $senderId > 0 ? User::query()->find($senderId) : null;
            if ($sender !== null && $sender->is_active) {
                $url = app(EffectivePageAccessService::class)->canAccess($sender, 'lms.programs') ? '/dashboard/admin/programs' : null;
                NotificationService::instructorInvitationCompleted($sender->id, $inv->id, $course->id, (string) $course->title, (string) $user->name, $url);
            }
        } catch (Throwable $e) {
            Log::error('Instructor invitation: the staff notice failed', ['invitation_id' => $inv->id, 'error' => $e->getMessage()]);
        }
    }

    private function refusal(string $state): InstructorInvitationException
    {
        return match ($state) {
            'expired'      => new InstructorInvitationException('expired', 'انتهت صلاحية رابط الدعوة. اطلب من فريق البرامج رابطًا جديدًا.', 410),
            'used'         => new InstructorInvitationException('used', 'استُخدم رابط الدعوة هذا من قبل. إذا أكملته فسجّل الدخول، وإلا اطلب رابطًا جديدًا.', 410),
            'cancelled'    => new InstructorInvitationException('cancelled', 'أُلغيت هذه الدعوة. تواصل مع فريق البرامج.', 410),
            'needs_review' => new InstructorInvitationException('needs_review', 'تعذّر إكمال هذه الدعوة الآن وتحتاج إلى مراجعة من فريق البرامج. لم يُنشأ حساب ولم يتغير شيء.', 409),
            default        => new InstructorInvitationException('unavailable', 'رابط الدعوة غير صالح أو لم يعد متاحًا. اطلب من فريق البرامج رابطًا جديدًا.', 410),
        };
    }

    // ── Internals ────────────────────────────────────────────────────────────

    private function find(string $token): ?InstructorCourseInvitation
    {
        return $token === '' ? null : InstructorCourseInvitation::query()->where('token_hash', InstructorCourseInvitation::hashToken($token))->first();
    }

    private function ttlHours(): int
    {
        return max(1, (int) config('instructor_invitations.ttl_hours', 72));
    }

    private function limiterKey(int $invitationId): string
    {
        return 'instructor-invitation:'.$invitationId;
    }

    private function emailLimiterKey(string $email): string
    {
        return 'instructor-invitation-email:'.sha1(self::limiterEmail($email));
    }

    /** @throws InstructorInvitationException one address is not mailed more than N times an hour, whichever invitation they belong to */
    private function assertEmailMayBeMailed(string $email): void
    {
        $key = $this->emailLimiterKey($email);
        if (RateLimiter::tooManyAttempts($key, max(1, (int) config('instructor_invitations.max_per_email_per_hour', 4)))) {
            throw new InstructorInvitationException('throttled', 'أُرسلت إلى هذا البريد عدة دعوات خلال الساعة الأخيرة. انتظر قبل إرسال دعوة جديدة.', 429, ['retry_after' => RateLimiter::availableIn($key)]);
        }
    }

    /** Counted only for a message that REALLY went into the queue (not one the settings held back, not one that failed to queue). */
    private function hit(InstructorCourseInvitation $inv): void
    {
        RateLimiter::hit($this->limiterKey($inv->id), max(1, (int) config('instructor_invitations.resend_seconds', 60)));
        RateLimiter::hit($this->emailLimiterKey($inv->email), 3600);
    }

    /**
     * One person starts invitations to at most N DIFFERENT addresses an hour: an invitation that was replaced or cancelled still counts, so
     * cycling addresses cannot get round it. The same address again is not a new recipient.
     *
     * @throws InstructorInvitationException throttled
     */
    private function assertRecipientBudget(User $actor, string $email): void
    {
        $since = now()->subHour();
        $recent = InstructorCourseInvitation::query()
            ->where('created_by', $actor->id)->where('created_at', '>=', $since)->where('email', '!=', $email);

        if ((clone $recent)->distinct()->count('email') >= self::MAX_DISTINCT_RECIPIENTS_PER_HOUR) {
            $oldest = (clone $recent)->min('created_at');
            $retry = $oldest ? max(1, 3600 - (int) abs(\Illuminate\Support\Carbon::parse($oldest)->diffInSeconds(now(), true))) : 3600;

            throw new InstructorInvitationException('throttled', 'بدأت دعوات لعدد كبير من العناوين المختلفة خلال الساعة الأخيرة. انتظر قبل دعوة عنوان جديد.', 429, ['retry_after' => $retry]);
        }
    }

    /** The sender (sent_by, else created_by) must still exist, be active, and be allowed to invite instructors RIGHT NOW. */
    private function inviterMayStillInvite(InstructorCourseInvitation $inv): bool
    {
        $id = $inv->sent_by ?? $inv->created_by;
        $user = $id ? User::withTrashed()->find($id) : null;

        return $user !== null && ! $user->trashed() && (bool) $user->is_active && self::canManage($user);
    }

    private function reviewReason(string $kind): string
    {
        return match ($kind) {
            'disabled', 'deleted', 'ambiguous' => $kind,
            'guest_learner'                    => 'enrolled_as_learner',
            default                            => 'other_role',
        };
    }

    /** @return array{0: InstructorCourseInvitation, 1: string} the invitation and the PLAIN token (which exists nowhere else) */
    private function storePending(Course $course, string $email, User $actor): array
    {
        $token = Str::random(64);
        $inv = $this->insert($course, $email, $actor, InstructorCourseInvitation::PENDING, null, null, $token);

        return [$inv, $token];
    }

    private function store(Course $course, string $email, User $actor, string $state, ?string $reason, ?User $account): InstructorCourseInvitation
    {
        // under review no link exists: the hash is of a random value nobody was ever given
        return $this->insert($course, $email, $actor, $state, $reason, $account, Str::random(64));
    }

    private function insert(Course $course, string $email, User $actor, string $state, ?string $reason, ?User $account, string $token): InstructorCourseInvitation
    {
        try {
            return InstructorCourseInvitation::query()->create([
                'course_id'      => $course->id,
                'email'          => $email,
                'token_hash'     => InstructorCourseInvitation::hashToken($token),
                'state'          => $state,
                'review_reason'  => $reason,
                'review_user_id' => $account?->id,
                'expires_at'     => now()->addHours($this->ttlHours()),
                'last_sent_at'   => $state === InstructorCourseInvitation::PENDING ? now() : null,
                'send_count'     => $state === InstructorCourseInvitation::PENDING ? 1 : 0,
                'created_by'     => $actor->id,
                'sent_by'        => $actor->id,
                'open_course_id' => $course->id,
                'open_email'     => $email,
            ]);
        } catch (UniqueConstraintViolationException) {
            // the database's own «one open invitation per course and per email» guard
            throw new InstructorInvitationException('email_has_open_invitation', 'توجد دعوة مفتوحة لهذه الدورة أو لهذا البريد. أعد تحميل الصفحة.', 409);
        }
    }

    /** Closes an open invitation for good: its link can never be used again, and the course and the email are free for a new one. */
    private function close(InstructorCourseInvitation $inv, string $reason, ?User $actor): void
    {
        $inv->forceFill([
            'state'          => InstructorCourseInvitation::CANCELLED,
            'cancel_reason'  => $reason,
            'cancelled_at'   => now(),
            'cancelled_by'   => $actor?->id,
            'open_course_id' => null,
            'open_email'     => null,
        ])->save();
    }

    /** An invitation that cannot proceed because a person must look at an account: no message, no change to the account. */
    private function toReview(InstructorCourseInvitation $inv, string $reason, ?User $account, string $seenAt): void
    {
        $inv->forceFill([
            'state'          => InstructorCourseInvitation::NEEDS_REVIEW,
            'review_reason'  => $reason,
            'review_user_id' => $account?->id,
        ])->save();

        $this->audit('instructor_invitation.needs_review', $inv, null, null, ['invitation_id' => $inv->id, 'reason' => $reason, 'account_id' => $account?->id, 'seen_at' => $seenAt]);
    }

    /** Audit entries name the invitation, the course and who acted; they never contain the token, its hash or the link. */
    private function audit(string $action, InstructorCourseInvitation $inv, ?Course $course, ?User $actor, array $extra = []): void
    {
        $title = $course?->title ?? Course::withTrashed()->whereKey($inv->course_id)->value('title');

        AuditLogService::log(
            $action, 'InstructorCourseInvitation', $inv->id, $title,
            null, ['state' => $inv->state, 'email_masked' => self::maskEmail($inv->email)],
            ['by' => $actor?->id, 'course_id' => $inv->course_id] + $extra,
        );
    }

    private function discard(?string $path): void
    {
        if ($path !== null) {
            Storage::disk('public')->delete($path);
        }
    }

    /** The span the message states: the window THIS link really has (its own expires_at), not whatever the configuration says now. */
    private function validityHours(InstructorCourseInvitation $inv): int
    {
        $from = $inv->last_sent_at ?? $inv->created_at;
        $minutes = max(1, (int) $from->diffInMinutes($inv->expires_at, true));

        return max(1, (int) round($minutes / 60));
    }

    /** Queued AFTER the commit, so a rolled-back creation never sends anything; the token travels only inside the message. */
    private function queueMail(int $invitationId, string $token, int $actorId): string
    {
        $result = 'queued';
        DB::afterCommit(function () use ($invitationId, $token, $actorId, &$result) {
            try {
                $result = $this->dispatchMail($invitationId, $token, $actorId);
            } catch (Throwable $e) {
                // the queue (or the log table) threw: the invitation stays, the answer says the message was NOT queued, and an immediate
                // resend is not held back by a send that never happened
                Log::error('Instructor invitation email could not be queued', ['invitation_id' => $invitationId, 'error' => $e->getMessage()]);
                $result = 'failed';
                $this->clearSendClock($invitationId, true);
            }
        });

        return $result;
    }

    /** @return string queued | skipped | failed */
    private function dispatchMail(int $invitationId, string $token, int $actorId): string
    {
        $inv = InstructorCourseInvitation::query()->find($invitationId);
        $course = $inv ? Course::query()->find($inv->course_id) : null;
        if (! $inv || ! $course || $inv->state !== InstructorCourseInvitation::PENDING) {
            return 'failed';
        }

        // what the message says about the program (kind, cover, excerpt, schedule) is built in one place, shared with the preview command
        $program = InstructorInvitationMailData::fromCourse($course);

        $logId = EmailService::dispatch(
            self::MAIL_TYPE,
            $inv->email,
            '',
            null,
            new InstructorCourseInvitationMail((string) $course->title, self::inviteUrl($token), $this->expiresText($this->validityHours($inv)), null, null, $program),
            InstructorCourseInvitationMail::subjectFor((string) $course->title, (string) $program['kind_label']),
            // the log keeps who and what, never the link
            ['invitation_id' => $invitationId, 'course_id' => $course->id],
            ['triggered_by_user_id' => $actorId, 'related_course_id' => $course->id],
        );

        if ($logId === null) {
            Log::error('Instructor invitation email could not be queued', ['invitation_id' => $invitationId, 'course_id' => $course->id]);
            $this->clearSendClock($invitationId, true);

            return 'failed';
        }

        $inv->update(['email_log_id' => $logId]);
        $status = (string) NotificationLog::query()->whereKey($logId)->value('status');

        if (str_starts_with($status, 'skipped')) {
            // the mail settings (the central pause) held this type back: recorded, nothing sent, nothing counted against the limits
            $this->clearSendClock($invitationId, false);

            return 'skipped';
        }
        if ($status === 'failed') {
            $this->clearSendClock($invitationId, false);

            return 'failed';
        }

        $this->hit($inv);

        return 'queued';
    }

    /** Nothing was really sent: the «sent just now» clock is cleared (a resend right away is allowed); optionally the stale log link too. */
    private function clearSendClock(int $invitationId, bool $dropLog): void
    {
        $fill = ['last_sent_at' => null] + ($dropLog ? ['email_log_id' => null] : []);
        InstructorCourseInvitation::query()->whereKey($invitationId)->update($fill);
    }
}
