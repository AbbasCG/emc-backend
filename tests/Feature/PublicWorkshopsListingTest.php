<?php

namespace Tests\Feature;

use App\Models\Course;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * The program form saves a workshop as program_type 'one_session' + session_format 'workshop_single_session'. Those rows belong on the
 * public /workshops page (GET /api/workshops) and NOT on the /courses page (GET /api/courses?exclude_workshops=1); a legacy 'workshop' too.
 * Without the flag GET /api/courses keeps one-session workshops: registration, search and the student dashboard still read them there.
 */
class PublicWorkshopsListingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function program(array $over): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(array_merge([
            'status' => 'published', 'registration_open' => true, 'price' => 0, 'is_free' => true,
        ], $over)));
    }

    /** @return array{0: Course, 1: Course, 2: Course, 3: Course} */
    private function catalog(): array
    {
        return [
            $this->program(['title' => 'Free workshop', 'slug' => 'free-workshop', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session']),
            $this->program(['title' => 'Legacy workshop', 'slug' => 'legacy-workshop', 'program_type' => 'workshop', 'session_format' => null]),
            $this->program(['title' => 'A course', 'slug' => 'a-course', 'program_type' => 'course', 'session_format' => null]),
            $this->program(['title' => 'Untyped course', 'slug' => 'untyped-course', 'program_type' => null, 'session_format' => null]),
        ];
    }

    private function slugs(string $uri): array
    {
        $res = $this->getJson($uri)->assertOk();

        return collect($res->json('data'))->pluck('slug')->sort()->values()->all();
    }

    public function test_one_session_workshops_are_listed_on_workshops_and_not_in_the_courses_catalog(): void
    {
        $this->catalog();

        $this->assertSame(['free-workshop', 'legacy-workshop'], $this->slugs('/api/workshops?per_page=200'));
        // NULL program_type / session_format rows stay in the catalog (the negated condition must not drop them)
        $this->assertSame(['a-course', 'untyped-course'], $this->slugs('/api/courses?per_page=200&exclude_workshops=1'));
        // the default list is unchanged: one-session workshops stay, only a legacy 'workshop' row is left out (as before)
        $this->assertSame(['a-course', 'free-workshop', 'untyped-course'], $this->slugs('/api/courses?per_page=200'));
    }

    public function test_the_free_filter_of_the_workshops_page_keeps_one_session_workshops(): void
    {
        $this->catalog();

        $this->assertSame(['free-workshop', 'legacy-workshop'], $this->slugs('/api/workshops?per_page=200&price_type=free'));
    }

    public function test_workshops_keep_the_visibility_rules_of_the_courses_catalog_they_moved_from(): void
    {
        $one = ['program_type' => 'one_session', 'session_format' => 'workshop_single_session'];
        $this->program($one + ['slug' => 'legacy-active-status', 'status' => 'active']);
        $this->program($one + ['slug' => 'closed-upcoming', 'registration_open' => false, 'end_date' => now()->addWeek()->toDateString()]);
        $this->program($one + ['slug' => 'closed-ended', 'registration_open' => false, 'end_date' => now()->subWeek()->toDateString()]);
        $inPath = $this->program($one + ['slug' => 'inside-a-path']);
        $path = \App\Models\LearningPath::create([
            'title' => 'مسار', 'slug' => 'a-path', 'status' => 'published', 'enrollment_open' => true, 'price' => 0, 'currency' => 'EUR', 'duration' => 1,
            'duration_unit' => 'weeks', 'language' => 'ar', 'level' => 'beginner', 'short_description' => 'x', 'full_description' => 'x',
        ]);
        $path->courses()->attach($inPath->id, ['sort_order' => 1]);

        $this->assertSame(['closed-ended', 'legacy-active-status'], $this->slugs('/api/workshops?per_page=200'));
        $this->getJson('/api/workshops/inside-a-path')->assertNotFound();
    }

    public function test_finance_can_ask_for_the_legacy_workshop_rows_only(): void
    {
        $this->catalog();

        $this->assertSame(['legacy-workshop'], $this->slugs('/api/workshops?per_page=200&program_type=workshop'));
    }

    public function test_a_one_session_workshop_opens_through_the_workshop_detail_endpoint_but_a_course_does_not(): void
    {
        $this->catalog();

        $this->getJson('/api/workshops/free-workshop')->assertOk()->assertJsonPath('data.program_type', 'one_session');
        $this->getJson('/api/workshops/a-course')->assertNotFound();
    }
}
