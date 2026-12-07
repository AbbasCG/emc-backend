<?php

namespace Tests\Feature;

use App\Jobs\SendLoggedEmailJob;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\CourseSlugAlias;
use App\Models\Instructor;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Services\CalendarService;
use App\Services\ProgramMailBuilder;
use App\Services\ProgramOccurrenceService;
use App\Support\ProgramSlug;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\FakesStripe;
use Tests\TestCase;

/**
 * Readable, name-based program links (`/programs/التسويق-الرقمي`), old slugs kept as aliases so sent links keep working, and the clean
 * calendar text (SUMMARY / DESCRIPTION / Google details) and file names.
 */
class ProgramCanonicalSlugTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    private const LINK = 'https://meet.example.test/room/secret-123';

    private const RLE = "\u{202B}";

    private const PDF = "\u{202C}";

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        Queue::fake([SendLoggedEmailJob::class]);
        config(['program_journey.frontend_url' => 'https://app.emc.test']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        $this->restoreStripe();
        parent::tearDown();
    }

    private function rtl(string $line): string
    {
        return self::RLE.$line.self::PDF;
    }

    private function admin(): User
    {
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'email_verified_at' => now()->subDay()]);
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function workshop(array $over = []): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(array_merge([
            'status' => 'published', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'location_type' => 'online', 'meeting_link' => self::LINK, 'capacity' => 20, 'registration_open' => true,
        ], $over)));
    }

    private function occurrence(Course $course, string $starts, string $ends, array $over = []): ProgramOccurrence
    {
        return ProgramOccurrence::query()->create(array_merge([
            'course_id' => $course->id, 'code' => app(ProgramOccurrenceService::class)->newCode(),
            'sequence' => (int) ProgramOccurrence::query()->where('course_id', $course->id)->max('sequence') + 1,
            'starts_at' => $starts, 'ends_at' => $ends, 'schedule_timezone' => 'Europe/Amsterdam', 'status' => 'scheduled', 'revision' => 0,
        ], $over));
    }

    // ── the slug itself ──────────────────────────────────────────────────────

    public function test_titles_become_readable_slugs_in_their_own_script(): void
    {
        $this->assertSame('التسويق-الرقمي', ProgramSlug::fromTitle('التسويق الرقمي'));
        $this->assertSame('digital-marketing', ProgramSlug::fromTitle('Digital Marketing'));
        $this->assertSame('ورشة-excel-للمبتدئين', ProgramSlug::fromTitle('ورشة Excel للمبتدئين'));
        $this->assertSame('التسويق-الرقمي-2026', ProgramSlug::fromTitle('التَّسْوِيـــقُ الرَّقْمِيّ ٢٠٢٦'), 'diacritics + tatweel dropped, Arabic-Indic digits → 0-9');
        $this->assertSame('دورة-القيادة-المستوى-2', ProgramSlug::fromTitle('«دورة» القيادة!! 🚀 (المستوى ۲)'));
        $this->assertSame('cafe-resume-strasse', ProgramSlug::fromTitle('Café Résumé — Straße'));
        $this->assertSame('', ProgramSlug::fromTitle(' -- '));

        $long = ProgramSlug::fromTitle(str_repeat('كلمة طويلة ', 20));
        $this->assertLessThanOrEqual(ProgramSlug::MAX_LENGTH, mb_strlen($long));
        $this->assertStringEndsWith('طويلة', $long, 'cut at a hyphen, never inside a word');

        // an admin's typed slug: Arabic is accepted as Arabic (also when pasted percent-encoded)
        $this->assertSame('التسويق-الرقمي', ProgramSlug::normalizeInput('التسويق الرقمي'));
        $this->assertSame('التسويق', ProgramSlug::normalizeInput(rawurlencode('التسويق')));
    }

    public function test_a_clash_gets_a_number_and_an_alias_or_a_deleted_program_blocks_reuse(): void
    {
        $this->assertSame(ProgramSlug::FALLBACK, ProgramSlug::unique(''));

        $a = Course::factory()->create(['title' => 'التسويق الرقمي', 'slug' => 'التسويق-الرقمي']);
        $this->assertSame('التسويق-الرقمي-2', ProgramSlug::unique(ProgramSlug::fromTitle('التسويق الرقمي!')));
        $this->assertSame('التسويق-الرقمي', ProgramSlug::unique('التسويق-الرقمي', $a->id), 'its own slug is free for itself');

        CourseSlugAlias::query()->create(['course_id' => $a->id, 'slug' => 'altsoyk-alrkmy']);
        $this->assertSame('altsoyk-alrkmy-2', ProgramSlug::unique('altsoyk-alrkmy'), "another course's alias is taken");
        $this->assertSame('altsoyk-alrkmy', ProgramSlug::unique('altsoyk-alrkmy', $a->id), 'its own alias may be taken back');

        $gone = Course::factory()->create(['title' => 'Old', 'slug' => 'old-program']);
        $gone->delete();
        $this->assertSame('old-program-2', ProgramSlug::unique('old-program'), 'a soft-deleted program keeps its slug');
    }

    // ── admin create / edit, aliases, resolution ─────────────────────────────

    public function test_admin_create_edit_and_old_links_keep_working(): void
    {
        $this->admin();

        $created = $this->postJson('/api/admin/courses', ['title' => 'التسويق الرقمي', 'status' => 'draft'])->assertSuccessful();
        $id = (int) $created->json('data.id');
        $this->assertSame('التسويق-الرقمي', Course::query()->find($id)->slug);

        // a different title that reads the same gets -2 (no 422)
        $second = $this->postJson('/api/admin/courses', ['title' => 'التسويق الرقمي!', 'status' => 'draft'])->assertSuccessful();
        $this->assertSame('التسويق-الرقمي-2', Course::query()->find((int) $second->json('data.id'))->slug);

        // a title edit never changes the link
        $this->putJson('/api/admin/courses/'.$id, ['title' => 'التسويق الرقمي المتقدم'])->assertSuccessful();
        $this->assertSame('التسويق-الرقمي', Course::query()->find($id)->slug);

        // an explicit slug edit: normalized, and the old slug becomes an alias
        $this->putJson('/api/admin/courses/'.$id, ['slug' => 'Digital Marketing'])->assertSuccessful();
        $course = Course::query()->find($id);
        $this->assertSame('digital-marketing', $course->slug);
        $this->assertTrue(CourseSlugAlias::query()->where('course_id', $id)->where('slug', 'التسويق-الرقمي')->exists());

        // an alias of this course cannot be taken by another one
        $this->putJson('/api/admin/courses/'.$second->json('data.id'), ['slug' => 'التسويق الرقمي'])
            ->assertStatus(422)->assertJsonPath('errors.slug.0', 'هذا الرابط مستخدم لبرنامج آخر.');
        $this->postJson('/api/admin/courses', ['title' => 'برنامج ثالث', 'slug' => 'digital-marketing', 'status' => 'draft'])
            ->assertStatus(422)->assertJsonPath('errors.slug.0', 'هذا الرابط مستخدم لبرنامج آخر.');

        // publish it (free) and read it through the OLD slug: same course, canonical slug in the payload
        Course::withoutEvents(fn () => $course->forceFill(['status' => 'published', 'type' => 'free', 'is_paid' => false, 'price' => 0, 'finance_approval_status' => 'not_required'])->save());
        Sanctum::actingAs(User::factory()->create(['role' => 'student', 'is_active' => true]));
        $this->getJson('/api/programs/'.rawurlencode('التسويق-الرقمي').'/share')->assertOk()
            ->assertJsonPath('program.id', $id)
            ->assertJsonPath('program.slug', 'digital-marketing')
            ->assertJsonPath('program.canonical_slug', 'digital-marketing')
            ->assertJsonPath('program.via_alias', true)
            ->assertJsonPath('links.share_url', 'https://app.emc.test/programs/digital-marketing');
        $this->getJson('/api/programs/digital-marketing/share')->assertOk()->assertJsonPath('program.via_alias', false);
        $this->getJson('/api/courses/'.rawurlencode('التسويق-الرقمي'))->assertOk()
            ->assertJsonPath('data.slug', 'digital-marketing')->assertJsonPath('canonical_slug', 'digital-marketing')->assertJsonPath('via_alias', true);
        $this->getJson('/api/programs/no-such-program/share')->assertNotFound();

        // renaming back to its own alias removes that alias (the slug lives in one place) and keeps the other one
        $course->refresh()->update(['slug' => 'التسويق-الرقمي']);
        $this->assertFalse(CourseSlugAlias::query()->where('slug', 'التسويق-الرقمي')->exists());
        $this->assertTrue(CourseSlugAlias::query()->where('course_id', $id)->where('slug', 'digital-marketing')->exists());
    }

    public function test_join_works_through_an_old_slug(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-10 12:00:00', 'UTC'));
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        $course = $this->workshop(['title' => 'ورشة الانضمام', 'slug' => 'wrsh-alandmam']);
        $this->occurrence($course, '2026-09-10 12:05:00', '2026-09-10 14:00:00');
        $course->update(['slug' => ProgramSlug::unique(ProgramSlug::fromTitle($course->title), $course->id)]);
        $this->assertSame('ورشة-الانضمام', $course->fresh()->slug);

        $user = User::factory()->create(['role' => 'student', 'is_active' => true, 'email_verified_at' => now()->subDay()]);
        Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $user->id, 'course_id' => $course->id, 'full_name' => $user->name, 'email' => $user->email, 'phone' => '0500000000', 'status' => 'registered',
        ]));
        Sanctum::actingAs($user);

        $this->postJson('/api/programs/wrsh-alandmam/join')->assertOk()->assertJsonPath('url', self::LINK);
        $this->postJson('/api/programs/'.rawurlencode('ورشة-الانضمام').'/join')->assertOk()->assertJsonPath('url', self::LINK);
    }

    // ── calendar text ────────────────────────────────────────────────────────

    private function instructor(): Instructor
    {
        $user = User::factory()->create(['role' => 'instructor', 'is_active' => true, 'name' => 'منى الخالدي']);

        return Instructor::query()->create(['user_id' => $user->id, 'name' => 'منى الخالدي', 'title' => 't', 'bio' => 'b']);
    }

    /** The unfolded content lines of an ICS body. @return list<string> */
    private function lines(string $ics): array
    {
        return explode("\r\n", rtrim(preg_replace("/\r\n[ \t]/", '', $ics), "\r\n"));
    }

    public function test_workshop_event_summary_description_and_google_details(): void
    {
        $c = Course::factory()->create([
            'status' => 'draft', 'title' => 'التسويق الرقمي', 'slug' => 'التسويق-الرقمي', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'start_date' => '2027-03-10', 'end_date' => '2027-03-10', 'start_time' => '18:00', 'end_time' => '20:00',
            'location_type' => 'online', 'meeting_link' => self::LINK, 'instructor_id' => $this->instructor()->id,
        ]);
        $o = ProgramOccurrence::query()->where('course_id', $c->id)->firstOrFail();
        $cal = app(CalendarService::class);
        $url = 'https://app.emc.test/programs/'.rawurlencode('التسويق-الرقمي');

        $this->assertSame('ورشة · التسويق الرقمي', $cal->programSummary($c, $o));
        $this->assertSame(implode("\n", [
            $this->rtl('ورشة التسويق الرقمي'),
            $this->rtl('المدرّب — منى الخالدي'),
            $this->rtl('طريقة التقديم — عن بُعد عبر EMC'),
            '',
            $this->rtl('افتح صفحة الورشة في EMC، ثم اضغط «انضم الآن» عند إتاحة الدخول.'),
            $url,
        ]), $cal->programDescription($c, $o, 'منى الخالدي'));

        $lines = $this->lines($cal->programIcs($c, [$o], 'منى الخالدي'));
        $this->assertContains('SUMMARY:ورشة · التسويق الرقمي', $lines, 'SUMMARY is not direction-wrapped');
        $this->assertContains('URL:'.$url, $lines);
        $this->assertContains('UID:emc-program-'.$o->id.'@emc.sa', $lines);
        $description = collect($lines)->first(fn ($l) => str_starts_with($l, 'DESCRIPTION:'));
        $this->assertSame('DESCRIPTION:'.$this->rtl('ورشة التسويق الرقمي').'\\n'.$this->rtl('المدرّب — منى الخالدي'), substr($description, 0, strlen('DESCRIPTION:'.$this->rtl('ورشة التسويق الرقمي').'\\n'.$this->rtl('المدرّب — منى الخالدي'))));
        $this->assertStringEndsWith('\\n'.$url, $description, 'the bare URL is the last line, unwrapped');
        $this->assertStringNotContainsString('secret-123', implode("\n", $lines));

        parse_str((string) parse_url($cal->programGoogleLink($c, $o, 'منى الخالدي'), PHP_URL_QUERY), $q);
        $this->assertSame('ورشة · التسويق الرقمي', $q['text']);
        $details = explode("\n", $q['details']);
        $this->assertSame($this->rtl('<a href="'.$url.'">ورشة التسويق الرقمي</a>'), $details[0]);
        $this->assertSame($url, end($details));
        $this->assertSame('', $details[3]);
        $this->assertStringNotContainsString('meet.example.test', $q['details']);

        // a title that already starts with the kind is not prefixed twice
        $c->title = 'ورشة الإكسل';
        $this->assertSame('ورشة الإكسل', $cal->programSummary($c, $o));
        $this->assertSame('ورشة-الإكسل.ics', ProgramMailBuilder::calendarFileName($c));
    }

    public function test_course_meeting_and_in_person_venue(): void
    {
        $c = Course::factory()->create(['status' => 'draft', 'title' => 'إدارة المشاريع', 'slug' => 'إدارة-المشاريع', 'program_type' => 'course',
            'location_type' => 'offline', 'location' => 'قاعة أمستردام, المبنى 2', 'meeting_link' => self::LINK]);
        $svc = app(ProgramOccurrenceService::class);
        $session = CourseSession::query()->create(['course_id' => $c->id, 'title' => 'التخطيط', 'start_at' => '2027-03-10 17:00:00', 'end_at' => '2027-03-10 19:00:00', 'status' => 'scheduled']);
        $svc->syncFromCourseSession($session, false);
        $o = ProgramOccurrence::query()->where('course_id', $c->id)->firstOrFail();
        $cal = app(CalendarService::class);
        $url = 'https://app.emc.test/programs/'.rawurlencode('إدارة-المشاريع').'/sessions/'.$o->code;

        $this->assertSame('دورة · إدارة المشاريع — التخطيط', $cal->programSummary($c, $o));
        $this->assertSame(implode("\n", [
            $this->rtl('دورة إدارة المشاريع'),
            $this->rtl('اللقاء — التخطيط'),
            $this->rtl('طريقة التقديم — حضوري'),
            $this->rtl('المكان — قاعة أمستردام, المبنى 2'),
            '',
            $this->rtl('افتح صفحة اللقاء في EMC لتفاصيل الحضور.'),
            $url,
        ]), $cal->programDescription($c, $o));

        $lines = $this->lines($cal->programIcs($c, [$o]));
        $this->assertContains('URL:'.$url, $lines);
        $this->assertContains('LOCATION:قاعة أمستردام\\, المبنى 2', $lines);

        $this->assertSame('دورة-إدارة-المشاريع.ics', ProgramMailBuilder::calendarFileName($c));
        $this->assertSame('دورة-إدارة-المشاريع-اللقاء-1.ics', ProgramMailBuilder::calendarFileName($c, $o));
        $this->assertSame('دورة-إدارة-المشاريع-الجدول.ics', ProgramMailBuilder::calendarFileName($c, null, 'schedule'));
        $this->assertSame('دورة-إدارة-المشاريع-تحديث.ics', ProgramMailBuilder::calendarFileName($c, null, 'update'));

        $c->title = 'Project Management';
        $this->assertSame('project-management.ics', ProgramMailBuilder::calendarFileName($c));
        $this->assertSame('project-management-session-1.ics', ProgramMailBuilder::calendarFileName($c, $o));
        $this->assertSame('project-management-schedule.ics', ProgramMailBuilder::calendarFileName($c, null, 'schedule'));
        $this->assertSame('project-management-update.ics', ProgramMailBuilder::calendarFileName($c, null, 'update'));
        $c->title = '🚀';
        $this->assertSame('emc-program-'.$c->id.'.ics', ProgramMailBuilder::calendarFileName($c));
    }

    public function test_the_download_carries_a_readable_utf8_file_name_with_an_ascii_fallback(): void
    {
        $user = User::factory()->create(['role' => 'instructor', 'is_active' => true]);
        $inst = Instructor::query()->create(['user_id' => $user->id, 'name' => 'م', 'title' => 't', 'bio' => 'b']);
        $c = Course::factory()->create([
            'status' => 'draft', 'title' => 'التسويق الرقمي', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'start_date' => '2027-03-10', 'end_date' => '2027-03-10', 'start_time' => '18:00', 'end_time' => '20:00', 'location_type' => 'online',
            'instructor_id' => $inst->id,
        ]);
        $c->update(['status' => 'published']);
        $o = ProgramOccurrence::query()->where('course_id', $c->id)->firstOrFail();

        $r = $this->get(URL::signedRoute('programs.occurrence.ics', ['course' => $c->id, 'occurrence' => $o->id]))->assertOk();
        $disposition = (string) $r->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment;', $disposition);
        $this->assertStringContainsString('filename=emc-program-'.$c->id.'-1.ics', $disposition);
        $this->assertStringContainsString("filename*=utf-8''".rawurlencode('ورشة-التسويق-الرقمي.ics'), $disposition);

        $r = $this->get(URL::signedRoute('programs.course.ics', ['course' => $c->id]))->assertOk();
        $this->assertStringContainsString("filename*=utf-8''".rawurlencode('ورشة-التسويق-الرقمي.ics'), (string) $r->headers->get('Content-Disposition'));
    }

    // ── conversion command ───────────────────────────────────────────────────

    public function test_the_command_dry_run_changes_nothing_and_the_real_run_converts_arabic_titles_only(): void
    {
        $ar = Course::factory()->create(['title' => 'التسويق الرقمي', 'slug' => 'altsoyk-alrkmy']);
        $en = Course::factory()->create(['title' => 'Digital Marketing', 'slug' => 'digital-marketing-old-123']);
        $done = Course::factory()->create(['title' => 'القيادة', 'slug' => 'القيادة-2']);

        $this->artisan('programs:canonical-slugs', ['--dry-run' => true])
            ->expectsTable(['id', 'old', 'new'], [[$ar->id, 'altsoyk-alrkmy', 'التسويق-الرقمي']])
            ->assertSuccessful();
        $this->assertSame('altsoyk-alrkmy', $ar->fresh()->slug);
        $this->assertSame(0, CourseSlugAlias::query()->count());

        $this->artisan('programs:canonical-slugs')->assertSuccessful();
        $this->assertSame('التسويق-الرقمي', $ar->fresh()->slug);
        $this->assertSame('digital-marketing-old-123', $en->fresh()->slug, 'English titles are not touched');
        $this->assertSame('القيادة-2', $done->fresh()->slug, 'already a form of its title slug');
        $this->assertTrue(CourseSlugAlias::query()->where('course_id', $ar->id)->where('slug', 'altsoyk-alrkmy')->exists());
        [$found, $viaAlias] = ProgramSlug::resolve('altsoyk-alrkmy');
        $this->assertTrue($found->is($ar));
        $this->assertTrue($viaAlias);
    }

    // ── review round ─────────────────────────────────────────────────────────

    public function test_course_page_links_and_the_stripe_redirect_encode_an_arabic_slug(): void
    {
        config(['app.frontend_url' => 'https://app.emc.test']);
        $enc = rawurlencode('التسويق-الرقمي');
        $this->assertSame('https://app.emc.test/courses/'.$enc.'?payment=cancelled', \App\Support\ProgramLinks::coursePageUrl(new Course(['slug' => 'التسويق-الرقمي']), ['payment' => 'cancelled']));
        $this->assertSame('https://app.emc.test/courses', \App\Support\ProgramLinks::coursePageUrlForSlug(''));

        Mail::fake();
        $this->fakeStripe();
        $course = Course::factory()->paid(60)->create(['registration_open' => true, 'status' => 'published', 'title' => 'التسويق الرقمي', 'slug' => 'التسويق-الرقمي', 'finance_approval_status' => 'approved']);
        $payer = User::factory()->create(['role' => 'student', 'is_active' => true, 'email_verified_at' => now()->subDay()]);
        $this->actingAs($payer, 'sanctum')->postJson("/api/courses/{$course->id}/checkout", [])->assertOk();

        $call = collect($this->stripeCalls)->first(fn ($c) => str_contains($c['url'], 'checkout/sessions'));
        $this->assertNotNull($call, 'a checkout session was requested');
        $this->assertSame('https://app.emc.test/courses/'.$enc.'?payment=cancelled', $call['params']['cancel_url']);
        $this->assertSame('https://app.emc.test/dashboard/student/payment-success?session_id={CHECKOUT_SESSION_ID}', $call['params']['success_url']);
        $this->assertMatchesRegularExpression('/^[\x21-\x7E]+$/', $call['params']['cancel_url'], 'ASCII only');
    }

    public function test_google_details_escape_every_line_and_only_the_heading_is_a_link(): void
    {
        $c = Course::factory()->create(['status' => 'draft', 'title' => 'Q&A <live>', 'slug' => 'qa-live', 'program_type' => 'course',
            'location_type' => 'offline', 'location' => 'Hall <b>1</b> & "2"']);
        $o = $this->occurrence($c, '2027-03-10 17:00:00', '2027-03-10 19:00:00', ['title' => '<script>x</script>']);
        $evil = '<a href="https://evil.example">x</a>';

        parse_str((string) parse_url(app(CalendarService::class)->programGoogleLink($c, $o, $evil), PHP_URL_QUERY), $q);
        $d = $q['details'];
        $this->assertSame(1, substr_count($d, '<a '), 'only the heading anchor is real HTML');
        $this->assertStringNotContainsString('evil.example">', $d);
        $this->assertStringContainsString('&lt;a href=&quot;https://evil.example&quot;&gt;x&lt;/a&gt;', $d);
        $this->assertStringContainsString('>دورة Q&amp;A &lt;live&gt;</a>', $d);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $d);
        $this->assertStringContainsString('Hall &lt;b&gt;1&lt;/b&gt; &amp; &quot;2&quot;', $d);
        $this->assertStringNotContainsString('<script>', $d);
        $this->assertStringNotContainsString('<b>', $d);

        // the .ics stays plain text (RFC escaping only)
        $this->assertStringContainsString($evil, app(CalendarService::class)->programDescription($c, $o, $evil));
    }

    public function test_catalog_import_updates_the_program_behind_an_old_slug_instead_of_stealing_it(): void
    {
        $this->admin();
        $course = Course::factory()->create(['title' => 'Digital Marketing', 'slug' => 'digital-marketing', 'program_type' => 'course']);
        $course->update(['slug' => 'التسويق-الرقمي']);   // renamed: the sheet's old key is now an alias

        $row = ['النوع' => 'دورة', 'العنوان' => 'Digital Marketing 2', 'المعرف اللاتيني (slug)' => 'digital-marketing', 'المستوى' => 'مبتدئ', 'الحالة' => 'مسودة'];
        $this->postJson('/api/admin/catalog-import', ['dry_run' => false, 'rows' => [$row]])->assertOk()
            ->assertJsonPath('data.summary.updated', 1)->assertJsonPath('data.summary.created', 0);

        $this->assertSame(1, Course::query()->where('title', 'Digital Marketing 2')->count());
        $this->assertSame('التسويق-الرقمي', $course->fresh()->slug, 'its current slug is kept');
        $this->assertSame('Digital Marketing 2', $course->fresh()->title);
        $this->assertFalse(Course::withTrashed()->where('slug', 'digital-marketing')->exists(), 'no duplicate took the old link');
    }

    public function test_the_public_workshop_endpoint_resolves_an_alias_and_names_the_canonical_slug(): void
    {
        $w = $this->workshop(['title' => 'ورشة الإكسل', 'slug' => 'wrsh-alexcel', 'program_type' => 'workshop', 'type' => 'free', 'price' => 0, 'is_paid' => false, 'finance_approval_status' => 'not_required']);
        $w->update(['slug' => 'ورشة-الإكسل']);

        $this->getJson('/api/workshops/wrsh-alexcel')->assertOk()
            ->assertJsonPath('canonical_slug', 'ورشة-الإكسل')->assertJsonPath('via_alias', true)
            ->assertJsonPath('data.canonical_slug', 'ورشة-الإكسل')->assertJsonPath('data.via_alias', true);
        $this->getJson('/api/workshops/'.rawurlencode('ورشة-الإكسل'))->assertOk()->assertJsonPath('via_alias', false);
    }

    public function test_an_old_slug_already_owned_by_another_program_is_logged_not_stolen(): void
    {
        $owner = Course::factory()->create(['title' => 'Owner', 'slug' => 'owner']);
        CourseSlugAlias::query()->create(['course_id' => $owner->id, 'slug' => 'shared']);
        $other = Course::factory()->create(['title' => 'Other', 'slug' => 'shared']);   // a raw write that bypassed the checks

        Log::spy();
        $other->update(['slug' => 'other']);

        $this->assertSame($owner->id, (int) CourseSlugAlias::query()->where('slug', 'shared')->value('course_id'));
        Log::shouldHaveReceived('warning')->with('course.slug_alias_not_kept', ['course_id' => $other->id, 'slug' => 'shared', 'owned_by_course_id' => $owner->id])->once();
    }
}
