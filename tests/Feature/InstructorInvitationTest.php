<?php

namespace Tests\Feature;

use App\Events\InstructorAssignedEvent;
use App\Jobs\SendLoggedEmailJob;
use App\Models\AmbassadorApplication;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\EmailSetting;
use App\Models\Instructor;
use App\Models\InstructorCourseInvitation;
use App\Models\NotificationLog;
use App\Models\PlatformNotification;
use App\Models\User;
use App\Services\AmbassadorProfileService;
use App\Services\InstructorInvitationService;
use App\Support\EmailNotificationTypes;
use App\Support\Permissions;
use App\Support\PublicIntakePaths;
use Database\Seeders\ImpersonatePermissionSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\GrantsTicketReviewPermissions;
use Tests\TestCase;

/**
 * «دعوة مدرب جديد» from the course create / edit page: staff invite a NEW instructor to a draft course by email; the person opens the
 * link, completes their profile and password, and ends up an active, email-verified instructor assigned to that course.
 *
 * All addresses are fake (example.test / emc.test); mail goes to a fake queue and is only RENDERED by the tests, never sent.
 */
class InstructorInvitationTest extends TestCase
{
    use GrantsTicketReviewPermissions;
    use RefreshDatabase;

    private const MANAGE = 'instructor_invitations.manage';

