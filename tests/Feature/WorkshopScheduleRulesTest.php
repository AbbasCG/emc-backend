<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A one-session program (workshop / «ورشة / لقاء واحد») happens on one day: the end date follows the start date and the end time comes
 * after the start time on that day. Multi-day programs keep their rules exactly. The same code path serves create, update and the draft
 * saved together with an instructor invitation (that is just an update of a draft), so one set of tests covers all three.
 */
class WorkshopScheduleRulesTest extends TestCase
{
    use RefreshDatabase;

    private const DATE_MSG = 'تاريخ انتهاء الورشة يجب أن يكون نفس تاريخ البداية';

    private const TIME_MSG = 'وقت انتهاء الورشة يجب أن يكون بعد وقت البداية وفي نفس يوم البداية';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true, 'email_verified_at' => now()->subDay()]));
    }

    /** The fields the form sends for a workshop. */
    private function workshop(array $over = []): array
    {
        return array_merge([
            'title' => 'ورشة الجدولة', 'status' => 'draft', 'program_type' => 'workshop', 'session_format' => 'ورشة / لقاء واحد',
        ], $over);
    }

    private function create(array $payload)
    {
        return $this->postJson('/api/admin/courses', $payload);
    }

    private function saved(string $title = 'ورشة الجدولة'): Course
    {
        return Course::query()->where('title', $title)->firstOrFail();
    }

    public function test_a_workshop_without_an_end_date_gets_the_start_date_as_its_end_date(): void
    {
        $this->create($this->workshop(['start_date' => '2026-12-17']))->assertSuccessful();
        $this->assertSame('2026-12-17', $this->saved()->end_date->format('Y-m-d'));
        $this->assertSame('1 يوم', $this->saved()->duration, 'the one-session defaults still apply');

        // a blank end date counts as omitted
        $this->create($this->workshop(['title' => 'ورشة ثانية', 'start_date' => '2026-12-18', 'end_date' => '']))->assertSuccessful();
        $this->assertSame('2026-12-18', $this->saved('ورشة ثانية')->end_date->format('Y-m-d'));
    }

    public function test_a_matching_end_date_and_valid_times_are_accepted_and_stored(): void
    {
        $this->create($this->workshop(['start_date' => '2026-12-17', 'end_date' => '2026-12-17', 'start_time' => '18:00', 'end_time' => '20:00']))->assertSuccessful();

        $c = $this->saved();
        $this->assertSame('2026-12-17', $c->end_date->format('Y-m-d'));
        $this->assertSame('18:00', substr((string) $c->start_time, 0, 5));
        $this->assertSame('20:00', substr((string) $c->end_time, 0, 5));
    }

    public function test_a_workshop_end_date_on_another_day_is_refused(): void
    {
        $this->create($this->workshop(['start_date' => '2026-12-17', 'end_date' => '2026-12-18']))
            ->assertStatus(422)->assertJsonValidationErrors(['end_date'])->assertJsonPath('errors.end_date.0', self::DATE_MSG);
        $this->assertSame(0, Course::query()->count());
    }

    public function test_an_end_time_that_is_not_after_the_start_time_is_refused(): void
    {
        foreach (['18:00', '17:59'] as $end) {
            $this->create($this->workshop(['start_date' => '2026-12-17', 'start_time' => '18:00', 'end_time' => $end]))
                ->assertStatus(422)->assertJsonPath('errors.end_time.0', self::TIME_MSG);
        }
        $this->assertSame(0, Course::query()->count());
    }

    public function test_an_end_time_without_a_start_time_is_refused(): void
    {
        $this->create($this->workshop(['start_date' => '2026-12-17', 'end_time' => '20:00']))
            ->assertStatus(422)->assertJsonPath('errors.end_time.0', self::TIME_MSG);
    }

    public function test_updating_only_the_start_date_moves_the_end_date_with_it(): void
    {
        $this->create($this->workshop(['start_date' => '2026-12-17', 'end_date' => '2026-12-17', 'start_time' => '18:00', 'end_time' => '20:00']))->assertSuccessful();
        $id = $this->saved()->id;

        // the request does not even say it is a workshop: the saved program decides
        $this->putJson("/api/admin/courses/{$id}", ['start_date' => '2026-12-24'])->assertSuccessful();

        $c = $this->saved();
        $this->assertSame('2026-12-24', $c->start_date->format('Y-m-d'));
        $this->assertSame('2026-12-24', $c->end_date->format('Y-m-d'));
        $this->assertSame('20:00', substr((string) $c->end_time, 0, 5), 'the times are left alone');
    }

    public function test_an_update_that_touches_neither_date_leaves_both_alone(): void
    {
        $this->create($this->workshop(['start_date' => '2026-12-17', 'end_date' => '2026-12-17']))->assertSuccessful();
        $id = $this->saved()->id;

        $this->putJson("/api/admin/courses/{$id}", ['notes' => 'ملاحظة'])->assertSuccessful();

        $this->assertSame('2026-12-17', $this->saved()->start_date->format('Y-m-d'));
        $this->assertSame('2026-12-17', $this->saved()->end_date->format('Y-m-d'));
    }

    public function test_an_update_cannot_split_a_saved_workshop_over_two_days_or_break_its_times(): void
    {
        $this->create($this->workshop(['start_date' => '2026-12-17', 'end_date' => '2026-12-17', 'start_time' => '18:00', 'end_time' => '20:00']))->assertSuccessful();
        $id = $this->saved()->id;

        $this->putJson("/api/admin/courses/{$id}", ['end_date' => '2026-12-19'])->assertStatus(422)->assertJsonPath('errors.end_date.0', self::DATE_MSG);
        // a later start time with the saved end time left as it is would end before it starts
        $this->putJson("/api/admin/courses/{$id}", ['start_time' => '21:00'])->assertStatus(422)->assertJsonPath('errors.end_time.0', self::TIME_MSG);
        $this->putJson("/api/admin/courses/{$id}", ['start_time' => '21:00', 'end_time' => '22:30'])->assertSuccessful();

        $this->assertSame('2026-12-17', $this->saved()->end_date->format('Y-m-d'));
        $this->assertSame('22:30', substr((string) $this->saved()->end_time, 0, 5));
    }

    public function test_the_draft_saved_with_an_invitation_never_fails_on_a_missing_end_date(): void
    {
        // «حفظ المسودة مع الدعوة» = the same create / update with status draft and only what the form has filled in so far
        $this->create($this->workshop(['title' => 'مسودة الدعوة']))->assertSuccessful();
        $id = $this->saved('مسودة الدعوة')->id;

        $this->putJson("/api/admin/courses/{$id}", $this->workshop(['title' => 'مسودة الدعوة', 'start_date' => '2026-12-17', 'start_time' => '18:00', 'end_time' => '20:00']))->assertSuccessful();

        $c = $this->saved('مسودة الدعوة');
        $this->assertSame('draft', $c->status);
        $this->assertSame('2026-12-17', $c->end_date->format('Y-m-d'));
    }

    public function test_multi_day_programs_keep_their_rules_exactly(): void
    {
        $this->create(['title' => 'دورة أسابيع', 'status' => 'draft', 'program_type' => 'course', 'start_date' => '2026-12-17', 'end_date' => '2027-01-14', 'start_time' => '18:00', 'end_time' => '20:00'])->assertSuccessful();
        $c = $this->saved('دورة أسابيع');
        $this->assertSame('2027-01-14', $c->end_date->format('Y-m-d'));

        // no new constraints: an end time before the start time and a missing end date are what they always were
        $this->create(['title' => 'دورة مسائية', 'status' => 'draft', 'program_type' => 'course', 'start_date' => '2026-12-17', 'start_time' => '22:00', 'end_time' => '01:00'])->assertSuccessful();
        $this->assertNull($this->saved('دورة مسائية')->end_date);

        $this->putJson("/api/admin/courses/{$c->id}", ['start_date' => '2026-12-20'])->assertSuccessful();
        $this->assertSame('2027-01-14', $this->saved('دورة أسابيع')->end_date->format('Y-m-d'), 'the end date does not follow');
    }

    public function test_an_update_sending_only_the_start_time_is_checked_against_the_saved_end_time(): void
    {
        $this->create($this->workshop(['start_date' => '2026-12-17', 'start_time' => '18:00', 'end_time' => '20:00']))->assertSuccessful();
        $id = $this->saved()->id;

        $this->putJson("/api/admin/courses/{$id}", ['start_time' => '20:00'])->assertStatus(422)->assertJsonPath('errors.end_time.0', self::TIME_MSG);
        $this->putJson("/api/admin/courses/{$id}", ['start_time' => '19:00'])->assertSuccessful();
        $this->assertSame('19:00', substr((string) $this->saved()->start_time, 0, 5));
    }

    public function test_an_update_sending_only_the_end_time_is_checked_against_the_saved_start_time(): void
    {
        $this->create($this->workshop(['start_date' => '2026-12-17', 'start_time' => '18:00', 'end_time' => '20:00']))->assertSuccessful();
        $id = $this->saved()->id;

        $this->putJson("/api/admin/courses/{$id}", ['end_time' => '17:30'])->assertStatus(422)->assertJsonPath('errors.end_time.0', self::TIME_MSG);
        $this->putJson("/api/admin/courses/{$id}", ['end_time' => '21:15'])->assertSuccessful();
        $this->assertSame('21:15', substr((string) $this->saved()->end_time, 0, 5));
    }

    public function test_an_explicit_null_end_time_clears_it_and_never_falls_back_to_the_saved_one(): void
    {
        $this->create($this->workshop(['start_date' => '2026-12-17', 'start_time' => '18:00', 'end_time' => '20:00']))->assertSuccessful();
        $id = $this->saved()->id;

        // a later start time would clash with the SAVED end time, but the request says «no end time»: allowed, and cleared
        $this->putJson("/api/admin/courses/{$id}", ['start_time' => '21:00', 'end_time' => null])->assertSuccessful();

        $c = $this->saved();
        $this->assertSame('21:00', substr((string) $c->start_time, 0, 5));
        $this->assertNull($c->end_time);

        // start time alone with no end time is fine on create too
        $this->create($this->workshop(['title' => 'بلا نهاية', 'start_date' => '2026-12-18', 'start_time' => '10:00', 'end_time' => null]))->assertSuccessful();
        $this->assertNull($this->saved('بلا نهاية')->end_time);
    }

    public function test_a_legacy_workshop_with_an_end_time_but_no_start_time_is_rejected_when_its_times_are_edited(): void
    {
        $legacy = Course::factory()->create([
            'title' => 'ورشة قديمة', 'status' => 'draft', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'start_date' => '2026-12-17', 'end_date' => '2026-12-17', 'start_time' => null, 'end_time' => '20:00:00',
        ]);

        $this->putJson("/api/admin/courses/{$legacy->id}", ['end_time' => '21:00'])->assertStatus(422)->assertJsonPath('errors.end_time.0', self::TIME_MSG);
        $this->putJson("/api/admin/courses/{$legacy->id}", ['start_time' => null, 'end_time' => '20:00'])->assertStatus(422)->assertJsonPath('errors.end_time.0', self::TIME_MSG);
        // fixing it with a proper pair works
        $this->putJson("/api/admin/courses/{$legacy->id}", ['start_time' => '18:00', 'end_time' => '20:00'])->assertSuccessful();
    }

    public function test_re_sending_a_saved_workshop_as_a_course_makes_it_multi_day(): void
    {
        $this->create($this->workshop(['start_date' => '2026-12-17', 'start_time' => '18:00', 'end_time' => '20:00']))->assertSuccessful();
        $id = $this->saved()->id;

        // the request classifies the program, so the saved session format no longer decides: no same-day rule applies
        $this->putJson("/api/admin/courses/{$id}", ['program_type' => 'course', 'start_date' => '2026-12-17', 'end_date' => '2027-01-21', 'start_time' => '22:00', 'end_time' => '01:00'])->assertSuccessful();

        $c = $this->saved();
        $this->assertSame('2027-01-21', $c->end_date->format('Y-m-d'));
        $this->assertSame('course', $c->program_type);

        // while a request that says nothing about the classification still sees the saved workshop
        $this->create($this->workshop(['title' => 'ورشة ثابتة', 'start_date' => '2026-12-17']))->assertSuccessful();
        $this->putJson('/api/admin/courses/'.$this->saved('ورشة ثابتة')->id, ['end_date' => '2027-01-21'])->assertStatus(422)->assertJsonPath('errors.end_date.0', self::DATE_MSG);
    }
}
