<?php

namespace Tests\Feature;

use App\Jobs\SendLoggedEmailJob;
use App\Mail\ProgramEvaluationInviteMail;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\EmailSetting;
use App\Models\NotificationLog;
use App\Models\ProgramAttendance;
use App\Models\ProgramEvaluationControl;
use App\Models\ProgramEvaluationControlEvent;
use App\Models\ProgramEvaluationInvitation;
use App\Models\ProgramEvaluationResponse;
use App\Models\ProgramNotification;
use App\Models\ProgramOccurrence;
use App\Models\User;
use App\Services\ProgramEvaluationService;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\GrantsTicketReviewPermissions;
use Tests\TestCase;

/**
 * Round 6: the per-program evaluation control (open / pause / reopen / validity / cancel), its four check points (scheduling, the
 * queued mail, inspect, submit), the paused-withheld re-send, and the link bound to its signed-in invitee.
 */
class ProgramEvaluationControlTest extends TestCase
{
    use GrantsTicketReviewPermissions;
    use RefreshDatabase;

    private const END = '2026-12-10 12:00:00';   // UTC: the workshop's end; invitations are due at 12:30

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(PermissionSeeder::class);
        Carbon::setTestNow(Carbon::parse(self::END, 'UTC')->addHour());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function at(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
    }

    private function user(string $role = 'student'): User
    {
        return User::factory()->create(['role' => $role, 'email_verified_at' => now()->subDay(), 'is_active' => true]);
    }

    /** A live workshop (meeting known a day before it ended) with $n participants present through EMC. @return array{0: Course, 1: list<User>} */
    private function workshop(int $n = 1): array
    {
        $course = Course::factory()->create(['status' => 'published', 'program_type' => 'workshop', 'session_format' => 'ورشة / لقاء واحد', 'title' => 'ورشة الضبط']);
        $end    = Carbon::parse(self::END, 'UTC');
        $o      = new ProgramOccurrence();
        $o->forceFill([
            'course_id' => $course->id, 'code' => Str::lower(Str::random(10)), 'sequence' => 1,
            'starts_at' => $end->clone()->subHours(2), 'ends_at' => $end, 'schedule_timezone' => 'Europe/Amsterdam',
            'status' => 'scheduled', 'revision' => 0, 'created_at' => $end->clone()->subDay(), 'updated_at' => $end->clone()->subDay(),
        ])->save();

        $people = [];
        for ($i = 0; $i < $n; $i++) {
            $u = $this->user();
            ProgramAttendance::query()->create(['occurrence_id' => $o->id, 'user_id' => $u->id, 'status' => 'present', 'source' => 'emc', 'confirmed_at' => now()]);
            $people[] = $u;
        }

        return [$course, $people];
    }

    private function sweep(bool $dryRun = false): array
    {
        return app(ProgramEvaluationService::class)->run(null, $dryRun);
    }

    private function manager(): User
    {
        return $this->user('programs_manager');
    }

    private function url(Course $course, string $action = ''): string
    {
        return "/api/admin/programs/{$course->id}/evaluation-control".($action !== '' ? "/{$action}" : '');
    }

    private function as(?User $user): void
    {
        $this->app['auth']->forgetGuards();
        if ($user !== null) {
            Sanctum::actingAs($user);
        }
    }

    /** @return list<string> the tokens of every evaluation mail Mail::fake() captured, oldest first */
    private function tokens(?User $to = null): array
    {
        return Mail::sent(ProgramEvaluationInviteMail::class, fn ($m) => $to === null || $m->hasTo($to->email))
            ->map(function (ProgramEvaluationInviteMail $m) {
                preg_match('#\#t=([A-Za-z0-9]{48})$#', $m->evaluateUrl, $hit);

                return $hit[1];
            })->values()->all();
    }

    private function answers(): array
    {
        return [
            'overall_rating' => 5, 'course_content_rating' => 4, 'instructor_rating' => 5, 'organization_rating' => 3,
            'difficulty_level' => 'متوسط', 'what_did_you_like' => 'التطبيق', 'what_can_be_improved' => 'الوقت', 'would_recommend' => true,
        ];
    }

    private function inspect(User $as, string $token)
    {
        $this->as($as);

        return $this->postJson('/api/program-evaluations/inspect', ['token' => $token]);
    }

    private function submit(User $as, string $token)
    {
        $this->as($as);

        return $this->postJson('/api/program-evaluations/submit', ['token' => $token, 'answers' => $this->answers()]);
    }

    // ── transitions, 409, permission, history ───────────────────────────────