    private const AMBASSADOR = 'ambassadors.activate_account';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class, ImpersonatePermissionSeeder::class]);
        Queue::fake([SendLoggedEmailJob::class]);
        Storage::fake('public');
    }

    // ── Fixtures ─────────────────────────────────────────────────────────────

    private function user(string $role = 'student', array $over = []): User
    {
        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subDay()], $over));
    }

    /** A programs-side member who may invite instructors (the permission granted to them the way the owner does it in the UI). */
    private function staff(string $role = 'programs_manager'): User
    {
        $u = $this->user($role);
        $this->assignPermission($u, self::MANAGE, 'allow');

        return $u->fresh();
    }

    private function draft(array $over = []): Course
    {
        return Course::factory()->create(array_merge(['status' => 'draft', 'instructor_id' => null, 'title' => 'التسويق الرقمي'], $over));
    }

    private function existingInstructor(string $email = 'old.instructor@example.test'): array
    {
        $user = $this->user('instructor', ['email' => $email, 'name' => 'مدرب قديم']);
        $inst = Instructor::query()->create(['user_id' => $user->id, 'name' => 'مدرب قديم', 'title' => 'تسويق', 'bio' => 'خبرة طويلة.']);

        return [$user, $inst];
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);

        return $this;
    }

    private function invite(Course $c, string $email = 'new.trainer@example.test', ?User $by = null)
    {
        return $this->as($by ?? $this->staff())->postJson("/api/admin/courses/{$c->id}/instructor-invitations", ['email' => $email]);
    }

    private function mails(): int
    {
        return Queue::pushed(SendLoggedEmailJob::class)->count();
    }

    /** The plain token, read the only place it exists: the rendered message. */
    private function tokenInLastMail(): string
    {
        $job = Queue::pushed(SendLoggedEmailJob::class)->last();
        $this->assertNotNull($job, 'a message was queued');
        $this->assertSame(1, preg_match('/#t=([A-Za-z0-9]{64})/', $job->mailable->render(), $m), 'the message carries the link');

        return $m[1];
    }

    private function accept(string $token, array $over = [], ?UploadedFile $image = null)
    {
        $this->app['auth']->forgetGuards();
        $data = array_merge([
            'token' => $token, 'name' => 'منى الخالدي', 'title' => 'خبيرة تسويق رقمي', 'bio' => 'عشر سنوات في التسويق الرقمي.',
            'country_code' => 'SA', 'city' => 'الرياض', 'timezone' => 'Asia/Riyadh',
            'password' => 'Str0ng-Pass-9', 'password_confirmation' => 'Str0ng-Pass-9', 'terms_accepted' => '1', 'age_confirmed' => '1',
        ], $over);
        if ($image !== null) {
            $data['image'] = $image;
        }

        return $this->post('/api/instructor-invitations/accept', $data, ['Accept' => 'application/json']);
    }

    private function inspect(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/instructor-invitations/inspect', ['token' => $token]);
    }

    /** Invite a fresh address on a fresh draft and return [course, token, invitation]. */
    private function pending(string $email = 'new.trainer@example.test', ?User $by = null): array
    {
        $c = $this->draft();
        $this->invite($c, $email, $by)->assertCreated();

        return [$c, $this->tokenInLastMail(), InstructorCourseInvitation::query()->where('course_id', $c->id)->firstOrFail()];
    }

    // ═══ 1. Invite ═══════════════════════════════════════════════════════════

    public function test_inviting_binds_the_invitation_to_the_saved_draft_and_sends_one_arabic_message_without_a_password(): void
    {
        $actor = $this->staff();
        $c = $this->draft();

        $r = $this->invite($c, 'New.Trainer@Example.test', $actor)->assertCreated()
            ->assertJsonPath('success', true)->assertJsonPath('created', true)->assertJsonPath('mail_queued', true)
            ->assertJsonPath('data.state', 'pending')->assertJsonPath('data.course_id', $c->id)
            ->assertJsonPath('data.email', 'new.trainer@example.test')->assertJsonPath('data.can.resend', true)->assertJsonPath('data.can.cancel', true)
            ->assertJsonPath('data.mail.state', 'queued');

        $inv = InstructorCourseInvitation::query()->firstOrFail();
        $this->assertSame($c->id, (int) $inv->course_id, 'bound to the saved draft');
        $this->assertSame('pending', $inv->state);
        $this->assertSame($actor->id, (int) $inv->created_by);
        $this->assertNull($c->fresh()->instructor_id, 'inviting assigns nobody yet');
        $this->assertSame('draft', $c->fresh()->status, 'inviting never publishes');
        $this->assertSame(0, User::query()->where('email', 'new.trainer@example.test')->count(), 'no account until the person completes the link');

        $this->assertSame(1, $this->mails());
        $job = Queue::pushed(SendLoggedEmailJob::class)->first();
        $this->assertSame('new.trainer@example.test', $job->toEmail);
        $html = $job->mailable->render();
        $this->assertStringContainsString('التسويق الرقمي', $html);
        $this->assertStringContainsString('أكمل ملفك التدريبي', $html);
        $this->assertStringContainsString('/instructor-invitation#t=', $html, 'the token travels in the URL fragment, never the query');
        $this->assertStringContainsString('72 ساعة', $html);
        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringNotContainsString('كلمة المرور المؤقتة', $html);
        $this->assertStringContainsString('دعوة من مركز EMC لتقديم دورة «التسويق الرقمي»', $job->mailable->envelope()->subject);

        // the response never carries the token or the link
        $this->assertStringNotContainsString($this->tokenInLastMail(), $r->getContent());
        $this->assertStringNotContainsString('token_hash', $r->getContent());

        $log = NotificationLog::query()->where('type', 'instructor_course_invitation')->firstOrFail();
        $this->assertSame($actor->id, (int) $log->triggered_by_user_id);
        $this->assertSame($c->id, (int) $log->related_course_id);
        $this->assertStringNotContainsString('#t=', json_encode($log->payload));
        $this->assertSame($log->id, (int) $inv->fresh()->email_log_id);

        $audit = AuditLog::query()->where('action', 'instructor_invitation.created')->firstOrFail();
        $this->assertSame($actor->id, (int) $audit->user_id);
    }

    public function test_the_plain_text_alternative_carries_the_same_invitation(): void
    {
        $this->invite($this->draft())->assertCreated();
        $job = Queue::pushed(SendLoggedEmailJob::class)->first();
        $mail = new \App\Mail\InstructorCourseInvitationMail('التسويق الرقمي', 'https://app.test/instructor-invitation#t=abc', '72 ساعة (3 أيام)', 'support@example.test', 'EMC Support');
        $text = view($mail->content()->text, $mail->viewData() + ['courseTitle' => 'التسويق الرقمي', 'inviteUrl' => 'https://app.test/instructor-invitation#t=abc', 'expiresText' => '72 ساعة (3 أيام)'])->render();

        $this->assertStringContainsString('التسويق الرقمي', $text);
        $this->assertStringContainsString('https://app.test/instructor-invitation#t=abc', $text);
        $this->assertStringContainsString('support@example.test', $text);
        $this->assertStringNotContainsString('<', $text);
        $this->assertNotNull($job->mailable->content()->text, 'the message ships a plain-text part');
    }

    public function test_only_the_hash_of_the_token_is_stored_and_the_token_is_in_no_table_or_log(): void
    {
        $logged = [];
        Log::listen(function ($m) use (&$logged) {
            $logged[] = $m->message.json_encode($m->context);
        });

        [$c, $token, $inv] = $this->pending();
        $this->assertSame(hash('sha256', $token), $inv->token_hash);

        $this->inspect($token)->assertOk();
        $this->accept($token)->assertOk();

        foreach (['instructor_course_invitations', 'courses', 'users', 'instructors', 'notification_logs', 'audit_logs', 'platform_notifications'] as $table) {
            $this->assertStringNotContainsString($token, json_encode(DB::table($table)->get()), "the token must not be stored in {$table}");
            $this->assertStringNotContainsString(hash('sha256', $token), $table === 'instructor_course_invitations' ? '' : json_encode(DB::table($table)->get()), "the token hash must not leak into {$table}");
        }
        $this->assertStringNotContainsString($token, implode("\n", $logged), 'the token must not reach the application log');
    }

    public function test_pressing_twice_creates_one_invitation_and_one_message(): void
    {
        $actor = $this->staff();
        $c = $this->draft();

        $this->invite($c, 'a@example.test', $actor)->assertCreated();
        $this->invite($c, 'A@Example.test', $actor)->assertOk()->assertJsonPath('created', false)->assertJsonPath('mail_queued', null);
        $this->invite($c, 'a@example.test', $this->staff('admin'))->assertOk()->assertJsonPath('created', false);

        $this->assertSame(1, InstructorCourseInvitation::query()->count());
        $this->assertSame(1, $this->mails());
    }

    public function test_a_different_email_for_the_same_course_replaces_the_open_invitation_and_its_link(): void
    {
        $actor = $this->staff();
        $c = $this->draft();
        $this->invite($c, 'first@example.test', $actor)->assertCreated();
        $first = $this->tokenInLastMail();

        $this->invite($c, 'second@example.test', $actor)->assertCreated();
        $second = $this->tokenInLastMail();

        $this->assertSame(2, InstructorCourseInvitation::query()->count());
        $this->assertSame(1, InstructorCourseInvitation::query()->whereNotNull('open_course_id')->count(), 'one open invitation per course');
        $this->inspect($first)->assertOk()->assertJsonPath('state', 'cancelled');
        $this->inspect($second)->assertOk()->assertJsonPath('state', 'valid');
        $this->accept($first)->assertStatus(410)->assertJsonPath('code', 'cancelled');
    }

    public function test_an_email_with_an_open_invitation_on_another_course_is_refused(): void
    {
        $actor = $this->staff();
        $this->invite($this->draft(), 'busy@example.test', $actor)->assertCreated();

        $this->invite($this->draft(['title' => 'دورة أخرى']), 'busy@example.test', $actor)
            ->assertStatus(409)->assertJsonPath('code', 'email_has_open_invitation')
            ->assertJsonPath('course.title', 'التسويق الرقمي')->assertJsonMissingPath('data')->assertJsonMissingPath('invitation');

        $this->assertSame(1, InstructorCourseInvitation::query()->count());
        $this->assertSame(1, $this->mails());
    }

    public function test_a_competing_duplicate_slipping_past_the_checks_is_stopped_by_the_database_guard(): void
    {
        $actor = $this->staff();
        $c = $this->draft();

        // another request inserts its open invitation for the same course in the instant between our check and our insert
        InstructorCourseInvitation::creating(function () use ($c) {
            DB::table('instructor_course_invitations')->insert([
                'course_id' => $c->id, 'email' => 'racer@example.test', 'token_hash' => str_repeat('a', 64), 'state' => 'pending',
                'expires_at' => now()->addDay(), 'send_count' => 1, 'open_course_id' => $c->id, 'open_email' => 'racer@example.test',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        try {
            $this->invite($c, 'late@example.test', $actor)->assertStatus(409)->assertJsonPath('code', 'email_has_open_invitation');
        } finally {
            InstructorCourseInvitation::flushEventListeners();
        }

        // (in this single-connection simulation the racer's row rolls back with our transaction; in production the winner has committed)
        $this->assertSame(0, InstructorCourseInvitation::query()->where('email', 'late@example.test')->count(), 'the loser stores nothing');
        $this->assertSame(0, $this->mails(), 'the loser sends nothing');
    }

    public function test_the_database_itself_allows_one_open_invitation_per_course_and_per_email(): void
    {
        $c1 = $this->draft();
        $c2 = $this->draft(['title' => 'دورة ثانية']);
        $row = fn (int $course, string $email, ?int $open = null, ?string $openEmail = null) => [
            'course_id' => $course, 'email' => $email, 'token_hash' => Str::random(64), 'state' => 'pending', 'expires_at' => now()->addDay(),
            'send_count' => 1, 'open_course_id' => $open, 'open_email' => $openEmail, 'created_at' => now(), 'updated_at' => now(),
        ];

        DB::table('instructor_course_invitations')->insert($row($c1->id, 'a@example.test', $c1->id, 'a@example.test'));
        // closed rows (NULL keys) are unlimited
        DB::table('instructor_course_invitations')->insert($row($c1->id, 'x@example.test'));
        DB::table('instructor_course_invitations')->insert($row($c1->id, 'y@example.test'));

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('instructor_course_invitations')->insert($row($c2->id, 'b@example.test', $c1->id, 'b@example.test'));
    }

    public function test_the_same_address_cannot_be_mailed_without_limit(): void
    {
        $actor = $this->staff();
        $c = $this->draft();
        config(['instructor_invitations.max_per_email_per_hour' => 2]);

        $this->invite($c, 'spam@example.test', $actor)->assertCreated();
        $inv = InstructorCourseInvitation::firstOrFail();
        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/cancel")->assertOk();
        $this->invite($c, 'spam@example.test', $actor)->assertCreated();
        $inv2 = InstructorCourseInvitation::query()->where('state', 'pending')->firstOrFail();
        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv2->id}/cancel")->assertOk();

        $r = $this->invite($c, 'spam@example.test', $actor)->assertStatus(429)->assertJsonPath('code', 'throttled');
        $this->assertNotNull($r->headers->get('Retry-After'));
        $this->assertSame(2, $this->mails());
    }

    // ═══ 2. What is behind an email ══════════════════════════════════════════

    public function test_the_lookup_tells_staff_what_is_behind_an_email_without_ever_naming_a_role(): void
    {
        $staff = $this->staff();
        $get = fn (string $email) => $this->as($staff)->postJson('/api/admin/instructor-invitations/lookup', ['email' => $email]);

        $get('nobody@example.test')->assertOk()->assertJsonPath('data.state', 'available');

        [$iu, $inst] = $this->existingInstructor();
        $get('old.instructor@example.test')->assertOk()->assertJsonPath('data.state', 'instructor')
            ->assertJsonPath('data.instructor.id', $inst->id)->assertJsonPath('data.instructor.user_id', $iu->id);

        $this->user('student', ['email' => 'student@example.test']);
        $this->user('student', ['email' => 'off@example.test', 'is_active' => false]);
        $this->user('student', ['email' => 'gone@example.test'])->delete();
        foreach (['student@example.test', 'off@example.test', 'gone@example.test'] as $email) {
            $r = $get($email)->assertOk()->assertJsonPath('data.state', 'needs_review');
            $this->assertSame(['state', 'message_ar'], array_keys($r->json('data')), 'only the state and a generic message');
            foreach (['student', 'role', 'disabled', 'deleted', 'other_role'] as $leak) {
                $this->assertStringNotContainsString($leak, strtolower($r->getContent()), "the answer must not reveal «{$leak}»");
            }
        }

        $openOn = $this->draft(['title' => 'عليها دعوة']);
        $this->invite($openOn, 'open@example.test', $staff)->assertCreated();
        $r = $get('open@example.test')->assertOk()->assertJsonPath('data.state', 'open_invitation')->assertJsonMissingPath('data.invitation')->assertJsonMissingPath('data.role');
        $this->assertSame(['state'], array_keys($r->json('data')), 'no panel, no course, no creator without a course to ask about');
        $this->assertStringNotContainsString('"role"', $r->getContent());

        $get('not-an-email')->assertStatus(422);
        $get('')->assertStatus(422);
        $get('a@localhost')->assertStatus(422);
        $get('a@nodot')->assertStatus(422);

        // the old GET form is gone
        $this->as($staff)->getJson('/api/admin/instructor-invitations/lookup?email=a@example.test')->assertStatus(405);
    }

    public function test_a_lookup_that_finds_an_account_leaves_an_audit_trace_with_a_masked_address_and_nothing_else(): void
    {
        $staff = $this->staff();
        $this->user('student', ['email' => 'traceable@example.test']);
        $this->existingInstructor();

        $this->as($staff)->postJson('/api/admin/instructor-invitations/lookup', ['email' => 'nobody@example.test'])->assertOk();
        $this->as($staff)->postJson('/api/admin/instructor-invitations/lookup', ['email' => 'old.instructor@example.test'])->assertOk();
        $this->assertSame(0, AuditLog::query()->where('action', 'instructor_invitation.lookup_hit')->count(), 'no account, or an instructor: nothing to trace');

        $this->as($staff)->postJson('/api/admin/instructor-invitations/lookup', ['email' => 'traceable@example.test'])->assertOk();
        $audit = AuditLog::query()->where('action', 'instructor_invitation.lookup_hit')->firstOrFail();
        $this->assertSame($staff->id, (int) $audit->user_id);
        $this->assertStringContainsString('t***@example.test', json_encode($audit->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('traceable@', json_encode($audit->toArray(), JSON_UNESCAPED_UNICODE));
    }

    public function test_a_person_may_look_up_at_most_sixty_addresses_an_hour(): void
    {
        $staff = $this->staff();
        for ($i = 0; $i < InstructorInvitationService::MAX_LOOKUPS_PER_HOUR; $i++) {
            $this->as($staff)->postJson('/api/admin/instructor-invitations/lookup', ['email' => "probe{$i}@example.test"])->assertOk();
        }

        $r = $this->as($staff)->postJson('/api/admin/instructor-invitations/lookup', ['email' => 'probe-last@example.test'])->assertStatus(429)->assertJsonPath('code', 'throttled');
        $this->assertNotNull($r->headers->get('Retry-After'));

        // another person has their own allowance, and the hour passing restores it
        $this->as($this->staff('admin'))->postJson('/api/admin/instructor-invitations/lookup', ['email' => 'probe-last@example.test'])->assertOk();
        $this->travel(61)->minutes();
        $this->as($staff)->postJson('/api/admin/instructor-invitations/lookup', ['email' => 'probe-last@example.test'])->assertOk();
    }

    public function test_the_account_behind_a_review_is_named_only_to_someone_who_may_open_the_users_list(): void
    {
        $student = $this->user('student', ['email' => 'review.me@example.test']);
        $c = $this->draft();
        $plain = $this->staff();

        $r = $this->invite($c, 'review.me@example.test', $plain)->assertStatus(409)->assertJsonPath('code', 'account_needs_review')
            ->assertJsonPath('data.review.reason', 'other_role')->assertJsonPath('data.review.reason_ar', InstructorInvitationService::REVIEW_LABELS['other_role']);
        $r->assertJsonMissingPath('data.review.account_role')->assertJsonMissingPath('data.review.account_id');
        $this->as($plain)->getJson("/api/admin/courses/{$c->id}/instructor-invitation")->assertJsonMissingPath('data.review.account_role')->assertJsonMissingPath('data.review.account_id');
        $this->assertStringNotContainsString('student', (string) $r->getContent());

        $viewer = $this->staff();
        $this->assignPermission($viewer, Permissions::VIEW_USERS, 'allow');
        $this->as($viewer)->getJson("/api/admin/courses/{$c->id}/instructor-invitation")
            ->assertJsonPath('data.review.account_role', 'student')->assertJsonPath('data.review.account_id', $student->id);
        $this->as($this->user('super_admin'))->getJson("/api/admin/courses/{$c->id}/instructor-invitation")->assertJsonPath('data.review.account_id', $student->id);
    }

    public function test_an_existing_instructor_is_not_invited_and_the_course_is_left_alone(): void
    {
        [, $inst] = $this->existingInstructor();
        $c = $this->draft();

        $this->invite($c, 'old.instructor@example.test')->assertStatus(409)->assertJsonPath('code', 'instructor_exists')->assertJsonPath('instructor.id', $inst->id);

        $this->assertSame(0, InstructorCourseInvitation::query()->count());
        $this->assertSame(0, $this->mails());
        $this->assertNull($c->fresh()->instructor_id);
    }

    public function test_an_account_with_another_role_is_shown_for_review_and_is_never_changed(): void
    {
        $student = $this->user('student', ['email' => 'student.person@example.test', 'name' => 'طالب']);   // (MariaDB's collation ignores case; SQLite does not)
        $before = $student->only(['role', 'name', 'is_active', 'password']) + ['verified' => $student->email_verified_at->toIso8601String()];
        $c = $this->draft();

        $r = $this->invite($c, 'Student.Person@Example.test')->assertStatus(409)->assertJsonPath('code', 'account_needs_review');
        $r->assertJsonPath('data.state', 'needs_review')->assertJsonPath('data.review.reason', 'other_role');

        $after = $student->fresh();
        $this->assertSame($before, $after->only(['role', 'name', 'is_active', 'password']) + ['verified' => $after->email_verified_at->toIso8601String()], 'the account is untouched');
        $this->assertSame('student', $student->fresh()->role);
        $this->assertSame(0, Instructor::query()->count());
        $this->assertSame(0, $this->mails(), 'no message goes to a person who already has an account');
        $inv = InstructorCourseInvitation::firstOrFail();
        $this->assertSame('needs_review', $inv->state);
        $this->assertSame($student->id, (int) $inv->review_user_id);
        $this->assertNull($c->fresh()->instructor_id);

        // review is final for a link: no resend, only cancel
        $actor = $this->staff();
        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/resend")->assertStatus(409)->assertJsonPath('code', 'needs_review');
        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/cancel")->assertOk()->assertJsonPath('data.state', 'cancelled');
        $this->assertSame('student', $student->fresh()->role);
    }

    public function test_a_disabled_or_deleted_account_is_shown_for_review_and_is_never_changed(): void
    {
        $off = $this->user('student', ['email' => 'off@example.test', 'is_active' => false]);
        $gone = $this->user('student', ['email' => 'gone@example.test']);
        $gone->delete();

        $this->invite($this->draft(), 'off@example.test')->assertStatus(409)->assertJsonPath('code', 'account_needs_review')->assertJsonPath('data.review.reason', 'disabled');
        $this->invite($this->draft(['title' => 'ثانية']), 'gone@example.test')->assertStatus(409)->assertJsonPath('code', 'account_needs_review')->assertJsonPath('data.review.reason', 'deleted');

        $this->assertFalse((bool) $off->fresh()->is_active, 'a disabled account is not re-enabled');
        $this->assertTrue(User::withTrashed()->find($gone->id)->trashed(), 'a deleted account is not restored');
        $this->assertSame(0, $this->mails());
        $this->assertSame(0, Instructor::query()->count());
    }

    public function test_a_course_that_already_has_an_instructor_or_is_deleted_cannot_be_invited_for(): void
    {
        [, $inst] = $this->existingInstructor();
        $taken = $this->draft(['instructor_id' => $inst->id]);
        $this->invite($taken)->assertStatus(409)->assertJsonPath('code', 'course_has_instructor');

        $gone = $this->draft(['title' => 'محذوفة']);
        $gone->delete();
        $this->as($this->staff())->postJson("/api/admin/courses/{$gone->id}/instructor-invitations", ['email' => 'x@example.test'])->assertNotFound();

        $this->assertSame(0, InstructorCourseInvitation::query()->count());
        $this->assertSame(0, $this->mails());
    }

    public function test_the_course_panel_shows_the_latest_invitation_or_nothing(): void
    {
        $staff = $this->staff();
        $c = $this->draft();
        $this->as($staff)->getJson("/api/admin/courses/{$c->id}/instructor-invitation")->assertOk()->assertJsonPath('data', null);

        $this->invite($c, 'p@example.test', $staff)->assertCreated();
        $this->as($staff)->getJson("/api/admin/courses/{$c->id}/instructor-invitation")->assertOk()
            ->assertJsonPath('data.state', 'pending')->assertJsonPath('data.email', 'p@example.test')->assertJsonPath('data.state_label_ar', 'بانتظار إكمال البيانات');
    }

    // ═══ 3. Resend and cancel ════════════════════════════════════════════════

    public function test_resending_invalidates_the_old_link_and_the_new_one_works(): void
    {
        $actor = $this->staff();
        [$c, $old, $inv] = $this->pending('r@example.test', $actor);

        // pressed again at once: held back
        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/resend")->assertStatus(429)->assertJsonPath('code', 'throttled');
        $this->assertSame(1, $this->mails());

        $this->travel(2)->minutes();
        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/resend")->assertOk()->assertJsonPath('mail_queued', true);
        $new = $this->tokenInLastMail();

        $this->assertNotSame($old, $new);
        $this->assertSame(2, $this->mails());
        $this->assertSame(2, (int) $inv->fresh()->send_count);
        $this->inspect($old)->assertOk()->assertJsonPath('state', 'unavailable');
        $this->accept($old)->assertStatus(410)->assertJsonPath('code', 'unavailable');
        $this->inspect($new)->assertOk()->assertJsonPath('state', 'valid');
        $this->accept($new)->assertOk();
        $this->assertSame(0, User::query()->where('email', 'r@example.test')->where('role', '!=', 'instructor')->count());
    }

    public function test_an_expired_link_is_refused_and_a_resend_gives_a_fresh_one(): void
    {
        $actor = $this->staff();
        [$c, $token, $inv] = $this->pending('e@example.test', $actor);

        $this->travel(73)->hours();
        $this->inspect($token)->assertOk()->assertJsonPath('state', 'expired')->assertJsonPath('success', false);
        $this->accept($token)->assertStatus(410)->assertJsonPath('code', 'expired');
        $this->assertSame(0, User::query()->where('email', 'e@example.test')->count(), 'nothing is created from an expired link');
        $this->assertNull($c->fresh()->instructor_id);
        $this->as($actor)->getJson("/api/admin/courses/{$c->id}/instructor-invitation")->assertJsonPath('data.state', 'expired')->assertJsonPath('data.can.resend', true);

        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/resend")->assertOk();
        $fresh = $this->tokenInLastMail();
        $this->accept($token)->assertStatus(410);
        $this->accept($fresh)->assertOk();
        $this->assertSame($c->fresh()->instructor_id, Instructor::firstOrFail()->id);
    }

    public function test_the_expired_invitation_of_an_address_does_not_block_a_new_invitation_elsewhere(): void
    {
        $actor = $this->staff();
        $this->pending('reuse@example.test', $actor);
        $this->travel(73)->hours();

        $other = $this->draft(['title' => 'دورة ثانية']);
        $this->invite($other, 'reuse@example.test', $actor)->assertCreated();
        $this->assertSame(1, InstructorCourseInvitation::query()->whereNotNull('open_email')->count());
    }

    public function test_cancelling_kills_the_link_and_frees_the_course_for_a_new_invitation(): void
    {
        $actor = $this->staff();
        [$c, $token, $inv] = $this->pending('c@example.test', $actor);

        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/cancel")->assertOk()
            ->assertJsonPath('data.state', 'cancelled')->assertJsonPath('data.can.cancel', false)->assertJsonPath('data.can.resend', false);
        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/cancel")->assertStatus(409)->assertJsonPath('code', 'cancelled');
        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/resend")->assertStatus(409)->assertJsonPath('code', 'cancelled');

        $this->inspect($token)->assertOk()->assertJsonPath('state', 'cancelled');
        $this->accept($token)->assertStatus(410)->assertJsonPath('code', 'cancelled');
        $this->assertSame(0, User::query()->where('email', 'c@example.test')->count());

        $audit = AuditLog::query()->where('action', 'instructor_invitation.cancelled')->firstOrFail();
        $this->assertSame($actor->id, (int) $audit->user_id);

        $this->invite($c, 'c@example.test', $actor)->assertCreated();   // the same course and email can be invited again
        $this->assertSame(2, InstructorCourseInvitation::query()->count());
    }

    public function test_an_invitation_of_another_course_cannot_be_resent_or_cancelled_through_this_course(): void
    {
        $actor = $this->staff();
        [, , $inv] = $this->pending('x@example.test', $actor);
        $other = $this->draft(['title' => 'أخرى']);

        $this->as($actor)->postJson("/api/admin/courses/{$other->id}/instructor-invitations/{$inv->id}/cancel")->assertNotFound();
        $this->as($actor)->postJson("/api/admin/courses/{$other->id}/instructor-invitations/{$inv->id}/resend")->assertNotFound();
        $this->assertSame('pending', $inv->fresh()->state);
    }

    public function test_the_delivery_state_of_the_message_is_shown_apart_from_the_invitation_state(): void
    {
        $actor = $this->staff();
        [$c, , $inv] = $this->pending('m@example.test', $actor);
        $show = fn () => $this->as($actor)->getJson("/api/admin/courses/{$c->id}/instructor-invitation")->json('data.mail.state');

        $this->assertSame('queued', $show());
        NotificationLog::query()->whereKey($inv->fresh()->email_log_id)->update(['status' => 'sent', 'sent_at' => now()]);
        $this->assertSame('sent', $show());
        NotificationLog::query()->whereKey($inv->fresh()->email_log_id)->update(['status' => 'failed', 'failed_at' => now()]);
        $this->assertSame('failed', $show());
        $this->as($actor)->getJson("/api/admin/courses/{$c->id}/instructor-invitation")->assertJsonPath('data.state', 'pending');
    }

    public function test_a_message_the_central_pause_holds_back_is_recorded_and_can_be_sent_again(): void
    {
        $actor = $this->staff();
        EmailSetting::query()->updateOrCreate(['key' => 'instructor_course_invitation'], ['enabled' => true, 'paused' => true]);
        $c = $this->draft();

        $this->invite($c, 'paused@example.test', $actor)->assertCreated();
        $this->assertSame(0, $this->mails(), 'nothing is queued while the type is paused');
        $this->as($actor)->getJson("/api/admin/courses/{$c->id}/instructor-invitation")->assertJsonPath('data.mail.state', 'skipped');

        EmailSetting::query()->where('key', 'instructor_course_invitation')->update(['paused' => false]);
        $inv = InstructorCourseInvitation::firstOrFail();
        $this->travel(2)->minutes();
        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/resend")->assertOk();
        $this->assertSame(1, $this->mails());
    }

    // ═══ 4. The invited person completes the link ════════════════════════════

    public function test_the_public_page_learns_only_what_it_needs_from_a_valid_link(): void
    {
        [, $token] = $this->pending('Visible.Person@example.test');

        $r = $this->inspect($token)->assertOk()->assertJsonPath('success', true)->assertJsonPath('state', 'valid')
            ->assertJsonPath('course_title', 'التسويق الرقمي')->assertJsonPath('email_masked', 'v***@example.test');
        $r->assertJsonPath('required_fields', ['name', 'title', 'bio', 'country_code', 'city', 'timezone', 'password', 'password_confirmation', 'terms_accepted', 'age_confirmed'])->assertJsonPath('optional_fields', ['image']);
        $this->assertStringNotContainsString('visible.person', $r->getContent(), 'the full address is not shown');

        $this->inspect('0123456789')->assertOk()->assertJsonPath('success', false)->assertJsonPath('state', 'unavailable')
            ->assertJsonMissingPath('course_title')->assertJsonMissingPath('email_masked');
        $this->inspect(Str::random(64))->assertOk()->assertJsonPath('state', 'unavailable');
        $this->postJson('/api/instructor-invitations/inspect', [])->assertStatus(422);
    }

    public function test_completing_the_link_creates_a_verified_active_instructor_assigned_to_the_still_draft_course(): void
    {
        Event::fake([InstructorAssignedEvent::class]);
        $actor = $this->staff();
        [$c, $token, $inv] = $this->pending('Done.Person@example.test', $actor);
        $this->assertSame(0, PlatformNotification::query()->where('type', 'instructor_invitation_completed')->count());

        $r = $this->accept($token, [], UploadedFile::fake()->image('me.jpg', 300, 300))->assertOk()->assertJsonPath('success', true);
        $this->assertStringEndsWith('/login', (string) $r->json('login_url'));
        $this->assertStringNotContainsString($token, $r->getContent());

        $user = User::query()->where('email', 'done.person@example.test')->firstOrFail();
        $this->assertSame('instructor', $user->role);
        $this->assertTrue((bool) $user->is_active);
        $this->assertNotNull($user->email_verified_at, 'opening the emailed link verifies the mailbox');
        $this->assertFalse((bool) $user->must_change_password);
        $this->assertSame('منى الخالدي', $user->name);
        $this->assertTrue(Hash::check('Str0ng-Pass-9', $user->password), 'the person chose their own password');
        $this->assertNotNull($user->avatar);
        Storage::disk('public')->assertExists($user->avatar);

        $instructor = Instructor::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('خبيرة تسويق رقمي', $instructor->title);
        $this->assertSame('عشر سنوات في التسويق الرقمي.', $instructor->bio);
        $this->assertSame('منى الخالدي', $instructor->name);
        // where they are: stored on the account, and the zone counts as confirmed (they chose it on the form)
        $this->assertSame('SA', $user->country_code);
        $this->assertSame('الرياض', $user->city);
        $this->assertSame('Asia/Riyadh', $user->timezone);
        $this->assertNotNull($user->timezone_confirmed_at);

        $course = $c->fresh();
        $this->assertSame($instructor->id, (int) $course->instructor_id, 'the course is linked');
        $this->assertSame($actor->id, (int) $course->assigned_by);
        $this->assertSame('draft', $course->status, 'completing the invitation never publishes the course');

        $inv = $inv->fresh();
        $this->assertSame('completed', $inv->state);
        $this->assertSame($user->id, (int) $inv->user_id);
        $this->assertSame($instructor->id, (int) $inv->instructor_id);
        $this->assertNull($inv->open_course_id);
        $this->assertNull($inv->open_email);
        $this->assertNotNull($inv->completed_at);

        Event::assertDispatched(InstructorAssignedEvent::class, fn ($e) => $e->course->id === $c->id && $e->instructor->id === $instructor->id);
        $this->assertTrue(AuditLog::query()->where('action', 'instructor_invitation.accepted')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'email_verified')->where('entity_id', $user->id)->exists());

        // staff panel + the person can sign in with the password they chose
        $this->as($actor)->getJson("/api/admin/courses/{$c->id}/instructor-invitation")->assertJsonPath('data.state', 'completed');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/auth/login', ['email' => 'done.person@example.test', 'password' => 'Str0ng-Pass-9'])->assertOk();
    }

    public function test_completing_works_without_a_photo(): void
    {
        [$c, $token] = $this->pending('nophoto@example.test');

        $this->accept($token)->assertOk();

        $user = User::query()->where('email', 'nophoto@example.test')->firstOrFail();
        $this->assertNull($user->avatar);
        $this->assertSame($c->fresh()->instructor_id, Instructor::query()->where('user_id', $user->id)->value('id'));
    }

    public function test_the_staff_member_who_sent_the_invitation_gets_one_notice_when_it_is_completed(): void
    {
        $actor = $this->staff();
        [, $token, $inv] = $this->pending('notice@example.test', $actor);

        $this->accept($token)->assertOk();

        $rows = PlatformNotification::query()->where('type', 'instructor_invitation_completed')->get();
        $this->assertCount(1, $rows);
        $this->assertSame($actor->id, (int) $rows->first()->user_id);
        $this->assertStringContainsString('التسويق الرقمي', $rows->first()->message);

        $this->accept($token)->assertStatus(410);   // used
        $this->assertSame(1, PlatformNotification::query()->where('type', 'instructor_invitation_completed')->count(), 'a used link notifies nobody again');
    }

    public function test_a_link_can_be_used_only_once(): void
    {
        [, $token] = $this->pending('once@example.test');

        $this->accept($token)->assertOk();
        $this->accept($token, ['name' => 'شخص آخر'])->assertStatus(410)->assertJsonPath('code', 'used');
        $this->inspect($token)->assertOk()->assertJsonPath('state', 'used');

        $this->assertSame(1, User::query()->where('email', 'once@example.test')->count());
        $this->assertSame(1, Instructor::query()->count());
        $this->assertSame('منى الخالدي', User::query()->where('email', 'once@example.test')->value('name'), 'the second attempt changed nothing');
    }

    public function test_the_form_is_validated_and_nothing_is_created_on_a_bad_form(): void
    {
        [$c, $token] = $this->pending('v@example.test');

        $this->accept($token, ['name' => ''])->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['name']]);
        $this->accept($token, ['title' => ''])->assertStatus(422)->assertJsonStructure(['errors' => ['title']]);
        $this->accept($token, ['bio' => ''])->assertStatus(422)->assertJsonStructure(['errors' => ['bio']]);
        $this->accept($token, ['bio' => str_repeat('ب', 2001)])->assertStatus(422)->assertJsonStructure(['errors' => ['bio']]);
        $this->accept($token, ['password' => 'short', 'password_confirmation' => 'short'])->assertStatus(422)->assertJsonStructure(['errors' => ['password']]);
        $this->accept($token, ['password_confirmation' => 'different-9'])->assertStatus(422)->assertJsonStructure(['errors' => ['password']]);
        $this->accept($token, [], UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'))->assertStatus(422)->assertJsonStructure(['errors' => ['image']]);
        $this->accept($token, [], UploadedFile::fake()->image('big.jpg')->size(4000))->assertStatus(422)->assertJsonStructure(['errors' => ['image']]);
        $this->accept($token, ['country_code' => ''])->assertStatus(422)->assertJsonStructure(['errors' => ['country_code']]);
        $this->accept($token, ['country_code' => 'SAU'])->assertStatus(422)->assertJsonStructure(['errors' => ['country_code']]);
        $this->accept($token, ['country_code' => '12'])->assertStatus(422)->assertJsonStructure(['errors' => ['country_code']]);
        $this->accept($token, ['city' => ''])->assertStatus(422)->assertJsonStructure(['errors' => ['city']]);
        $this->accept($token, ['timezone' => ''])->assertStatus(422)->assertJsonStructure(['errors' => ['timezone']]);
        $this->accept($token, ['timezone' => 'Mars/Olympus'])->assertStatus(422)->assertJsonStructure(['errors' => ['timezone']]);
        $this->accept('', [])->assertStatus(422);

        $this->assertSame(0, User::query()->where('email', 'v@example.test')->count());
        $this->assertSame(0, Instructor::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles(), 'no photo is kept from a refused form');
        $this->assertNull($c->fresh()->instructor_id);
        $this->inspect($token)->assertOk()->assertJsonPath('state', 'valid');   // the link is still usable after a bad form
    }

    public function test_markup_in_the_profile_is_stripped(): void
    {
        [, $token] = $this->pending('xss@example.test');

        $this->accept($token, ['name' => '<script>alert(1)</script>منى', 'bio' => '<b>نبذة</b> عن المدربة'])->assertOk();

        $this->assertSame('alert(1)منى', User::query()->where('email', 'xss@example.test')->value('name'));
        $this->assertSame('نبذة عن المدربة', Instructor::firstOrFail()->bio);
    }

    // ═══ 5. The invitation must never outlive the thing it was for ═══════════

    public function test_an_old_link_cannot_change_the_assignment_after_another_instructor_was_chosen(): void
    {
        [$c, $token, $inv] = $this->pending('late@example.test');
        [, $other] = $this->existingInstructor();

        $c->update(['instructor_id' => $other->id]);   // chosen through the course form / any path

        $this->assertSame('cancelled', $inv->fresh()->state);
        $this->assertSame('instructor_changed', $inv->fresh()->cancel_reason);
        $this->inspect($token)->assertOk()->assertJsonPath('state', 'cancelled');
        $this->accept($token)->assertStatus(410)->assertJsonPath('code', 'cancelled');
        $this->assertSame($other->id, (int) $c->fresh()->instructor_id, 'the chosen instructor is untouched');
        $this->assertSame(0, User::query()->where('email', 'late@example.test')->count());
        $this->assertSame(0, PlatformNotification::query()->where('type', 'instructor_invitation_completed')->count());
    }

    public function test_assigning_through_the_admin_endpoint_also_cancels_the_open_invitation(): void
    {
        [$c, $token, $inv] = $this->pending('api@example.test');
        [, $other] = $this->existingInstructor();

        $this->as($this->user('admin'))->postJson("/api/admin/courses/{$c->id}/assign-instructor", ['instructor_id' => $other->id]);

        $this->assertSame($other->id, (int) $c->fresh()->instructor_id);
        $this->assertSame('cancelled', $inv->fresh()->state);
        $this->accept($token)->assertStatus(410);
    }

    public function test_an_old_link_cannot_do_anything_after_the_draft_was_deleted(): void
    {
        [$c, $token, $inv] = $this->pending('del@example.test');

        $c->delete();

        $this->assertSame('cancelled', $inv->fresh()->state);
        $this->assertSame('course_deleted', $inv->fresh()->cancel_reason);
        $this->assertNull($inv->fresh()->open_course_id);
        $this->inspect($token)->assertOk()->assertJsonPath('state', 'cancelled');
        $this->accept($token)->assertStatus(410);
        $this->assertSame(0, User::query()->where('email', 'del@example.test')->count());
        $this->assertSame(0, Instructor::query()->count());
        $this->assertNull(Course::query()->find($c->id), 'the deleted course is not brought back');
    }

    public function test_deleting_the_draft_through_the_admin_endpoint_cancels_the_invitation(): void
    {
        [$c, $token, $inv] = $this->pending('del2@example.test');

        $this->as($this->user('admin'))->deleteJson("/api/admin/courses/{$c->id}");

        $this->assertSame('cancelled', $inv->fresh()->state);
        $this->accept($token)->assertStatus(410);
    }

    public function test_a_link_whose_course_vanished_without_the_hook_is_refused_and_closed(): void
    {
        [$c, $token, $inv] = $this->pending('quiet@example.test');

        // a raw soft delete, as a bulk query or another tool would do it: no model event fires
        DB::table('courses')->where('id', $c->id)->update(['deleted_at' => now()]);

        $this->inspect($token)->assertOk()->assertJsonPath('state', 'unavailable');
        $this->accept($token)->assertStatus(410)->assertJsonPath('code', 'unavailable');
        $this->assertSame('cancelled', $inv->fresh()->state);
        $this->assertSame(0, User::query()->where('email', 'quiet@example.test')->count());
    }

    public function test_a_link_whose_course_got_an_instructor_without_the_hook_is_refused_and_closed(): void
    {
        [$c, $token, $inv] = $this->pending('quiet2@example.test');
        [, $other] = $this->existingInstructor();

        DB::table('courses')->where('id', $c->id)->update(['instructor_id' => $other->id]);   // no model event

        $this->inspect($token)->assertOk()->assertJsonPath('state', 'unavailable');
        $this->accept($token)->assertStatus(410);
        $this->assertSame('cancelled', $inv->fresh()->state);
        $this->assertSame($other->id, (int) $c->fresh()->instructor_id);
        $this->assertSame(0, User::query()->where('email', 'quiet2@example.test')->count());
    }

    public function test_an_account_that_appears_with_the_same_email_while_waiting_sends_the_invitation_to_review_and_is_not_touched(): void
    {
        [$c, $token, $inv] = $this->pending('Same.Mail@example.test');
        $appeared = $this->user('student', ['email' => 'same.mail@example.test', 'name' => 'ظهر لاحقًا']);

        $this->inspect($token)->assertOk()->assertJsonPath('state', 'unavailable');
        $this->accept($token)->assertStatus(409)->assertJsonPath('code', 'needs_review');

        $this->assertSame('student', $appeared->fresh()->role, 'the account that appeared is never promoted');
        $this->assertSame('ظهر لاحقًا', $appeared->fresh()->name);
        $this->assertSame(1, User::query()->where('email', 'same.mail@example.test')->count());
        $this->assertSame(0, Instructor::query()->count());
        $this->assertNull($c->fresh()->instructor_id);
        $inv = $inv->fresh();
        $this->assertSame('needs_review', $inv->state);
        $this->assertSame('account_appeared', $inv->review_reason);
        $this->assertSame($appeared->id, (int) $inv->review_user_id);
        $this->assertSame([], Storage::disk('public')->allFiles());

        $this->as($this->staff())->getJson("/api/admin/courses/{$c->id}/instructor-invitation")->assertJsonPath('data.state', 'needs_review');
    }

    public function test_an_account_that_appears_before_a_resend_sends_it_to_review_instead_of_mailing(): void
    {
        $actor = $this->staff();
        [$c, , $inv] = $this->pending('rs@example.test', $actor);
        $this->user('student', ['email' => 'rs@example.test']);
        $this->travel(2)->minutes();

        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/resend")->assertStatus(409)->assertJsonPath('code', 'account_needs_review');

        $this->assertSame(1, $this->mails(), 'no second message');
        $this->assertSame('needs_review', $inv->fresh()->state);
    }

    public function test_creating_and_editing_courses_with_or_without_an_existing_instructor_through_the_real_endpoints_is_unchanged(): void
    {
        [, $inst] = $this->existingInstructor();
        $admin = $this->user('admin');

        // create as a draft with an existing instructor (the form's «اختر مدربًا موجودًا»)
        $with = $this->as($admin)->postJson('/api/admin/courses', ['title' => 'دورة بمدرب', 'status' => 'draft', 'instructor_id' => $inst->id])->assertSuccessful();
        $withId = (int) ($with->json('data.id') ?? Course::query()->where('title', 'دورة بمدرب')->value('id'));
        $this->assertSame($inst->id, (int) Course::findOrFail($withId)->instructor_id);
        $this->assertSame('draft', Course::findOrFail($withId)->status);

        // create as a draft without one
        $without = $this->as($admin)->postJson('/api/admin/courses', ['title' => 'دورة بلا مدرب', 'status' => 'draft'])->assertSuccessful();
        $withoutId = (int) ($without->json('data.id') ?? Course::query()->where('title', 'دورة بلا مدرب')->value('id'));
        $this->assertNull(Course::findOrFail($withoutId)->instructor_id);
        $this->assertSame('draft', Course::findOrFail($withoutId)->status);

        // edit both through PUT
        $this->as($admin)->putJson("/api/admin/courses/{$withId}", ['title' => 'عنوان جديد'])->assertSuccessful();
        $this->assertSame('عنوان جديد', Course::findOrFail($withId)->title);
        $this->assertSame($inst->id, (int) Course::findOrFail($withId)->instructor_id);
        $this->as($admin)->putJson("/api/admin/courses/{$withoutId}", ['instructor_id' => $inst->id])->assertSuccessful();
        $this->assertSame($inst->id, (int) Course::findOrFail($withoutId)->instructor_id);

        // and the older assign-instructor endpoint
        $c = $this->draft(['title' => 'ثالثة']);
        $this->as($admin)->postJson("/api/admin/courses/{$c->id}/assign-instructor", ['instructor_id' => $inst->id])->assertSuccessful();
        $this->assertSame($inst->id, (int) $c->fresh()->instructor_id);

        $this->assertSame(0, InstructorCourseInvitation::query()->count(), 'none of this touches an invitation');
        $this->assertSame(0, $this->mails());
    }

    public function test_the_draft_first_flow_creates_a_draft_through_the_endpoint_then_invites_and_the_course_stays_a_draft(): void
    {
        $admin = $this->user('admin');
        $this->assignPermission($admin, self::MANAGE, 'allow');

        $created = $this->as($admin)->postJson('/api/admin/courses', ['title' => 'مسودة أولًا', 'status' => 'draft'])->assertSuccessful();
        $id = (int) ($created->json('data.id') ?? Course::query()->where('title', 'مسودة أولًا')->value('id'));
        $this->assertSame('draft', Course::findOrFail($id)->status);

        $this->as($admin)->postJson("/api/admin/courses/{$id}/instructor-invitations", ['email' => 'draft.first@example.test'])->assertCreated()->assertJsonPath('data.state', 'pending');
        $this->assertSame(1, $this->mails());
        $this->assertSame('draft', Course::findOrFail($id)->status, 'inviting leaves it a draft');
        $this->assertNull(Course::findOrFail($id)->instructor_id);

        $token = $this->tokenInLastMail();
        $this->accept($token)->assertOk();
        $this->assertSame('draft', Course::findOrFail($id)->status, 'so does completing the invitation');
        $this->assertNotNull(Course::findOrFail($id)->instructor_id);
    }

    public function test_choosing_an_instructor_for_the_course_through_the_put_endpoint_closes_the_open_invitation(): void
    {
        [$c, $token, $inv] = $this->pending('put.closes@example.test');
        [, $inst] = $this->existingInstructor();

        $this->as($this->user('admin'))->putJson("/api/admin/courses/{$c->id}", ['instructor_id' => $inst->id])->assertSuccessful();

        $this->assertSame('cancelled', $inv->fresh()->state);
        $this->accept($token)->assertStatus(410)->assertJsonPath('code', 'cancelled');
    }

    // ═══ 6. Who may do this ══════════════════════════════════════════════════

    public function test_only_staff_with_the_permission_may_use_the_endpoints(): void
    {
        $c = $this->draft();
        [, , $inv] = $this->pending('perm@example.test');

        $routes = [
            ['POST', '/api/admin/instructor-invitations/lookup', ['email' => 'a@example.test']],
            ['POST', "/api/admin/courses/{$c->id}/instructor-invitations", ['email' => 'a@example.test']],
            ['GET',  "/api/admin/courses/{$c->id}/instructor-invitation"],
            ['POST', "/api/admin/courses/{$inv->course_id}/instructor-invitations/{$inv->id}/resend"],
            ['POST', "/api/admin/courses/{$inv->course_id}/instructor-invitations/{$inv->id}/cancel"],
        ];

        $ambassadorHolder = $this->user('hr_manager');
        $this->assignPermission($ambassadorHolder, self::AMBASSADOR, 'allow');
        $courseManagerWithout = $this->user('department_manager');   // may use the course screens, but was not given this permission
        $denied = $this->staff();
        $this->assignPermission($denied, self::MANAGE, 'deny');

        foreach ([$this->user('student'), $this->user('instructor'), $courseManagerWithout, $ambassadorHolder, $denied] as $who) {
            foreach ($routes as $route) {
                $this->as($who)->json($route[0], $route[1], $route[2] ?? [])->assertForbidden();
            }
        }
        foreach ($routes as $route) {
            $this->app['auth']->forgetGuards();
            $this->json($route[0], $route[1], $route[2] ?? [])->assertUnauthorized();
        }

        $this->assertSame(1, InstructorCourseInvitation::query()->count(), 'only the fixture invitation exists');
        $this->assertSame('pending', $inv->fresh()->state);
        $this->assertSame(1, $this->mails());
    }

    public function test_the_permission_alone_without_a_course_role_does_not_open_the_endpoints(): void
    {
        $hr = $this->user('hr_manager');
        $this->assignPermission($hr, self::MANAGE, 'allow');

        $this->as($hr)->postJson('/api/admin/instructor-invitations/lookup', ['email' => 'a@example.test'])->assertForbidden();
    }

    public function test_the_ambassador_permission_and_the_instructor_permission_do_not_grant_each_other(): void
    {
        $app = AmbassadorApplication::create([
            'uuid' => (string) Str::uuid(), 'status' => 'approved', 'is_draft' => false, 'full_name' => 'سفيرة', 'email' => 'amb@example.test',
            'mobile_phone' => '+31612345678', 'nationality' => 'يمني', 'gender' => 'female', 'country' => 'اليمن', 'city' => 'صنعاء',
            'university_name' => 'جامعة', 'faculty' => 'كلية', 'major' => 'تخصص', 'study_year' => 'الثالثة', 'motivation_why' => 'أ',
            'contribution_what' => 'ب', 'expected_gain' => 'ج', 'ambassador_status' => 'active',
        ]);
        $app->update(['ambassador_number' => AmbassadorProfileService::numberFor($app)]);

        // an instructor-inviter cannot activate an ambassador account
        $inviter = $this->staff('hr_manager');
        $this->as($inviter)->postJson("/api/admin/ambassador-applications/{$app->id}/invite-account")->assertForbidden();
        $this->assertSame(0, User::query()->where('email', 'amb@example.test')->count());

        // an ambassador-activator cannot invite instructors
        $activator = $this->user('hr_manager');
        $this->assignPermission($activator, self::AMBASSADOR, 'allow');
        $this->assertFalse(InstructorInvitationService::canManage($activator));
        $this->as($activator)->postJson("/api/admin/courses/{$this->draft()->id}/instructor-invitations", ['email' => 'z@example.test'])->assertForbidden();
        $this->assertFalse($activator->fresh()->hasPermission(self::MANAGE));
        $this->assertFalse($inviter->fresh()->hasPermission(self::AMBASSADOR));
        $this->assertSame(0, InstructorCourseInvitation::query()->count());
    }

    public function test_the_permission_is_registered_and_defaults_to_the_course_running_roles_only(): void
    {
        $this->assertContains(self::MANAGE, Permissions::all());
        $this->assertContains(self::MANAGE, Permissions::grouped()['courses_g']);
        $this->assertContains(self::MANAGE, Permissions::forRole('admin'));
        $this->assertContains(self::MANAGE, Permissions::forRole('programs_manager'));
        foreach (['hr_manager', 'department_manager', 'student', 'instructor', 'ambassador', 'finance_manager'] as $role) {
            $this->assertNotContains(self::MANAGE, Permissions::forRole($role), "{$role} does not get it by default");
        }
        $this->assertSame(1, DB::table('permissions')->where('name', self::MANAGE)->count());
        $this->assertNotContains(self::AMBASSADOR, Permissions::forRole('programs_manager'));

        $this->seed(RolePermissionSeeder::class);
        $pm = $this->user('programs_manager');
        $this->assertTrue(InstructorInvitationService::canManage($pm->fresh()), 'the default grant works with no per-user assignment');
        $this->assertFalse(InstructorInvitationService::canManage($this->user('hr_manager')));
        $this->assertTrue(InstructorInvitationService::canManage($this->user('super_admin')));
    }

    public function test_the_migration_adds_the_permission_grants_it_to_the_two_roles_and_is_reversible_and_idempotent(): void
    {
        $migration = require base_path('database/migrations/2026_12_10_000002_create_instructor_invitations_manage_permission.php');
        $pm = \App\Models\Role::query()->firstOrCreate(['name' => 'programs_manager'], ['display_name' => 'programs_manager', 'is_system' => true]);
        $admin = \App\Models\Role::query()->firstOrCreate(['name' => 'admin'], ['display_name' => 'admin', 'is_system' => true]);
        $hr = \App\Models\Role::query()->firstOrCreate(['name' => 'hr_manager'], ['display_name' => 'hr_manager', 'is_system' => true]);

        $migration->down();
        $this->assertSame(0, DB::table('permissions')->where('name', self::MANAGE)->count());

        $migration->up();
        $migration->up();   // idempotent
        $pid = DB::table('permissions')->where('name', self::MANAGE)->value('id');
        $this->assertNotNull($pid);
        $this->assertSame(1, DB::table('permissions')->where('name', self::MANAGE)->count());
        $this->assertSame('courses_g', DB::table('permissions')->where('id', $pid)->value('group'));
        $this->assertTrue($pm->permissions()->where('name', self::MANAGE)->exists());
        $this->assertTrue($admin->permissions()->where('name', self::MANAGE)->exists());
        $this->assertFalse($hr->permissions()->where('name', self::MANAGE)->exists(), 'nobody else gets it');

        $migration->down();
        $this->assertSame(0, DB::table('permissions')->where('name', self::MANAGE)->count());
        $this->assertFalse($pm->permissions()->where('name', self::MANAGE)->exists());
    }

    // ═══ 8. Round two: authority, draft, disclosure, flooding, pause, learners, consent ═══

    public function test_a_link_dies_when_the_person_who_sent_it_loses_the_authority_to_invite(): void
    {
        $cases = [
            'permission revoked'  => fn (User $u) => $this->assignPermission($u, self::MANAGE, 'deny'),
            'account deactivated' => fn (User $u) => $u->forceFill(['is_active' => false])->save(),
            'account deleted'     => fn (User $u) => $u->delete(),
            'moved to a student'  => fn (User $u) => $u->forceFill(['role' => 'student'])->save(),
        ];

        foreach ($cases as $label => $revoke) {
            $actor = $this->staff();
            $email = Str::slug($label).'@example.test';
            [$c, $token, $inv] = $this->pending($email, $actor);
            $this->inspect($token)->assertOk()->assertJsonPath('state', 'valid');

            $revoke($actor);

            $this->inspect($token)->assertOk()->assertJsonPath('state', 'unavailable');
            $this->accept($token)->assertStatus(410)->assertJsonPath('code', 'unavailable');
            $this->assertSame(0, User::query()->where('email', $email)->count(), "{$label}: no account");
            $this->assertNull($c->fresh()->instructor_id, "{$label}: the course is unchanged");
            $this->assertSame('cancelled', $inv->fresh()->state, $label);
            $this->assertSame('inviter_revoked', $inv->fresh()->cancel_reason, $label);
            $this->assertNull($inv->fresh()->open_course_id, $label);
        }

        $this->assertSame(0, Instructor::query()->count());
        $this->assertSame(0, PlatformNotification::query()->where('type', 'instructor_invitation_completed')->count());
    }

    public function test_the_authority_checked_is_that_of_whoever_sent_the_latest_link(): void
    {
        $creator = $this->staff();
        $resender = $this->staff('admin');
        [$c, , $inv] = $this->pending('relay@example.test', $creator);
        $this->travel(2)->minutes();
        $this->as($resender)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/resend")->assertOk();
        $token = $this->tokenInLastMail();

        $this->assignPermission($creator, self::MANAGE, 'deny');   // the creator no longer matters: the resender sent this link
        $this->inspect($token)->assertOk()->assertJsonPath('state', 'valid');

        $this->assignPermission($resender, self::MANAGE, 'deny');
        $this->accept($token)->assertStatus(410)->assertJsonPath('code', 'unavailable');
        $this->assertSame(0, User::query()->where('email', 'relay@example.test')->count());
    }

    public function test_only_a_draft_course_can_be_invited_for_and_a_published_one_voids_the_link(): void
    {
        $published = $this->draft(['status' => 'published', 'title' => 'منشورة']);
        $r = $this->invite($published)->assertStatus(409)->assertJsonPath('code', 'course_not_draft');
        $this->assertStringContainsString('مسودة', (string) $r->json('message'));
        $this->assertSame(0, InstructorCourseInvitation::query()->count());
        $this->assertSame(0, $this->mails());

        $actor = $this->staff();
        // published while the link was out, but by a bulk query that raises no model event: the link still refuses and closes itself
        [$c, $token, $inv] = $this->pending('draftonly@example.test', $actor);
        DB::table('courses')->where('id', $c->id)->update(['status' => 'published']);

        $this->inspect($token)->assertOk()->assertJsonPath('state', 'unavailable');
        $this->accept($token)->assertStatus(410)->assertJsonPath('code', 'unavailable');
        $this->assertSame(0, User::query()->where('email', 'draftonly@example.test')->count());
        $this->assertNull($c->fresh()->instructor_id);
        $this->assertSame('published', $c->fresh()->status);
        $this->assertSame('not_draft', $inv->fresh()->cancel_reason);

        // the same, noticed by a resend: the invitation is closed instead of mailing
        [$c2, , $inv2] = $this->pending('draftonly2@example.test', $actor);
        DB::table('courses')->where('id', $c2->id)->update(['status' => 'published']);
        $this->travel(2)->minutes();
        $this->as($actor)->postJson("/api/admin/courses/{$c2->id}/instructor-invitations/{$inv2->id}/resend")->assertStatus(409)->assertJsonPath('code', 'unavailable');
        $this->assertSame('cancelled', $inv2->fresh()->state);
        $this->assertSame(2, $this->mails(), 'only the two original messages');
    }

    public function test_one_person_cannot_start_invitations_to_more_than_thirty_different_addresses_an_hour(): void
    {
        $actor = $this->staff();
        $c = $this->draft();

        for ($i = 1; $i <= InstructorInvitationService::MAX_DISTINCT_RECIPIENTS_PER_HOUR; $i++) {
            $this->invite($c, "rcpt{$i}@example.test", $actor)->assertCreated();   // each replaces the previous one on the same course
        }
        $this->assertSame(1, InstructorCourseInvitation::query()->whereNotNull('open_course_id')->count());

        $r = $this->invite($c, 'rcpt-new@example.test', $actor)->assertStatus(429)->assertJsonPath('code', 'throttled');
        $this->assertNotNull($r->headers->get('Retry-After'));
        // the replaced ones still count, and the address already open is not a NEW recipient
        $this->invite($c, 'rcpt30@example.test', $actor)->assertOk()->assertJsonPath('created', false);
        // somebody else has their own allowance
        $this->invite($this->draft(['title' => 'ثانية']), 'rcpt-new@example.test', $this->staff('admin'))->assertCreated();

        $this->travel(61)->minutes();
        $this->invite($c, 'rcpt-after@example.test', $actor)->assertCreated();
    }

    public function test_spellings_of_one_mailbox_share_a_single_hourly_mail_limit(): void
    {
        $this->assertSame('ab@gmail.com', InstructorInvitationService::limiterEmail('A.B+news@Gmail.com'));
        $this->assertSame('ab@gmail.com', InstructorInvitationService::limiterEmail('a.b@googlemail.com'));
        $this->assertSame('a.b@example.test', InstructorInvitationService::limiterEmail('a.b+x@Example.test'), 'dots only vanish for gmail');
        $this->assertNotSame(InstructorInvitationService::limiterEmail('ab@example.test'), InstructorInvitationService::limiterEmail('a.b@example.test'));

        config(['instructor_invitations.max_per_email_per_hour' => 2]);
        $actor = $this->staff();
        $c = $this->draft();
        foreach (['a.b+one@gmail.com', 'ab@googlemail.com'] as $variant) {
            $this->invite($c, $variant, $actor)->assertCreated();
            $inv = InstructorCourseInvitation::query()->where('state', 'pending')->firstOrFail();
            $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/cancel")->assertOk();
        }

        $this->invite($c, 'A.B@gmail.com', $actor)->assertStatus(429)->assertJsonPath('code', 'throttled');
        $this->assertSame(2, $this->mails());
    }

    public function test_staff_email_validation_is_strict_and_wants_a_real_looking_domain(): void
    {
        $actor = $this->staff();
        $c = $this->draft();

        foreach (['a@localhost', 'a@nodot', 'a..b@example.test', 'a b@example.test', 'a@example..test', '@example.test', 'a@.example.test'] as $bad) {
            $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations", ['email' => $bad])->assertStatus(422);
        }
        $this->assertSame(0, InstructorCourseInvitation::query()->count());
        $this->invite($c, 'good.name+tag@sub.example.test', $actor)->assertCreated();
    }

    public function test_a_message_held_back_by_the_pause_is_reported_as_such_and_is_not_counted_against_the_limits(): void
    {
        $actor = $this->staff();
        EmailSetting::query()->updateOrCreate(['key' => 'instructor_course_invitation'], ['enabled' => true, 'paused' => true]);
        $c = $this->draft();

        $r = $this->invite($c, 'held@example.test', $actor)->assertCreated()
            ->assertJsonPath('mail_queued', false)->assertJsonPath('mail_state', 'skipped')->assertJsonPath('data.mail.state', 'skipped');
        $this->assertStringContainsString('الإرسال موقوف من إعدادات البريد', (string) $r->json('message'));
        $this->assertSame(0, $this->mails());
        $inv = InstructorCourseInvitation::firstOrFail();
        $this->assertNull($inv->fresh()->last_sent_at, 'nothing was sent');
        $key = 'instructor-invitation-email:'.sha1(InstructorInvitationService::limiterEmail('held@example.test'));
        $this->assertSame(0, \Illuminate\Support\Facades\RateLimiter::attempts($key), 'a held-back message does not use the hourly allowance');

        // resend while paused is refused BEFORE anything is rotated or extended
        $hash = $inv->token_hash;
        $expires = $inv->expires_at->toIso8601String();
        $count = (int) $inv->send_count;
        $this->travel(2)->minutes();
        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/resend")
            ->assertStatus(409)->assertJsonPath('code', 'mail_paused');
        $fresh = $inv->fresh();
        $this->assertSame($hash, $fresh->token_hash);
        $this->assertSame($expires, $fresh->expires_at->toIso8601String());
        $this->assertSame($count, (int) $fresh->send_count);
        $this->assertSame(0, $this->mails());

        EmailSetting::query()->where('key', 'instructor_course_invitation')->update(['paused' => false]);
        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/resend")->assertOk()
            ->assertJsonPath('mail_queued', true)->assertJsonPath('mail_state', 'queued');
        $this->assertSame(1, \Illuminate\Support\Facades\RateLimiter::attempts($key), 'a real send is counted once');
    }

    public function test_a_resend_while_paused_leaves_the_link_already_sent_working(): void
    {
        $actor = $this->staff();
        [$c, $token, $inv] = $this->pending('keep@example.test', $actor);
        EmailSetting::query()->updateOrCreate(['key' => 'instructor_course_invitation'], ['enabled' => true, 'paused' => true]);
        $this->travel(2)->minutes();

        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/resend")->assertStatus(409)->assertJsonPath('code', 'mail_paused');

        $this->inspect($token)->assertOk()->assertJsonPath('state', 'valid');
        $this->accept($token)->assertOk();
    }

    public function test_a_guest_registered_as_a_learner_in_the_course_is_sent_to_review_and_never_mailed(): void
    {
        $actor = $this->staff();
        $c = $this->draft();
        \App\Models\Registration::factory()->create(['course_id' => $c->id, 'user_id' => null, 'email' => 'guest.learner@example.test', 'status' => 'registered']);

        $this->invite($c, 'Guest.Learner@Example.test', $actor)->assertStatus(409)->assertJsonPath('code', 'account_needs_review')
            ->assertJsonPath('data.review.reason', 'enrolled_as_learner');

        $this->assertSame(0, $this->mails());
        $this->assertSame(0, User::query()->where('email', 'guest.learner@example.test')->count());
        $this->assertSame('needs_review', InstructorCourseInvitation::firstOrFail()->state);
        $this->assertLessThanOrEqual(24, strlen((string) InstructorCourseInvitation::firstOrFail()->review_reason), 'must fit the varchar(24) column');
    }

    public function test_a_guest_registration_that_does_not_hold_a_seat_or_belongs_to_another_course_does_not_block(): void
    {
        $actor = $this->staff();
        $c = $this->draft();
        $other = $this->draft(['title' => 'أخرى']);
        \App\Models\Registration::factory()->create(['course_id' => $c->id, 'user_id' => null, 'email' => 'cancelled.guest@example.test', 'status' => 'cancelled']);
        \App\Models\Registration::factory()->create(['course_id' => $other->id, 'user_id' => null, 'email' => 'elsewhere.guest@example.test', 'status' => 'registered']);

        $this->invite($c, 'cancelled.guest@example.test', $actor)->assertCreated();
        $this->invite($c, 'elsewhere.guest@example.test', $actor)->assertCreated();
        $this->assertSame(2, $this->mails());
    }

    public function test_a_guest_registration_made_while_the_link_waits_stops_the_accept(): void
    {
        [$c, $token, $inv] = $this->pending('later.guest@example.test');
        \App\Models\Registration::factory()->create(['course_id' => $c->id, 'user_id' => null, 'email' => 'later.guest@example.test', 'status' => 'payment_confirmed']);

        $this->inspect($token)->assertOk()->assertJsonPath('state', 'unavailable');
        $this->accept($token)->assertStatus(409)->assertJsonPath('code', 'needs_review');

        $this->assertSame(0, User::query()->where('email', 'later.guest@example.test')->count());
        $this->assertNull($c->fresh()->instructor_id);
        $this->assertSame('needs_review', $inv->fresh()->state);
        $this->assertSame('enrolled_as_learner', $inv->fresh()->review_reason);
    }

    public function test_the_accept_needs_both_confirmations_and_records_them_like_a_registration(): void
    {
        [$c, $token] = $this->pending('consent@example.test');

        $this->accept($token, ['terms_accepted' => ''])->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['terms_accepted']]);
        $this->accept($token, ['age_confirmed' => '0'])->assertStatus(422)->assertJsonStructure(['errors' => ['age_confirmed']]);
        $this->accept($token, ['terms_accepted' => '', 'age_confirmed' => ''])->assertStatus(422)->assertJsonStructure(['errors' => ['terms_accepted', 'age_confirmed']]);
        $this->assertSame(0, User::query()->where('email', 'consent@example.test')->count());
        $this->inspect($token)->assertOk()->assertJsonPath('state', 'valid');

        config(['legal.documents_version' => '2099-01-01']);
        $this->accept($token)->assertOk();

        $user = User::query()->where('email', 'consent@example.test')->firstOrFail();
        $this->assertNotNull($user->terms_accepted_at);
        $this->assertNotNull($user->age_confirmed_at);
        $this->assertSame('2099-01-01', $user->terms_version);
    }

    public function test_the_can_flags_follow_the_routes_role_gate_as_well_as_the_permission(): void
    {
        [, , $inv] = $this->pending('flags@example.test');
        $svc = app(InstructorInvitationService::class);

        $holdsButWrongRole = $this->user('hr_manager');
        $this->assignPermission($holdsButWrongRole, self::MANAGE, 'allow');
        $this->assertFalse(InstructorInvitationService::canManage($holdsButWrongRole));
        $this->assertSame(['resend' => false, 'cancel' => false], $svc->panel($inv, $holdsButWrongRole->fresh())['can']);

        $rightRoleNoPermission = $this->user('department_manager');
        $this->assertSame(['resend' => false, 'cancel' => false], $svc->panel($inv, $rightRoleNoPermission)['can']);
        $this->assertSame(['resend' => true, 'cancel' => true], $svc->panel($inv, $this->staff())['can']);
        $this->assertSame(['resend' => true, 'cancel' => true], $svc->panel($inv, $this->user('super_admin'))['can']);
        $this->assertSame(['resend' => false, 'cancel' => false], $svc->panel($inv, null)['can']);
    }

    public function test_the_permission_text_says_it_creates_an_instructor_account_for_any_email(): void
    {
        $row = DB::table('permissions')->where('name', self::MANAGE)->first();
        $this->assertStringContainsString('ANY email', (string) $row->description);
        if (property_exists($row, 'description_ar')) {
            $this->assertStringContainsString('أي بريد', (string) $row->description_ar);
            $this->assertStringContainsString('حسّاسة', (string) $row->description_ar);
        }
    }

    // ═══ 9. Round three ══════════════════════════════════════════════════════

    private function path(array $over = []): \App\Models\LearningPath
    {
        return \App\Models\LearningPath::create(array_merge([
            'title' => 'مسار '.Str::random(4), 'slug' => 'p-'.Str::lower(Str::random(8)), 'status' => 'draft', 'enrollment_open' => false, 'price' => 0, 'currency' => 'EUR',
            'duration' => 1, 'duration_unit' => 'weeks', 'language' => 'ar', 'level' => 'beginner', 'short_description' => 'x', 'full_description' => 'x',
        ], $over));
    }

    public function test_linking_a_draft_with_a_pending_invitation_to_a_path_that_has_an_instructor_closes_it(): void
    {
        [$c, $token, $inv] = $this->pending('lp.link@example.test');
        [, $inst] = $this->existingInstructor();
        $path = $this->path(['instructor_id' => $inst->id]);

        $this->as($this->user('admin'))->postJson("/api/admin/learning-paths/{$path->id}/courses", ['course_ids' => [$c->id]])->assertSuccessful();

        $this->assertSame($inst->id, (int) $c->fresh()->instructor_id, 'the course inherited the path instructor (a bulk update, no model event)');
        $this->assertSame('cancelled', $inv->fresh()->state);
        $this->assertSame('instructor_changed', $inv->fresh()->cancel_reason);
        $this->assertNull($inv->fresh()->open_course_id);
        $this->inspect($token)->assertOk()->assertJsonPath('state', 'cancelled');
        $this->accept($token)->assertStatus(410)->assertJsonPath('code', 'cancelled');
        $this->assertSame(0, User::query()->where('email', 'lp.link@example.test')->count());
    }

    public function test_linking_to_a_path_without_an_instructor_leaves_the_invitation_alone(): void
    {
        [$c, $token, $inv] = $this->pending('lp.none@example.test');
        $path = $this->path();

        $this->as($this->user('admin'))->postJson("/api/admin/learning-paths/{$path->id}/courses", ['course_ids' => [$c->id]])->assertSuccessful();

        $this->assertSame('pending', $inv->fresh()->state);
        $this->inspect($token)->assertOk()->assertJsonPath('state', 'valid');
    }

    public function test_a_path_instructor_change_closes_the_invitations_of_its_linked_courses(): void
    {
        [$c, $token, $inv] = $this->pending('lp.change@example.test');
        [, $inst] = $this->existingInstructor();
        $path = $this->path();
        $path->courses()->attach($c->id, ['sort_order' => 1]);

        $this->as($this->user('admin'))->putJson("/api/admin/learning-paths/{$path->id}", ['instructor_id' => $inst->id])->assertSuccessful();

        $this->assertSame($inst->id, (int) $c->fresh()->instructor_id);
        $this->assertSame('cancelled', $inv->fresh()->state);
        $this->assertSame('instructor_changed', $inv->fresh()->cancel_reason);
        $this->accept($token)->assertStatus(410)->assertJsonPath('code', 'cancelled');
        $this->assertSame(0, User::query()->where('email', 'lp.change@example.test')->count());
    }

    public function test_publishing_or_archiving_the_course_while_a_link_is_out_closes_the_invitation(): void
    {
        foreach (['published', 'archived'] as $status) {
            [$c, $token, $inv] = $this->pending("not.draft.{$status}@example.test");

            $c->update(['status' => $status]);

            $this->assertSame('cancelled', $inv->fresh()->state, $status);
            $this->assertSame('not_draft', $inv->fresh()->cancel_reason, $status);
            $this->assertNull($inv->fresh()->open_course_id, $status);
            $this->inspect($token)->assertOk()->assertJsonPath('state', 'cancelled');
            $this->accept($token)->assertStatus(410)->assertJsonPath('code', 'cancelled');
            $this->assertSame(0, User::query()->where('email', "not.draft.{$status}@example.test")->count());
        }

        // an ordinary edit that leaves it a draft does not touch the invitation
        [$d, , $keep] = $this->pending('stays.open@example.test');
        $d->update(['title' => 'عنوان آخر', 'status' => 'draft']);
        $this->assertSame('pending', $keep->fresh()->state);
    }

    public function test_publishing_through_the_admin_endpoint_closes_the_invitation(): void
    {
        [$c, , $inv] = $this->pending('publish.api@example.test');

        $this->as($this->user('admin'))->putJson("/api/admin/courses/{$c->id}", ['status' => 'published'])->assertSuccessful();

        $this->assertSame('published', $c->fresh()->status);
        $this->assertSame('cancelled', $inv->fresh()->state);
    }

    public function test_inviting_the_same_address_again_after_its_link_expired_renews_it_with_a_fresh_link(): void
    {
        $actor = $this->staff();
        [$c, $old, $inv] = $this->pending('renew@example.test', $actor);
        $this->travel(73)->hours();

        $r = $this->invite($c, 'Renew@Example.test', $actor)->assertOk()
            ->assertJsonPath('created', false)->assertJsonPath('renewed', true)->assertJsonPath('mail_queued', true)->assertJsonPath('mail_state', 'queued')
            ->assertJsonPath('data.state', 'pending')->assertJsonPath('data.id', $inv->id);
        $this->assertStringNotContainsString('لم تُرسل رسالة جديدة', (string) $r->json('message'));

        $this->assertSame(1, InstructorCourseInvitation::query()->count(), 'the same invitation, renewed');
        $this->assertSame(2, $this->mails());
        $new = $this->tokenInLastMail();
        $this->assertNotSame($old, $new);
        $this->assertTrue($inv->fresh()->expires_at->isFuture());
        $this->inspect($old)->assertOk()->assertJsonPath('state', 'unavailable');
        $this->inspect($new)->assertOk()->assertJsonPath('state', 'valid');
        $this->accept($new)->assertOk();
    }

    public function test_an_expired_invitation_that_cannot_be_renewed_now_says_so_with_the_reason(): void
    {
        $actor = $this->staff();

        // the mail type is paused: refused before anything is rotated
        [$c, $old, $inv] = $this->pending('expired.paused@example.test', $actor);
        $this->travel(73)->hours();
        EmailSetting::query()->updateOrCreate(['key' => 'instructor_course_invitation'], ['enabled' => true, 'paused' => true]);
        $hash = $inv->fresh()->token_hash;

        $this->invite($c, 'expired.paused@example.test', $actor)->assertStatus(409)
            ->assertJsonPath('code', 'invitation_expired')->assertJsonPath('reason', 'mail_paused')->assertJsonPath('data.state', 'expired');
        $this->assertSame($hash, $inv->fresh()->token_hash);
        $this->assertSame(1, $this->mails());
        EmailSetting::query()->where('key', 'instructor_course_invitation')->update(['paused' => false]);

        // a resend clock that has not run out yet (here: an unusually long hold-back): refused with the reason and Retry-After
        config(['instructor_invitations.resend_seconds' => 400000]);
        [$c2, , $inv2] = $this->pending('expired.limited@example.test', $actor);
        $this->travel(73)->hours();
        $hash2 = $inv2->fresh()->token_hash;
        $r = $this->invite($c2, 'expired.limited@example.test', $actor)->assertStatus(429)
            ->assertJsonPath('code', 'invitation_expired')->assertJsonPath('reason', 'throttled');
        $this->assertNotNull($r->headers->get('Retry-After'));
        $this->assertSame($hash2, $inv2->fresh()->token_hash);
        config(['instructor_invitations.resend_seconds' => 60]);

        // a different outcome of the resend (an account appeared) is explained by the resend itself, not hidden behind «expired»
        [$c3, , $inv3] = $this->pending('expired.account@example.test', $actor);
        $this->travel(73)->hours();
        $this->user('student', ['email' => 'expired.account@example.test']);
        $this->invite($c3, 'expired.account@example.test', $actor)->assertStatus(409)->assertJsonPath('code', 'account_needs_review');
        $this->assertSame('needs_review', $inv3->fresh()->state);
    }

    public function test_an_open_invitation_of_another_course_is_never_described_by_the_lookup(): void
    {
        $staff = $this->staff();
        $here = $this->draft(['title' => 'هنا']);
        $elsewhere = $this->draft(['title' => 'في مكان آخر']);
        $this->invite($here, 'taken@example.test', $staff)->assertCreated();
        $lookup = fn (array $body) => $this->as($staff)->postJson('/api/admin/instructor-invitations/lookup', ['email' => 'taken@example.test'] + $body);

        $r = $lookup(['course_id' => $elsewhere->id])->assertOk()->assertJsonPath('data.state', 'open_invitation');
        $this->assertSame(['state'], array_keys($r->json('data')));
        $this->assertStringNotContainsString((string) $staff->name, $r->getContent(), 'not even who started it');

        $lookup([])->assertOk()->assertJsonMissingPath('data.invitation');
        $lookup(['course_id' => $here->id])->assertOk()->assertJsonPath('data.state', 'open_invitation')
            ->assertJsonPath('data.invitation.course_id', $here->id)->assertJsonPath('data.invitation.state', 'pending');
        $lookup(['course_id' => 'x'])->assertStatus(422);
    }

    public function test_the_invite_and_resend_transactions_are_retried_on_a_deadlock(): void
    {
        // SQLite inside the test wrapper cannot raise a real InnoDB deadlock (the transaction is already nested), so the retry is asserted at the
        // source: both closures reset their by-reference state on entry and keep their side effects after the commit.
        $src = (string) file_get_contents(app_path('Services/InstructorInvitationService.php'));
        $this->assertSame(2, preg_match_all('/\n        \}, 3\);/', $src), 'invite() and resend() pass 3 attempts to DB::transaction');
        $this->assertStringContainsString("\$queue = null;\n            \$locked = Course::query()->lockForUpdate()", $src);
        $this->assertStringContainsString("\$queue = null;\n            \$review = null;", $src);
    }

    public function test_a_queue_that_throws_is_reported_as_failed_and_does_not_hold_back_the_next_try(): void
    {
        $actor = $this->staff();
        $c = $this->draft();
        $working = $this->app->make('queue');

        $this->app->instance('queue', new class {
            public function connection($name = null): never
            {
                throw new \RuntimeException('queue is down');
            }

            public function __call($method, $args): never
            {
                throw new \RuntimeException('queue is down');
            }
        });

        try {
            $r = $this->invite($c, 'queue.down@example.test', $actor)->assertCreated()
                ->assertJsonPath('mail_queued', false)->assertJsonPath('mail_state', 'failed')->assertJsonPath('data.mail.state', 'failed');
            $this->assertStringContainsString('تعذّر', (string) $r->json('message'));

            $inv = InstructorCourseInvitation::firstOrFail();
            $this->assertNull($inv->last_sent_at, 'a send that never happened does not start the resend clock');
            $this->assertNull($inv->email_log_id);
            $this->as($actor)->getJson("/api/admin/courses/{$c->id}/instructor-invitation")->assertJsonPath('data.mail.state', 'failed')->assertJsonPath('data.state', 'pending');
            $key = 'instructor-invitation-email:'.sha1(InstructorInvitationService::limiterEmail('queue.down@example.test'));
            $this->assertSame(0, \Illuminate\Support\Facades\RateLimiter::attempts($key), 'a failed push is not counted against the hourly limit');
        } finally {
            $this->app->instance('queue', $working);
        }

        // the queue is back: an immediate resend is NOT throttled and goes out
        $inv = InstructorCourseInvitation::firstOrFail();
        $this->as($actor)->postJson("/api/admin/courses/{$c->id}/instructor-invitations/{$inv->id}/resend")->assertOk()
            ->assertJsonPath('mail_queued', true)->assertJsonPath('mail_state', 'queued')->assertJsonPath('data.mail.state', 'queued');
        $this->assertSame(1, $this->mails());
    }


    // ═══ 7. Plumbing: registry, mail, preview ════════════════════════════════

    public function test_the_message_type_is_registered_as_a_mandatory_email_and_the_paths_are_csrf_exempt(): void
    {
        $this->assertContains('instructor_course_invitation', EmailNotificationTypes::MANDATORY, 'a link someone waits for is not a personal preference');
        $this->assertTrue(EmailNotificationTypes::exists('instructor_course_invitation'));
        $this->assertTrue(EmailNotificationTypes::isMandatory('instructor_course_invitation'));
        $this->assertNotSame('', EmailNotificationTypes::audienceLabel('instructor_course_invitation'));
        $this->assertContains('api/instructor-invitations/inspect', PublicIntakePaths::CSRF_EXEMPT);
        $this->assertContains('api/instructor-invitations/accept', PublicIntakePaths::CSRF_EXEMPT);
        $this->assertSame('instructor_course_invitation', InstructorInvitationService::MAIL_TYPE);
    }

    public function test_the_preview_command_renders_the_message_to_files_without_sending_or_storing_anything(): void
    {
        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'emc-ti-preview-'.Str::random(6).DIRECTORY_SEPARATOR.'mail';

        $this->artisan('instructor-invitation:preview-mail', ['--out' => $base])->assertSuccessful();

        $html = (string) file_get_contents($base.'.html');
        $text = (string) file_get_contents($base.'.txt');
        $this->assertStringContainsString('التسويق الرقمي', $html);
        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('/instructor-invitation#t=', $html);
        $this->assertStringContainsString('التسويق الرقمي', $text);
        $this->assertSame(0, InstructorCourseInvitation::query()->count());
        $this->assertSame(0, NotificationLog::query()->count());
        $this->assertSame(0, $this->mails());

        @unlink($base.'.html');
        @unlink($base.'.txt');
        @rmdir(dirname($base));
    }

    public function test_the_preview_command_refuses_to_run_in_production(): void
    {
        $original = $this->app['env'];
        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'emc-ti-prod-'.Str::random(6);

        try {
            $this->app['env'] = 'production';
            $this->artisan('instructor-invitation:preview-mail', ['--out' => $base])->assertFailed();
            $this->assertFileDoesNotExist($base.'.html');
            $this->assertFileDoesNotExist($base.'.txt');
        } finally {
            $this->app['env'] = $original;
        }

        $this->assertSame($original, $this->app['env']);
    }

    public function test_the_rendered_message_has_a_mobile_layout_a_button_the_validity_and_the_support_line(): void
    {
        $html = (new \App\Mail\InstructorCourseInvitationMail('التسويق الرقمي', 'https://app.test/instructor-invitation#t=abc', '72 ساعة (3 أيام)', 'support@example.test', 'EMC Support'))->render();

        $this->assertStringContainsString('<meta name="viewport"', $html);
        $this->assertStringContainsString('@media', $html);
        $this->assertStringContainsString('فتح الدعوة وإكمال الملف التدريبي', $html);
        $this->assertStringContainsString('support@example.test', $html);
        $this->assertStringContainsString('72 ساعة (3 أيام)', $html);
    }

    public function test_the_support_details_come_from_the_config_when_the_message_is_built_the_way_the_service_builds_it(): void
    {
        // The service builds the mail WITHOUT support arguments: the view must still show the configured name and address
        // (a public constructor property named like the view variable would override them with null).
        config(['mail.support_email' => 'help@emc.test', 'mail.support_name' => 'EMC Help']);

        $html = (new \App\Mail\InstructorCourseInvitationMail('التسويق الرقمي', 'https://app.test/instructor-invitation#t=abc', '72 ساعة (3 أيام)'))->render();

        $this->assertStringContainsString('mailto:help@emc.test', $html);
        $this->assertStringContainsString('EMC Help', $html);
    }

    // ═══ 8. The redesigned invitation message: kind, cover, schedule card, text alternative ═══════════════

    /** Invite on a draft with the given program fields and return [rendered html, text part, subject]. */
    private function sentFor(array $courseFields): array
    {
        static $n = 0;
        $c = $this->draft($courseFields);
        $this->invite($c, 'trainer'.(++$n).'@example.test')->assertCreated();
        $mail = Queue::pushed(SendLoggedEmailJob::class)->last()->mailable;
        $text = view($mail->content()->text, $mail->viewData() + [
            'courseTitle' => $mail->courseTitle, 'inviteUrl' => $mail->inviteUrl, 'expiresText' => $mail->expiresText,
        ])->render();

        return [$mail->render(), $text, $mail->envelope()->subject, $c];
    }

    public function test_the_subject_and_title_follow_the_kind_of_program(): void
    {
        $cases = [
            ['one_session', 'ورشة'], ['workshop', 'ورشة'], ['course', 'دورة'], ['full_program', 'برنامج'], [null, 'دورة'], ['something_new', 'دورة'],
        ];
        foreach ($cases as $i => [$type, $label]) {
            $title = 'برنامج رقم '.$i;
            [$html, $text, $subject] = $this->sentFor(['title' => $title, 'program_type' => $type]);

            $this->assertSame("دعوة من مركز EMC لتقديم {$label} «{$title}»", $subject, (string) $type);
            $this->assertStringContainsString("دعوة لتقديم {$label} «{$title}»", $html, (string) $type);
            $this->assertStringContainsString("دعوة لتقديم {$label} «{$title}»", $text, (string) $type);
            $this->assertStringContainsString('فريق البرامج في مركز EMC', $html);
        }

        // the workshop is also recognised by its session format alone (the form's «ورشة / لقاء واحد»)
        [, , $subject] = $this->sentFor(['title' => 'لقاء واحد', 'program_type' => null, 'session_format' => 'workshop_single_session']);
        $this->assertSame('دعوة من مركز EMC لتقديم ورشة «لقاء واحد»', $subject);
    }

    public function test_the_header_carries_the_official_logo_with_an_alt_and_the_centre_name_as_text(): void
    {
        config(['app.frontend_url' => 'https://app.emc.test']);
        [$html] = $this->sentFor(['title' => 'ورشة الشعار', 'program_type' => 'one_session']);

        $this->assertStringContainsString('src="https://app.emc.test/brand/logos/logo_full_white.png"', $html);
        $this->assertStringContainsString('alt="مركز EMC"', $html);
        $this->assertStringContainsString('bgcolor="#22334A"', $html, 'the dark band survives images (and gradients) being off');
        $this->assertMatchesRegularExpression('#>\s*مركز EMC\s*</div>#u', $html, 'the name is also plain text');
        $this->assertStringNotContainsString('منصة التعلم الرقمي', $html, 'this message replaces the generic header');
    }

    public function test_other_messages_keep_the_shared_header_exactly(): void
    {
        $html = (new \App\Mail\AccountCreatedMail('منى', 'mona@example.test', null, 'https://app.test/login'))->render();

        $this->assertStringContainsString('letter-spacing:3px', $html);
        $this->assertStringContainsString('>EMC</div>', $html);
        $this->assertStringContainsString('منصة التعلم الرقمي', $html);
        $this->assertStringNotContainsString('logo_full_white.png', $html);
    }

    public function test_a_cover_stored_on_the_public_disk_is_shown_as_a_public_url_with_an_alt(): void
    {
        Storage::disk('public')->put('courses/cover-a.jpg', 'fake-bytes');
        URL::forceRootUrl('https://api.emc-center.org');   // an address the outside world can reach
        [$html] = $this->sentFor(['title' => 'ورشة بغلاف', 'program_type' => 'one_session', 'course_image' => 'courses/cover-a.jpg']);

        $this->assertStringContainsString(asset('storage/courses/cover-a.jpg'), $html);
        $this->assertStringContainsString('alt="ورشة بغلاف"', $html);
        $this->assertSame(2, substr_count($html, '<img '), 'the logo and the cover');

        // on a local-only address nobody outside can fetch the picture, so it travels inside the message instead
        URL::forceRootUrl('http://localhost:8000');
        [$local] = $this->sentFor(['title' => 'غلاف محلي', 'program_type' => 'one_session', 'course_image' => 'courses/cover-a.jpg']);
        $this->assertStringNotContainsString('localhost:8000/storage', $local);
        $this->assertStringContainsString('alt="غلاف محلي"', $local);
        $this->assertMatchesRegularExpression('#<img src="(data:image/jpeg;base64,|cid:)#', $local);
        URL::forceRootUrl('https://api.emc-center.org');

        // an already-absolute cover is used as it is
        [$html2] = $this->sentFor(['title' => 'غلاف خارجي', 'program_type' => 'one_session', 'course_image' => 'https://cdn.example.test/c.png']);
        $this->assertStringContainsString('src="https://cdn.example.test/c.png"', $html2);
    }

    public function test_no_cover_or_a_missing_file_leaves_no_picture_and_no_empty_space(): void
    {
        [$none] = $this->sentFor(['title' => 'بلا غلاف', 'program_type' => 'one_session', 'course_image' => null]);
        [$missing] = $this->sentFor(['title' => 'غلاف مفقود', 'program_type' => 'one_session', 'course_image' => 'courses/gone.jpg']);

        foreach ([$none, $missing] as $html) {
            $this->assertSame(1, substr_count($html, '<img '), 'only the logo');
            $this->assertStringNotContainsString('courses/gone.jpg', $html);
        }
    }

    public function test_a_workshop_card_shows_the_date_once_with_the_times_the_duration_the_place_and_the_timezone(): void
    {
        [$html, $text] = $this->sentFor([
            'title' => 'ورشة بموعد', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'start_date' => '2026-12-17', 'end_date' => '2026-12-17', 'start_time' => '18:00:00', 'end_time' => '20:00:00',
            'location_type' => 'offline', 'location' => 'قاعة أمستردام', 'meeting_link' => 'https://meet.example.test/secret-room',
        ]);

        foreach ([$html, $text] as $body) {
            $this->assertSame(1, substr_count($body, 'الخميس، 17 ديسمبر 2026'), 'the date appears once');
            $this->assertStringContainsString('من 18:00 إلى 20:00', $body);
            $this->assertStringContainsString('ساعتان', $body);
            $this->assertStringContainsString('حضوري', $body);
            $this->assertStringContainsString('قاعة أمستردام', $body);
            $this->assertStringContainsString('توقيت أمستردام (CET)', $body);
            $this->assertStringNotContainsString('secret-room', $body, 'the meeting link is never exposed');
        }
        $this->assertStringContainsString('تفاصيل الورشة', $html);
        $this->assertStringContainsString('وموعدها لمراجعتها', $html);
    }

    public function test_an_online_workshop_shows_no_place_and_a_summer_date_shows_the_summer_timezone_name(): void
    {
        [$html] = $this->sentFor([
            'title' => 'ورشة عن بعد', 'program_type' => 'one_session', 'start_date' => '2027-07-08', 'start_time' => '10:00', 'end_time' => '11:30',
            'location_type' => 'online', 'location' => 'يجب ألا يظهر', 'meeting_link' => 'https://meet.example.test/x',
        ]);

        $this->assertStringContainsString('عن بُعد', $html);
        $this->assertStringContainsString('ساعة ونصف', $html);
        $this->assertStringContainsString('(CEST)', $html);
        $this->assertStringNotContainsString('يجب ألا يظهر', $html);
        $this->assertStringNotContainsString('meet.example.test', $html);
    }

    public function test_a_multi_day_course_shows_from_to_dates_and_no_duration(): void
    {
        [$html, $text] = $this->sentFor([
            'title' => 'دورة أسابيع', 'program_type' => 'course', 'start_date' => '2026-12-17', 'end_date' => '2027-01-14', 'start_time' => '18:00', 'end_time' => '20:00',
        ]);

        foreach ([$html, $text] as $body) {
            $this->assertStringContainsString('من الخميس، 17 ديسمبر 2026 إلى الخميس، 14 يناير 2027', $body);
            $this->assertStringContainsString('تفاصيل الدورة', $body);
            $this->assertStringNotContainsString('المدة', $body);
        }
    }

    public function test_only_the_facts_that_exist_are_shown(): void
    {
        // a date but no times: no time, duration or timezone rows
        [$html] = $this->sentFor(['title' => 'تاريخ فقط', 'program_type' => 'one_session', 'start_date' => '2026-12-17']);
        $this->assertStringContainsString('الخميس، 17 ديسمبر 2026', $html);
        foreach (['>الوقت<', '>المدة<', '>التوقيت<', 'توقيت أمستردام'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }

        // nothing scheduled: no card at all, and the text does not promise one
        [$bare, $bareText] = $this->sentFor(['title' => 'بلا موعد', 'program_type' => 'one_session']);
        $this->assertStringNotContainsString('تفاصيل الورشة', $bare);
        $this->assertStringContainsString('لم يُحدَّد موعد الورشة بعد', $bare);
        $this->assertStringNotContainsString('تجد أدناه', $bareText);
    }

    public function test_a_long_description_is_cut_to_a_short_plain_excerpt(): void
    {
        $words = implode(' ', array_fill(0, 120, 'كلمة'));
        [$html] = $this->sentFor(['title' => 'وصف طويل', 'program_type' => 'one_session', 'description' => '<p>مقدمة <strong>مهمة</strong></p><script>alert(1)</script>'.$words]);

        $this->assertStringContainsString('مقدمة مهمة', $html);
        $this->assertStringNotContainsString('<strong>مهمة', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('…', $html);
        $this->assertLessThanOrEqual(\App\Support\InstructorInvitationMailData::EXCERPT_LENGTH + 2, mb_strlen((string) \App\Support\InstructorInvitationMailData::excerpt($words)));
        $this->assertNull(\App\Support\InstructorInvitationMailData::excerpt('  <p> </p> '));
    }

    public function test_the_duration_is_worded_in_arabic(): void
    {
        $this->assertSame('ساعة واحدة', \App\Support\InstructorInvitationMailData::humanDuration(60));
        $this->assertSame('ساعتان', \App\Support\InstructorInvitationMailData::humanDuration(120));
        $this->assertSame('3 ساعات', \App\Support\InstructorInvitationMailData::humanDuration(180));
        $this->assertSame('ساعة ونصف', \App\Support\InstructorInvitationMailData::humanDuration(90));
        $this->assertSame('ساعتان و15 دقيقة', \App\Support\InstructorInvitationMailData::humanDuration(135));
        $this->assertSame('45 دقيقة', \App\Support\InstructorInvitationMailData::humanDuration(45));
    }

    public function test_the_completion_sentence_matches_what_accepting_really_does(): void
    {
        // the words the message promises …
        [$html, $text, , $course] = $this->sentFor(['title' => 'ورشة الوعد', 'program_type' => 'one_session']);
        foreach ([$html, $text] as $body) {
            $this->assertStringContainsString('يُنشأ لك حساب مدرّب ويُعيَّن اسمك على هذه الورشة تلقائيًا', $body);
            $this->assertStringContainsString('وتبقى الورشة في وضع المسودة', $body);
        }

        // … are exactly what the accept flow does: an instructor account, assigned to THAT program, which stays a draft
        $this->accept($this->tokenInLastMail())->assertSuccessful();
        $fresh = $course->fresh();
        $user = User::query()->where('email', InstructorCourseInvitation::query()->where('course_id', $course->id)->value('email'))->firstOrFail();
        $this->assertSame('instructor', $user->role);
        $this->assertNotNull($fresh->instructor_id);
        $this->assertSame($user->id, (int) Instructor::query()->findOrFail($fresh->instructor_id)->user_id);
        $this->assertSame('draft', $fresh->status, 'completing the invitation never publishes');
    }

    public function test_the_link_is_the_only_secret_and_never_reaches_the_log_or_the_response(): void
    {
        $c = $this->draft(['program_type' => 'one_session', 'start_date' => '2026-12-17', 'start_time' => '18:00', 'end_time' => '20:00']);
        $r = $this->invite($c)->assertCreated();
        $token = $this->tokenInLastMail();

        $this->assertStringNotContainsString($token, $r->getContent());
        $this->assertStringNotContainsString($token, NotificationLog::query()->get()->toJson());
        $this->assertStringNotContainsString($token, InstructorCourseInvitation::query()->get()->toJson());

        $mail = Queue::pushed(SendLoggedEmailJob::class)->last()->mailable;
        $this->assertSame(3, substr_count($mail->render(), $token), 'the button, the copy-paste line and its text: the same link, nothing else carries it');
        $this->assertStringNotContainsString('Str0ng', $mail->render());
    }

    public function test_the_preview_command_writes_html_and_text_for_a_workshop_with_and_without_a_cover_and_for_a_course(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'emc-ti-previews-'.Str::random(6);
        $cover = $dir.DIRECTORY_SEPARATOR.'cover.png';
        @mkdir($dir, 0775, true);
        file_put_contents($cover, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));

        $this->artisan('instructor-invitation:preview-mail', ['--kind' => 'workshop', '--course' => 'ورشة المعاينة', '--cover' => $cover, '--date' => '2026-12-17', '--start' => '18:00', '--end' => '20:00', '--out' => $dir.'/w1'])->assertSuccessful();
        $this->artisan('instructor-invitation:preview-mail', ['--kind' => 'workshop', '--no-cover' => true, '--out' => $dir.'/w2'])->assertSuccessful();
        $this->artisan('instructor-invitation:preview-mail', ['--kind' => 'course', '--date' => '2026-12-17', '--end-date' => '2027-01-14', '--out' => $dir.'/c1'])->assertSuccessful();
        $this->artisan('instructor-invitation:preview-mail', ['--kind' => 'banana', '--out' => $dir.'/x'])->assertFailed();

        $withCover = (string) file_get_contents($dir.'/w1.html');
        $this->assertStringContainsString('data:image/png;base64,', $withCover, 'a local cover is inlined, so the preview works offline');
        $this->assertStringContainsString('الخميس، 17 ديسمبر 2026', $withCover);
        $this->assertStringContainsString('ساعتان', (string) file_get_contents($dir.'/w1.txt'));
        $this->assertStringNotContainsString('alt="ورشة المعاينة" width="520"', (string) file_get_contents($dir.'/w2.html'));
        $this->assertStringContainsString('من الخميس، 17 ديسمبر 2026 إلى الخميس، 14 يناير 2027', (string) file_get_contents($dir.'/c1.html'));
        $this->assertFileDoesNotExist($dir.'/x.html');
        $this->assertSame(0, InstructorCourseInvitation::query()->count());
        $this->assertSame(0, $this->mails());

        foreach (glob($dir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }

    public function test_program_text_is_escaped_in_the_html_message(): void
    {
        $title = '<script>alert(1)</script> "x" & y';
        [$html, , $subject] = $this->sentFor([
            'title' => $title, 'program_type' => 'one_session', 'course_image' => 'https://cdn.example.test/c.png',
            'description' => '<img src=x onerror=alert(2)> وصف "مقتبس" & <b onclick="z()">نص</b>', 'location_type' => 'offline', 'location' => '<i>قاعة</i> & "ب"', 'start_date' => '2026-12-17',
        ]);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('<i>قاعة', $html);
        $this->assertStringNotContainsString('<b onclick', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &quot;x&quot; &amp; y', $html);
        $this->assertStringContainsString('alt="&lt;script&gt;alert(1)&lt;/script&gt; &quot;x&quot; &amp; y"', $html, 'the cover alt is attribute-safe');
        $this->assertStringContainsString('&lt;i&gt;قاعة&lt;/i&gt; &amp; &quot;ب&quot;', $html);
        $this->assertStringContainsString('وصف &quot;مقتبس&quot; &amp; نص', $html, 'the description is cut to plain text, then escaped');
        $this->assertStringContainsString($title, $subject, 'the subject is plain text, not HTML');
    }
}