    public function test_the_state_machine_its_409s_the_cancel_confirmation_and_the_history_with_its_actor(): void
    {
        [$course] = $this->workshop();
        $manager  = $this->manager();
        $this->as($manager);

        $this->getJson($this->url($course))->assertOk()
            ->assertJsonPath('status', 'scheduled')->assertJsonPath('effective_state', 'scheduled_waiting')
            ->assertJsonPath('validity_mode', '30d')->assertJsonPath('first_opened_at', null)->assertJsonPath('expires_at', null)
            ->assertJsonPath('due_at', '2026-12-10T12:30:00Z')->assertJsonPath('timezone', 'Europe/Amsterdam')
            ->assertJsonPath('can_manage', true)->assertJsonPath('allowed_actions', ['open', 'pause', 'validity', 'cancel'])
            ->assertJsonPath('counts', ['invited' => 0, 'answered' => 0, 'withheld' => 0])->assertJsonPath('history', []);
        $this->assertSame(0, ProgramEvaluationControl::query()->count(), 'reading creates nothing');

        $this->postJson($this->url($course, 'reopen'))->assertStatus(409)
            ->assertJsonPath('code', 'EVALUATION_TRANSITION_NOT_ALLOWED')->assertJsonPath('status', 'scheduled');

        $this->postJson($this->url($course, 'open'))->assertOk()->assertJsonPath('status', 'open')
            ->assertJsonPath('first_opened_at', null)->assertJsonPath('allowed_actions', ['pause', 'validity', 'cancel']);
        $this->postJson($this->url($course, 'open'))->assertStatus(409)->assertJsonPath('status', 'open');
        $this->postJson($this->url($course, 'pause'))->assertOk()->assertJsonPath('status', 'paused')->assertJsonPath('effective_state', 'paused')
            ->assertJsonPath('allowed_actions', ['reopen', 'validity', 'cancel']);
        $this->assertNotNull(ProgramEvaluationControl::query()->value('paused_at'));
        $this->postJson($this->url($course, 'pause'))->assertStatus(409);
        // never opened yet: reopening goes back to «waiting for the agreed time»
        $this->postJson($this->url($course, 'reopen'))->assertOk()->assertJsonPath('status', 'scheduled')->assertJsonPath('still_expired', false)
            ->assertJsonPath('paused_at', null);
        $this->putJson($this->url($course, 'validity'), ['mode' => '7d'])->assertOk()->assertJsonPath('validity_mode', '7d')->assertJsonPath('expires_at', null);

        $this->postJson($this->url($course, 'cancel'))->assertStatus(422);
        $this->postJson($this->url($course, 'cancel'), ['confirmation' => 'yes'])->assertStatus(422);
        $this->postJson($this->url($course, 'cancel'), ['confirmation' => 'CANCEL'])->assertOk()
            ->assertJsonPath('status', 'cancelled')->assertJsonPath('effective_state', 'cancelled')->assertJsonPath('allowed_actions', []);
        foreach (['open', 'pause', 'reopen', 'cancel'] as $action) {
            $this->postJson($this->url($course, $action), ['confirmation' => 'CANCEL'])->assertStatus(409)
                ->assertJsonPath('code', 'EVALUATION_TRANSITION_NOT_ALLOWED')->assertJsonPath('status', 'cancelled');
        }
        $this->putJson($this->url($course, 'validity'), ['mode' => 'none'])->assertStatus(409);

        $history = $this->getJson($this->url($course))->assertOk()->json('history');
        $this->assertSame(['cancel', 'validity', 'reopen', 'pause', 'open'], array_column($history, 'action'), 'latest first, refusals not recorded');
        $this->assertSame(['id' => $manager->id, 'name' => $manager->name], $history[0]['actor']);
        // the history reads in EFFECTIVE states
        $this->assertSame(['paused', 'scheduled_waiting'], [$history[2]['from_status'], $history[2]['to_status']]);
        $this->assertSame(['scheduled_waiting', 'cancelled'], [$history[0]['from_status'], $history[0]['to_status']]);
        $this->assertSame('30d', $history[1]['old_validity']['mode']);
        $this->assertSame('7d', $history[1]['new_validity']['mode']);
        $this->assertSame(5, ProgramEvaluationControlEvent::query()->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'PROGRAM_EVALUATION_CANCEL')->where('entity_id', $course->id)->where('user_id', $manager->id)->count());
        $this->assertSame(5, AuditLog::query()->where('action', 'like', 'PROGRAM_EVALUATION_%')->count());
    }

    public function test_writing_needs_the_read_gate_and_the_permission_and_reading_stays_on_the_program_gate(): void
    {
        [$course] = $this->workshop();

        $this->as(null);
        $this->getJson($this->url($course))->assertUnauthorized();
        $this->postJson($this->url($course, 'pause'))->assertUnauthorized();

        $this->as($this->user());
        $this->getJson($this->url($course))->assertForbidden();
        $this->postJson($this->url($course, 'pause'))->assertForbidden();

        // manage_programs alone: reads (no buttons), cannot change
        $reader = $this->user('department_member');
        $this->assignPermission($reader, 'manage_programs');
        $this->as($reader);
        $this->getJson($this->url($course))->assertOk()->assertJsonPath('can_manage', false);
        $this->postJson($this->url($course, 'pause'))->assertForbidden();
        $this->assertSame(0, ProgramEvaluationControlEvent::query()->count());

        // the read gate AND the grantable permission open the writes
        $this->assignPermission($reader, 'program_evaluations.manage');
        $this->as($reader->fresh());
        $this->getJson($this->url($course))->assertOk()->assertJsonPath('can_manage', true);
        $this->postJson($this->url($course, 'pause'))->assertOk()->assertJsonPath('status', 'paused');

        // the permission WITHOUT the read gate: refused
        $onlyManage = $this->user('department_member');
        $this->assignPermission($onlyManage, 'program_evaluations.manage');
        $this->as($onlyManage);
        $this->postJson($this->url($course, 'reopen'))->assertForbidden();

        // department_manager passes the read gate by role but does not hold the permission by default
        $dm = $this->user('department_manager');
        $this->as($dm);
        $this->getJson($this->url($course))->assertOk()->assertJsonPath('can_manage', false);
        $this->postJson($this->url($course, 'reopen'))->assertForbidden();

        // programs_manager holds it by default; a per-person deny takes it away
        $pm = $this->manager();
        $this->as($pm);
        $this->getJson($this->url($course))->assertOk()->assertJsonPath('can_manage', true);
        $denied = $this->manager();
        $this->assignPermission($denied, 'program_evaluations.manage', 'deny');
        $this->as($denied);
        $this->getJson($this->url($course))->assertOk()->assertJsonPath('can_manage', false);
        $this->postJson($this->url($course, 'reopen'))->assertForbidden();
        $this->as($pm);
        $this->postJson($this->url($course, 'reopen'))->assertOk()->assertJsonPath('status', 'scheduled');
        // admin too
        $this->as($this->user('admin'));
        $this->postJson($this->url($course, 'pause'))->assertOk();
        $this->assertSame(['pause', 'reopen', 'pause'], ProgramEvaluationControlEvent::query()->orderBy('id')->pluck('action')->all());
    }

    public function test_an_impersonation_session_changes_nothing_and_never_answers(): void
    {
        Mail::fake();
        [$course, [$u]] = $this->workshop();
        $this->sweep();
        [$token] = $this->tokens($u);

        $pm = $this->manager();
        $this->as(null);
        $asPm = $pm->createToken('impersonation-no-log', ['via-impersonation'], now()->addMinutes(30))->plainTextToken;
        $this->withToken($asPm)->postJson($this->url($course, 'pause'))->assertForbidden()->assertJsonPath('code', 'IMPERSONATION_READ_ONLY');
        $this->assertSame('open', ProgramEvaluationControl::query()->value('status'));
        $this->app['auth']->forgetGuards();
        $this->withToken($asPm)->getJson($this->url($course))->assertOk()->assertJsonPath('can_manage', false);
        $this->app['auth']->forgetGuards();
        $this->as($pm);
        $this->getJson($this->url($course))->assertOk()->assertJsonPath('can_manage', true);
        $this->as(null);

        $this->app['auth']->forgetGuards();
        $asU = $u->createToken('impersonation-no-log', ['via-impersonation'], now()->addMinutes(30))->plainTextToken;
        $this->withToken($asU)->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertOk()->assertJsonPath('state', 'open');
        $this->app['auth']->forgetGuards();
        $this->withToken($asU)->postJson('/api/program-evaluations/submit', ['token' => $token, 'answers' => $this->answers()])
            ->assertForbidden()->assertJsonPath('code', 'IMPERSONATION_READ_ONLY');
        $this->assertSame(0, ProgramEvaluationResponse::query()->count());
        $this->assertNull(ProgramEvaluationInvitation::query()->value('answered_at'));
    }

    public function test_the_permission_row_exists_in_the_education_group_and_the_migration_grants_it_to_admin_and_programs_manager_only(): void
    {
        $row = \App\Models\Permission::query()->where('name', 'program_evaluations.manage')->firstOrFail();
        $this->assertSame('education', $row->group);
        $this->assertSame(['admin', 'programs_manager'], array_values(array_filter(
            ['admin', 'programs_manager', 'department_manager', 'operations_manager', 'department_member'],
            fn (string $r) => in_array('program_evaluations.manage', \App\Support\Permissions::forRole($r), true),
        )));

        // the migration grants it (idempotently) to the role rows that exist, never to department_manager
        foreach (['admin', 'programs_manager', 'department_manager'] as $name) {
            \App\Models\Role::query()->firstOrCreate(['name' => $name], ['display_name' => $name, 'is_system' => true]);
        }
        $migration = require base_path('database/migrations/2026_12_11_000002_create_program_evaluations_manage_permission.php');
        $migration->up();
        $migration->up();
        $holders = \Illuminate\Support\Facades\DB::table('permission_role')->join('roles', 'roles.id', '=', 'permission_role.role_id')
            ->where('permission_role.permission_id', $row->id)->orderBy('roles.name')->pluck('roles.name')->all();
        $this->assertSame(['admin', 'programs_manager'], $holders);
    }

    public function test_custom_validity_is_amsterdam_wall_time_in_the_future_and_bad_values_are_422(): void
    {
        [$course] = $this->workshop();
        $this->as($this->manager());

        $this->putJson($this->url($course, 'validity'), ['mode' => 'custom'])->assertStatus(422)->assertJsonValidationErrorFor('custom_expires_at_local');
        $this->putJson($this->url($course, 'validity'), ['mode' => 'custom', 'custom_expires_at_local' => '2027-02-30T10:00'])->assertStatus(422);
        $this->putJson($this->url($course, 'validity'), ['mode' => 'custom', 'custom_expires_at_local' => '10/01/2027 10:00'])->assertStatus(422);
        $this->putJson($this->url($course, 'validity'), ['mode' => 'custom', 'custom_expires_at_local' => '2026-12-10T13:00'])->assertStatus(422)
            ->assertJsonValidationErrorFor('custom_expires_at_local');   // 13:00 Amsterdam = 12:00 UTC: in the past (now is 13:00 UTC)
        $this->putJson($this->url($course, 'validity'), ['mode' => 'forever'])->assertStatus(422);

        // winter: Amsterdam = UTC+1; summer: UTC+2
        $this->putJson($this->url($course, 'validity'), ['mode' => 'custom', 'custom_expires_at_local' => '2027-01-10T13:30'])->assertOk()
            ->assertJsonPath('validity_mode', 'custom')->assertJsonPath('custom_expires_at', '2027-01-10T12:30:00Z')->assertJsonPath('expires_at', '2027-01-10T12:30:00Z');
        $this->putJson($this->url($course, 'validity'), ['mode' => 'custom', 'custom_expires_at_local' => '2027-07-01T09:00'])->assertOk()
            ->assertJsonPath('expires_at', '2027-07-01T07:00:00Z');
        $this->putJson($this->url($course, 'validity'), ['mode' => 'none'])->assertOk()->assertJsonPath('custom_expires_at', null)->assertJsonPath('expires_at', null);
    }

    // ── sending: the agreed schedule, first opening, presets ────────────────

    public function test_a_manual_open_before_the_due_time_sends_nothing_early_and_the_first_issue_stamps_the_opening(): void
    {
        Mail::fake();
        [$course] = $this->workshop();
        $this->at('2026-12-10 11:00:00');   // before the end
        $this->as($this->manager());
        $this->putJson($this->url($course, 'validity'), ['mode' => '7d'])->assertOk();
        $this->postJson($this->url($course, 'open'))->assertOk();

        $this->at('2026-12-10 12:29:00');
        $this->sweep();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'open never advances the agreed schedule');

        $this->at('2026-12-10 12:30:00');
        $this->sweep();
        $this->assertSame(1, ProgramEvaluationInvitation::query()->count());

        // 7 days from the FIRST ACTUAL OPENING (the issue), not from the edit made the day before
        $this->getJson($this->url($course))->assertOk()
            ->assertJsonPath('effective_state', 'open')->assertJsonPath('first_opened_at', '2026-12-10T12:30:00Z')
            ->assertJsonPath('expires_at', '2026-12-17T12:30:00Z')->assertJsonPath('counts.invited', 1)
            ->assertJsonPath('history.0.action', 'auto_open')->assertJsonPath('history.0.actor', null);
        $this->assertSame('2026-12-17 12:30:00', ProgramEvaluationInvitation::query()->value('expires_at')->format('Y-m-d H:i:s'));
        $mail = Mail::sent(ProgramEvaluationInviteMail::class)->first();
        $this->assertSame('2026-12-17 12:30:00', $mail->validUntil->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('17/12/2026 13:30', $mail->render());

        // a later invitee of the same program does not move the opening
        $this->at('2026-12-12 09:00:00');
        $late = $this->user();
        ProgramAttendance::query()->create(['occurrence_id' => ProgramOccurrence::query()->where('course_id', $course->id)->value('id'), 'user_id' => $late->id, 'status' => 'present', 'source' => 'emc', 'confirmed_at' => now()]);
        $this->sweep();
        $this->assertSame('2026-12-10 12:30:00', ProgramEvaluationControl::query()->value('first_opened_at')->format('Y-m-d H:i:s'));
        $this->assertSame(1, ProgramEvaluationControlEvent::query()->where('action', 'auto_open')->count());
    }

    public function test_the_central_email_pause_still_only_delays_and_leaves_the_program_status_alone(): void
    {
        [$course] = $this->workshop();
        EmailSetting::query()->updateOrCreate(['key' => 'program_evaluation_invite'], ['enabled' => true, 'paused' => true]);

        $this->assertSame(1, $this->sweep()['delayed']);
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
        $control = ProgramEvaluationControl::query()->where('course_id', $course->id)->first();
        $this->assertTrue($control === null || ($control->status === 'scheduled' && $control->first_opened_at === null), 'nothing stamped while delayed');

        EmailSetting::query()->where('key', 'program_evaluation_invite')->update(['paused' => false]);
        $this->assertSame(1, $this->sweep()['sent']);
        $this->assertNotNull(ProgramEvaluationControl::query()->where('course_id', $course->id)->value('first_opened_at'));
        $this->assertFalse((bool) EmailSetting::query()->where('key', 'program_evaluation_invite')->value('paused'), 'the per-program control never touches the global switch');
    }

    public function test_paused_cancelled_and_expired_programs_get_no_new_invitations_and_the_dry_run_says_why(): void
    {
        [$paused]    = $this->workshop();
        [$cancelled] = $this->workshop();
        [$expired]   = $this->workshop();
        $this->as($this->manager());
        $this->at('2026-12-10 10:00:00');
        $this->postJson($this->url($paused, 'pause'))->assertOk();
        $this->postJson($this->url($cancelled, 'cancel'), ['confirmation' => 'CANCEL'])->assertOk();
        $this->putJson($this->url($expired, 'validity'), ['mode' => 'custom', 'custom_expires_at_local' => '2026-12-10T13:15'])->assertOk();   // 12:15 UTC

        $this->at('2026-12-10 13:00:00');
        $service = app(ProgramEvaluationService::class);
        $this->assertSame([], $service->candidateCourseIds());

        $dry = $this->sweep(true);
        $this->assertSame([
            $paused->id => 'evaluation_paused', $cancelled->id => 'evaluation_cancelled', $expired->id => 'evaluation_expired',
        ], $dry['skipped']);
        $this->artisan('programs:send-evaluations', ['--dry-run' => true])
            ->expectsOutputToContain("skipped course #{$paused->id}: evaluation_paused")
            ->expectsOutputToContain("skipped course #{$cancelled->id}: evaluation_cancelled")
            ->expectsOutputToContain("skipped course #{$expired->id}: evaluation_expired")
            ->assertSuccessful();

        $this->sweep();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
        $this->assertSame(0, ProgramNotification::query()->count());
        $this->assertSame(0, ProgramEvaluationControl::query()->whereNotNull('first_opened_at')->count());

        // the paused one is reopened: it goes out on the next run (the cancelled / expired ones never do)
        $this->postJson($this->url($paused, 'reopen'))->assertOk();
        $this->sweep();
        $this->assertSame([$paused->id], ProgramEvaluationInvitation::query()->pluck('course_id')->all());
    }

    // ── inspect / submit: pause, expiry, reopen, extension, cancel ──────────

    public function test_pause_after_the_mail_went_out_then_reopen_makes_the_same_link_work_again(): void
    {
        Mail::fake();
        [$course, [$u]] = $this->workshop();
        $this->sweep();
        [$token] = $this->tokens($u);

        $this->as($this->manager());
        $this->postJson($this->url($course, 'pause'))->assertOk();

        $this->inspect($u, $token)->assertOk()->assertJsonPath('state', 'paused')->assertJsonPath('code', 'PAUSED')
            ->assertJsonPath('questions', [])->assertJsonPath('message_ar', 'التقييم متوقف مؤقتًا. سيعمل الرابط نفسه عند إعادة فتحه.');
        $this->submit($u, $token)->assertStatus(409)->assertJsonPath('code', 'EVALUATION_PAUSED');
        $this->assertSame(0, ProgramEvaluationResponse::query()->count());

        $this->as($this->manager());
        $this->postJson($this->url($course, 'reopen'))->assertOk()->assertJsonPath('status', 'open')->assertJsonPath('still_expired', false);
        $this->inspect($u, $token)->assertOk()->assertJsonPath('state', 'open');
        $this->submit($u, $token)->assertCreated();
        $this->assertCount(1, $this->tokens(), 'no new mail: the original one is the working link');
    }

    public function test_reopen_never_extends_and_only_a_validity_change_does(): void
    {
        Mail::fake();
        [$course, [$u]] = $this->workshop();
        $this->sweep();   // opened at 13:00 UTC on the 10th, 30 days
        [$token] = $this->tokens($u);
        $this->as($this->manager());
        $this->postJson($this->url($course, 'pause'))->assertOk();

        $this->at('2027-01-09 13:00:00');   // the 30 days are over (2027-01-09 13:00 UTC)
        $this->as($this->manager());
        $this->postJson($this->url($course, 'reopen'))->assertOk()->assertJsonPath('still_expired', true)
            ->assertJsonPath('effective_state', 'expired')->assertJsonPath('expires_at', '2027-01-09T13:00:00Z');
        $this->inspect($u, $token)->assertOk()->assertJsonPath('state', 'expired')->assertJsonPath('code', 'EXPIRED')
            ->assertJsonPath('expired_at', '2027-01-09T13:00:00Z')->assertJsonPath('questions', []);
        $this->submit($u, $token)->assertStatus(410)->assertJsonPath('code', 'EVALUATION_EXPIRED');

        // the ONLY way to extend
        $this->as($this->manager());
        $this->putJson($this->url($course, 'validity'), ['mode' => 'custom', 'custom_expires_at_local' => '2027-01-20T18:00'])->assertOk()
            ->assertJsonPath('effective_state', 'open')->assertJsonPath('expires_at', '2027-01-20T17:00:00Z');
        $this->inspect($u, $token)->assertOk()->assertJsonPath('state', 'open');
        $this->submit($u, $token)->assertCreated();
    }

    public function test_cancel_while_the_mail_is_queued_withholds_it_closes_every_link_and_keeps_received_answers(): void
    {
        Mail::fake();
        [$course, [$answered, $waiting]] = $this->workshop(2);
        $this->sweep();
        $first = $this->tokens($answered)[0];
        $this->submit($answered, $first)->assertCreated();
        $this->assertSame(1, ProgramEvaluationResponse::query()->count());

        // a third participant's mail is still in the queue when the program is cancelled
        Queue::fake();
        $late = $this->user();
        ProgramAttendance::query()->create(['occurrence_id' => ProgramOccurrence::query()->where('course_id', $course->id)->value('id'), 'user_id' => $late->id, 'status' => 'present', 'source' => 'emc', 'confirmed_at' => now()]);
        $this->sweep();
        $job = Queue::pushed(SendLoggedEmailJob::class)->first();
        $this->assertNotNull($job);

        $this->as($this->manager());
        $this->postJson($this->url($course, 'cancel'), ['confirmation' => 'CANCEL'])->assertOk();

        $mailsBefore = Mail::sent(ProgramEvaluationInviteMail::class)->count();
        $job->handle();
        $this->assertSame($mailsBefore, Mail::sent(ProgramEvaluationInviteMail::class)->count(), 'the queued mail did not leave');
        $log = NotificationLog::query()->findOrFail($job->logId);
        $this->assertSame('skipped_disabled', $log->status);
        $this->assertSame('evaluation_cancelled', $log->payload['skip_reason']);
        $this->assertNull($log->sent_at);
        $this->assertSame('evaluation_cancelled', ProgramEvaluationInvitation::query()->where('user_id', $late->id)->value('mail_withheld_reason'));
        $this->assertSame('skipped', ProgramNotification::query()->where('recipient_user_id', $late->id)->value('status'));

        // every link stops; the received answer stays and still reads answered; results unchanged
        $waitingToken = $this->tokens($waiting)[0];
        $this->inspect($waiting, $waitingToken)->assertOk()->assertJsonPath('state', 'cancelled')->assertJsonPath('code', 'CANCELLED')
            ->assertJsonPath('message_ar', 'أُلغي هذا التقييم ولم يعد يقبل إجابات.');
        $this->submit($waiting, $waitingToken)->assertStatus(410)->assertJsonPath('code', 'EVALUATION_CANCELLED');
        $this->inspect($answered, $first)->assertOk()->assertJsonPath('state', 'answered');
        $this->as($this->manager());
        $this->getJson("/api/admin/programs/{$course->id}/evaluations")->assertOk()->assertJsonPath('responses', 1)->assertJsonPath('invited', 3);
        $this->getJson($this->url($course))->assertOk()->assertJsonPath('counts', ['invited' => 3, 'answered' => 1, 'withheld' => 1]);

        // final: nothing is ever re-sent for it
        Queue::fake();
        $this->sweep();
        Queue::assertNothingPushed();
    }

    public function test_a_mail_withheld_because_the_program_was_paused_is_sent_again_exactly_once_after_reopening(): void
    {
        Mail::fake();
        [$course, [$u]] = $this->workshop();

        $realQueue = app('queue');
        Queue::fake();
        $this->assertSame(1, $this->sweep()['sent']);
        $job = Queue::pushed(SendLoggedEmailJob::class)->first();
        preg_match('#\#t=([A-Za-z0-9]{48})$#', $job->mailable->evaluateUrl, $m);
        $withheldToken = $m[1];

        $this->as($this->manager());
        $this->postJson($this->url($course, 'pause'))->assertOk();
        $job->handle();   // the worker runs while the program is paused
        $this->assertCount(0, $this->tokens(), 'nothing left');
        $inv = ProgramEvaluationInvitation::query()->firstOrFail();
        $this->assertSame('evaluation_paused', $inv->mail_withheld_reason);
        $this->assertSame('evaluation_paused', NotificationLog::query()->findOrFail($job->logId)->payload['skip_reason']);

        // still paused: runs keep it waiting, send nothing
        $stats = $this->sweep();
        $this->assertSame(1, $stats['withheld_waiting']);
        $this->assertSame(0, $stats['resent']);
        $this->assertCount(1, Queue::pushed(SendLoggedEmailJob::class));

        $this->as($this->manager());
        $this->getJson($this->url($course))->assertOk()->assertJsonPath('counts.withheld', 1);
        $this->postJson($this->url($course, 'reopen'))->assertOk()->assertJsonPath('status', 'open');
        $this->assertSame(1, $this->sweep(true)['would_resend'], 'dry run: reported, nothing written');
        $this->assertSame('evaluation_paused', $inv->fresh()->mail_withheld_reason);

        // the next run: ONE new working mail (the real queue from here on)
        Queue::swap($realQueue);
        $first = $this->sweep();
        $second = $this->sweep();
        $this->assertSame(1, $first['resent']);
        $this->assertSame(0, $second['resent']);
        $this->assertSame(0, $second['sent']);

        $tokens = $this->tokens($u);
        $this->assertCount(1, $tokens, 'exactly one mail actually left');
        $this->assertNotSame($withheldToken, $tokens[0], 'a fresh token');
        $this->assertSame(1, ProgramEvaluationInvitation::query()->count(), 'no second invitation');
        $inv->refresh();
        $this->assertSame(2, $inv->mail_round);
        $this->assertNull($inv->mail_withheld_reason);
        $this->assertSame(
            ['evaluation:'.$course->id.':'.$u->id, 'evaluation:'.$course->id.':'.$u->id.':r2'],
            ProgramNotification::query()->orderBy('id')->pluck('dedupe_key')->all(),
            'one ledger row per round, no duplicate',
        );
        $this->assertSame(1, NotificationLog::query()->where('type', 'program_evaluation_invite')->where('status', 'sent')->count());

        // the withheld link never works; the new one does, once
        $this->inspect($u, $withheldToken)->assertOk()->assertJsonPath('state', 'invalid');
        $this->inspect($u, $tokens[0])->assertOk()->assertJsonPath('state', 'open');
        $this->submit($u, $tokens[0])->assertCreated();
        $this->assertSame(0, $this->sweep()['resent']);
        $this->assertCount(1, $this->tokens($u));
    }

    public function test_a_mail_whose_person_stopped_qualifying_before_sending_is_withheld_for_good(): void
    {
        Mail::fake();
        [$course, [$u]] = $this->workshop();
        Queue::fake();
        $this->sweep();
        $job = Queue::pushed(SendLoggedEmailJob::class)->first();

        ProgramAttendance::query()->where('user_id', $u->id)->update(['status' => 'absent']);
        $job->handle();
        $this->assertCount(0, $this->tokens());
        $this->assertSame('not_eligible', NotificationLog::query()->findOrFail($job->logId)->payload['skip_reason']);
        $this->assertSame('not_eligible', ProgramEvaluationInvitation::query()->value('mail_withheld_reason'));

        ProgramAttendance::query()->where('user_id', $u->id)->update(['status' => 'present']);
        $this->sweep();
        $this->assertCount(1, Queue::pushed(SendLoggedEmailJob::class), 'not re-sent');
        $this->assertNotNull($course->id);
    }

    // ── the link is bound to its invitee ───────────────────────────────────

    public function test_a_shared_link_does_not_work_for_another_account_nor_without_sign_in(): void
    {
        Mail::fake();
        [, [$u]] = $this->workshop();
        $this->sweep();
        [$token] = $this->tokens($u);
        $stranger = $this->user();

        $this->as(null);
        $this->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertUnauthorized();
        $this->postJson('/api/program-evaluations/submit', ['token' => $token, 'answers' => $this->answers()])->assertUnauthorized();

        $res = $this->inspect($stranger, $token)->assertForbidden()->assertJsonPath('code', 'NOT_INVITEE');
        foreach (['ورشة الضبط', 'program', 'questions', $u->email] as $leak) {
            $this->assertStringNotContainsString($leak, $res->getContent());
        }
        $this->submit($stranger, $token)->assertForbidden()->assertJsonPath('code', 'NOT_INVITEE');
        $this->assertSame(0, ProgramEvaluationResponse::query()->count());

        // an unknown token stays «invalid» for anyone signed in
        $this->inspect($stranger, str_repeat('q', 48))->assertOk()->assertJsonPath('state', 'invalid');
        $this->submit($stranger, str_repeat('q', 48))->assertNotFound();

        $this->inspect($u, $token)->assertOk()->assertJsonPath('state', 'open');
        $this->submit($u, $token)->assertCreated();
    }

    public function test_a_legacy_program_without_a_control_row_counts_its_opening_from_its_first_invitation(): void
    {
        [$course, [$u]] = $this->workshop();
        ProgramEvaluationInvitation::query()->create([
            'course_id' => $course->id, 'user_id' => $u->id, 'questions_snapshot' => [], 'token_hash' => hash('sha256', 'legacy'),
            'sent_at' => Carbon::parse('2026-12-01 08:00:00', 'UTC'), 'expires_at' => Carbon::parse('2026-12-31 08:00:00', 'UTC'),
        ]);

        $this->as($this->manager());
        $this->getJson($this->url($course))->assertOk()
            ->assertJsonPath('status', 'open')->assertJsonPath('effective_state', 'open')
            ->assertJsonPath('allowed_actions', ['pause', 'validity', 'cancel'])
            ->assertJsonPath('first_opened_at', '2026-12-01T08:00:00Z')->assertJsonPath('expires_at', '2026-12-31T08:00:00Z');
        $this->postJson($this->url($course, 'open'))->assertStatus(409);
        $this->assertSame(0, ProgramEvaluationControl::query()->count());

        $this->postJson($this->url($course, 'pause'))->assertOk()->assertJsonPath('first_opened_at', '2026-12-01T08:00:00Z')
            ->assertJsonPath('history.0.from_status', 'open')->assertJsonPath('history.0.to_status', 'paused');
        $this->assertSame('2026-12-31 08:00:00', ProgramEvaluationControl::query()->value('expires_at')->format('Y-m-d H:i:s'));
    }

    public function test_dst_skipped_hour_is_422_and_a_repeated_hour_is_its_first_occurrence(): void
    {
        [$course] = $this->workshop();
        $this->as($this->manager());

        // 28 March 2027: 02:00 -> 03:00, so 02:30 does not exist in Amsterdam
        $this->putJson($this->url($course, 'validity'), ['mode' => 'custom', 'custom_expires_at_local' => '2027-03-28T02:30'])->assertStatus(422)
            ->assertJsonValidationErrorFor('custom_expires_at_local');
        // 31 October 2027: 03:00 -> 02:00, so 02:30 happens twice: the FIRST one (+02:00) = 00:30 UTC
        $this->putJson($this->url($course, 'validity'), ['mode' => 'custom', 'custom_expires_at_local' => '2027-10-31T02:30'])->assertOk()
            ->assertJsonPath('custom_expires_at', '2027-10-31T00:30:00Z');
        // the hours around it are unambiguous
        $this->assertSame('2027-10-31T00:59:00Z', \App\Services\ProgramEvaluationControlService::iso(\App\Services\ProgramEvaluationControlService::parseLocal('2027-10-31T02:59')));
        $this->assertSame('2027-10-31T02:00:00Z', \App\Services\ProgramEvaluationControlService::iso(\App\Services\ProgramEvaluationControlService::parseLocal('2027-10-31T03:00')));
        $this->assertSame('2027-10-30T23:59:00Z', \App\Services\ProgramEvaluationControlService::iso(\App\Services\ProgramEvaluationControlService::parseLocal('2027-10-31T01:59')));
        $this->assertNull(\App\Services\ProgramEvaluationControlService::parseLocal('2027-03-28T02:00'));
        $this->assertSame('2027-03-28T01:00:00Z', \App\Services\ProgramEvaluationControlService::iso(\App\Services\ProgramEvaluationControlService::parseLocal('2027-03-28T03:00')));
    }

    public function test_an_expired_evaluation_offers_only_validity_and_cancel_and_its_cancel_reads_expired_to_cancelled(): void
    {
        Mail::fake();
        [$course] = $this->workshop();
        $this->sweep();
        $this->at('2027-01-10 09:00:00');   // past the 30 days, stored status still open
        $this->as($this->manager());

        $this->getJson($this->url($course))->assertOk()->assertJsonPath('status', 'open')->assertJsonPath('effective_state', 'expired')
            ->assertJsonPath('allowed_actions', ['validity', 'cancel']);
        $this->postJson($this->url($course, 'pause'))->assertStatus(409)->assertJsonPath('effective_state', 'expired');
        $this->postJson($this->url($course, 'cancel'), ['confirmation' => 'CANCEL'])->assertOk()
            ->assertJsonPath('history.0.from_status', 'expired')->assertJsonPath('history.0.to_status', 'cancelled');
    }

    public function test_saving_the_same_validity_again_is_a_no_op_without_history(): void
    {
        [$course] = $this->workshop();
        $this->as($this->manager());
        $this->putJson($this->url($course, 'validity'), ['mode' => 'custom', 'custom_expires_at_local' => '2027-01-10T13:30'])->assertOk();
        $this->putJson($this->url($course, 'validity'), ['mode' => 'custom', 'custom_expires_at_local' => '2027-01-10T13:30'])->assertOk()
            ->assertJsonPath('expires_at', '2027-01-10T12:30:00Z');
        $this->putJson($this->url($course, 'validity'), ['mode' => '30d'])->assertOk();
        $this->putJson($this->url($course, 'validity'), ['mode' => '30d'])->assertOk();
        $this->assertSame(2, ProgramEvaluationControlEvent::query()->count());
        $this->assertSame(2, AuditLog::query()->where('action', 'PROGRAM_EVALUATION_VALIDITY')->count());
    }

    public function test_a_stale_round_is_skipped_as_superseded_without_touching_the_current_invitation_and_a_sent_log_is_never_withheld(): void
    {
        Mail::fake();
        [$course, [$u]] = $this->workshop();
        $realQueue = app('queue');
        Queue::fake();
        $this->sweep();
        $roundOne = Queue::pushed(SendLoggedEmailJob::class)->first();
        $this->assertSame(['invitation_id', 'mail_round'], array_values(array_intersect(array_keys(NotificationLog::query()->findOrFail($roundOne->logId)->payload), ['invitation_id', 'mail_round'])));
        $this->assertSame(1, NotificationLog::query()->findOrFail($roundOne->logId)->payload['mail_round']);

        // paused -> the round-1 job is withheld; reopened -> round 2 goes out
        $this->as($this->manager());
        $this->postJson($this->url($course, 'pause'))->assertOk();
        $roundOne->handle();
        $this->postJson($this->url($course, 'reopen'))->assertOk();
        Queue::swap($realQueue);
        $this->assertSame(1, $this->sweep()['resent']);
        $current = ProgramEvaluationInvitation::query()->firstOrFail();
        $this->assertSame(2, $current->mail_round);
        $this->assertCount(1, $this->tokens($u));

        // the round-1 job runs again (a retry / a replayed queue): stale -> superseded, nothing sent, the invitation untouched
        NotificationLog::query()->whereKey($roundOne->logId)->update(['status' => 'pending']);
        $before = $current->getAttributes();
        $roundOne->handle();
        $this->assertCount(1, $this->tokens($u));
        $this->assertSame('superseded', NotificationLog::query()->findOrFail($roundOne->logId)->payload['skip_reason']);
        $this->assertSame($before, $current->fresh()->getAttributes());

        // a log that was already sent is never withheld afterwards, even when the program is cancelled now
        $sentLog = NotificationLog::query()->where('type', 'program_evaluation_invite')->where('status', 'sent')->firstOrFail();
        $this->as($this->manager());
        $this->postJson($this->url($course, 'cancel'), ['confirmation' => 'CANCEL'])->assertOk();
        $this->assertNull(app(\App\Services\ProgramEvaluationControlService::class)->sendTimeVerdict($sentLog));
    }

    public function test_a_withheld_paused_mail_becomes_final_when_the_program_is_cancelled_or_unpublished_meanwhile(): void
    {
        Mail::fake();
        [$cancelled, [$a]] = $this->workshop();
        [$unpublished, [$b]] = $this->workshop();
        Queue::fake();
        $this->sweep();
        $this->as($this->manager());
        foreach ([$cancelled, $unpublished] as $c) {
            $this->postJson($this->url($c, 'pause'))->assertOk();
        }
        foreach (Queue::pushed(SendLoggedEmailJob::class) as $job) {
            $job->handle();
        }
        $this->assertSame(2, ProgramEvaluationInvitation::query()->where('mail_withheld_reason', 'evaluation_paused')->count());

        $this->postJson($this->url($cancelled, 'cancel'), ['confirmation' => 'CANCEL'])->assertOk();
        $this->postJson($this->url($unpublished, 'reopen'))->assertOk();
        $unpublished->forceFill(['status' => 'draft'])->save();

        $this->assertSame(2, $this->sweep(true)['withheld_final'], 'dry run: reported, nothing written');
        $this->assertSame(2, ProgramEvaluationInvitation::query()->where('mail_withheld_reason', 'evaluation_paused')->count());
        $stats = $this->sweep();
        $this->assertSame(2, $stats['withheld_final']);
        $this->assertSame(0, $stats['withheld_waiting']);
        $this->assertSame('evaluation_cancelled', ProgramEvaluationInvitation::query()->where('user_id', $a->id)->value('mail_withheld_reason'));
        $this->assertSame('program_unavailable', ProgramEvaluationInvitation::query()->where('user_id', $b->id)->value('mail_withheld_reason'));

        // republished later: still final, nothing re-sent
        $unpublished->forceFill(['status' => 'published'])->save();
        $this->assertSame(0, $this->sweep()['resent']);
        $this->assertCount(2, Queue::pushed(SendLoggedEmailJob::class));
    }

    public function test_the_program_mail_log_shows_the_precise_withheld_reason_in_arabic(): void
    {
        Mail::fake();
        [$course] = $this->workshop();
        Queue::fake();
        $this->sweep();
        $this->as($this->manager());
        $this->postJson($this->url($course, 'pause'))->assertOk();
        Queue::pushed(SendLoggedEmailJob::class)->first()->handle();

        $ledger = ProgramNotification::query()->firstOrFail();
        \App\Services\ProgramNotificationSender::refresh($ledger);
        $this->assertSame('evaluation_paused', $ledger->fresh()->error, 'refresh keeps the precise reason');

        $this->getJson("/api/admin/programs/{$course->id}/notifications")->assertOk()
            ->assertJsonPath('data.0.status', 'skipped')
            ->assertJsonPath('data.0.error', 'لم تُرسل لأن تقييم البرنامج كان موقوفًا مؤقتًا؛ تُرسل دعوة جديدة مرة واحدة بعد إعادة فتحه.');
    }

    public function test_another_mail_type_skipped_by_the_email_settings_keeps_its_old_reason_text(): void
    {
        [$course, [$u]] = $this->workshop();
        // what EmailService writes when EmailDeliveryPolicy stops a schedule mail: payload.skip_reason = not_eligible, no withheld_by
        $log = NotificationLog::query()->create([
            'uuid' => (string) Str::uuid(), 'user_id' => $u->id, 'channel' => 'email', 'type' => 'program_schedule_update',
            'recipient' => $u->email, 'subject' => 'x', 'status' => 'skipped_user_preference',
            'payload' => ['skip_reason' => 'not_eligible', 'skipped_at_send' => true],
        ]);
        $ledger = ProgramNotification::query()->create([
            'course_id' => $course->id, 'type' => 'program_schedule_update', 'recipient_user_id' => $u->id, 'recipient_email' => $u->email,
            'dedupe_key' => 'test:schedule:'.$u->id, 'status' => ProgramNotification::SKIPPED, 'notification_log_id' => $log->id,
            'error' => 'skipped_user_preference',
        ]);

        \App\Services\ProgramNotificationSender::refresh($ledger);
        $this->assertSame('skipped_user_preference', $ledger->fresh()->error, 'only an evaluation-withheld log keeps its own reason');

        $this->as($this->manager());
        $this->getJson("/api/admin/programs/{$course->id}/notifications")->assertOk()
            ->assertJsonPath('data.0.status', 'skipped')
            ->assertJsonPath('data.0.error', 'أوقف المستلم هذا النوع من الرسائل في تفضيلاته.');
    }
}
