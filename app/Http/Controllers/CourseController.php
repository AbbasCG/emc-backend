<?php

namespace App\Http\Controllers;

use App\Http\Resources\CourseResource;
use App\Models\Course;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use App\Support\ProgramSlug;

class CourseController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min((int) $request->query('per_page', 100), 200);

        $query = Course::with(['instructor.user', 'features', 'track'])
            ->withCount('registrations')
            ->withSeatsTaken()
            // "active" is the legacy published value. Keep existing catalog
            // records visible while all new editorial flows use "published".
            ->whereIn('status', ['published', 'active'])
            ->financeApprovedForPublic()
            // Show active courses (registration_open true/null) OR ended courses (end_date in past).
            // Ended courses must remain visible publicly even if registration_open was flipped off.
            ->where(function ($q) {
                $q->whereNull('registration_open')
                  ->orWhere('registration_open', true)
                  ->orWhere(function ($q2) {
                      $q2->whereNotNull('end_date')
                         ->whereDate('end_date', '<', now());
                  });
            })
            // Exclude courses that belong to an active/published learning path —
            // those are only accessible via the learning path page, not as standalone courses.
            ->publiclyVisible()
            // Exclude workshop-type courses — those are listed on /workshops, not /programs.
            ->where(fn ($q) => $q->whereNull('program_type')->orWhere('program_type', '!=', 'workshop'))
            ->latest();

        // The public /courses page lists courses only: every workshop (a one-session program too) is on /workshops. Opt-in, because
        // other readers of this list (registration, search, the student dashboard, related programs) still offer one-session workshops.
        if ($request->boolean('exclude_workshops')) {
            $query->notListedAsWorkshop();
        }

        if ($request->filled('track_id')) {
            $query->where('track_id', $request->query('track_id'));
        }

        if ($request->filled('type')) {
            $query->where('type', $request->query('type'));
        }

        if ($request->filled('search')) {
            $term = (string) $request->query('search');
            $query->where(fn ($q) => $q->where('title', 'like', "%{$term}%")
                ->orWhere('short_description', 'like', "%{$term}%"));
        }

        $courses = $query->paginate($perPage);

        return CourseResource::collection($courses)
            ->additional([
                'success' => true,
                'message' => 'Courses retrieved successfully',
            ]);
    }

    public function show(string $slug): JsonResponse
    {
        // the current slug, or an old one kept as an alias (a link sent before a rename); the same public filters apply either way
        $resolved = ProgramSlug::resolve($slug, fn ($q) => $q->with(['instructor.user', 'features', 'track'])
            ->withCount('registrations')
            ->withSeatsTaken()
            ->whereIn('status', ['published', 'active'])
            ->financeApprovedForPublic()
            ->publiclyVisible());
        abort_if($resolved === null, 404);
        [$course, $viaAlias] = $resolved;

        return (new CourseResource($course))
            ->additional([
                'success'        => true,
                'message'        => 'Course retrieved successfully',
                'canonical_slug' => $course->slug,
                'via_alias'      => $viaAlias,
            ])
            ->response();
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'track_id'         => 'nullable|exists:tracks,id',
            'instructor_id'    => 'nullable|exists:instructors,id',
            'title'            => 'required|string|max:255',
            'description'      => 'nullable|string',
            'short_description' => 'nullable|string',
            'type'             => 'required|in:free,paid',
            'price'            => 'nullable|numeric|min:0',
            'location'         => 'nullable|string|max:255',
            'is_online'        => 'boolean',
            'start_date'       => config('programs.require_dates') ? 'required|date' : 'nullable|date',
            'end_date'         => config('programs.require_dates') ? 'required|date|after_or_equal:start_date' : 'nullable|date|after_or_equal:start_date',
            'capacity'         => 'nullable|integer|min:1',
            'status'           => 'nullable|in:active,published,draft,archived',
            'duration'         => 'nullable|string|max:255',
            'training_hours'   => 'nullable|integer|min:0',
            'target_audience'  => 'nullable|string|max:255',
            'language'         => 'nullable|string|max:255',
            'level'            => 'nullable|string|max:255',
            'study_days'       => 'nullable|string|max:255',
            'study_time'       => 'nullable|string|max:255',
            'certificate'      => 'nullable|string|max:255',
            'course_image'     => 'nullable|string|max:255',
            'learning_outcomes' => 'nullable|array',
            'learning_outcomes.*' => 'string|max:500',
            'features'         => 'nullable|array',
            'features.*'       => 'string|max:255',
            'whatsapp_community_url' => ['nullable', 'string', 'starts_with:https://chat.whatsapp.com/'],
        ]);

        $validated['slug']       = ProgramSlug::unique(ProgramSlug::fromTitle($validated['title']));
        $validated['price']      = $validated['type'] === 'free' ? 0 : ($validated['price'] ?? 0);
        $validated['status']     = $validated['status'] ?? 'draft';
        $validated['created_by'] = $request->user()->id;
        $validated['updated_by'] = $request->user()->id;

        // Finance publish guard: paid courses require finance approval before publishing
        $isPaid = $validated['type'] === 'paid' || (float) ($validated['price'] ?? 0) > 0;
        $validated['finance_approval_status'] = $isPaid ? 'pending' : 'not_required';
        if ($isPaid && in_array($validated['status'], ['published', 'active'], true)) {
            $validated['status'] = 'draft'; // Force draft — finance approval required
        }

        $features = $validated['features'] ?? [];
        unset($validated['features']);

        $course = Course::create($validated);

        foreach ($features as $index => $feature) {
            $course->features()->create([
                'title'      => $feature,
                'sort_order' => $index + 1,
            ]);
        }

        $course->load(['instructor.user', 'features', 'track']);

        return (new CourseResource($course))
            ->additional([
                'success' => true,
                'message' => 'Course created successfully',
            ])
            ->response()
            ->setStatusCode(201);
    }

    public function update(Request $request, Course $course): JsonResponse
    {
        $validated = $request->validate([
            'track_id'          => 'nullable|exists:tracks,id',
            'instructor_id'     => 'nullable|exists:instructors,id',
            'title'             => 'sometimes|string|max:255',
            'description'       => 'nullable|string',
            'short_description' => 'nullable|string',
            'type'              => 'sometimes|in:free,paid',
            'price'             => 'nullable|numeric|min:0',
            'location'          => 'nullable|string|max:255',
            'is_online'         => 'boolean',
            'start_date'        => config('programs.require_dates') ? 'sometimes|required|date' : 'nullable|date',
            'end_date'          => config('programs.require_dates') ? 'sometimes|required|date|after_or_equal:start_date' : 'nullable|date|after_or_equal:start_date',
            'capacity'          => 'nullable|integer|min:1',
            'status'            => 'nullable|in:active,published,draft,archived',
            'duration'          => 'nullable|string|max:255',
            'training_hours'    => 'nullable|integer|min:0',
            'target_audience'   => 'nullable|string|max:255',
            'language'          => 'nullable|string|max:255',
            'level'             => 'nullable|string|max:255',
            'study_days'        => 'nullable|string|max:255',
            'study_time'        => 'nullable|string|max:255',
            'certificate'       => 'nullable|string|max:255',
            'course_image'      => 'nullable|string|max:255',
            'learning_outcomes' => 'nullable|array',
            'learning_outcomes.*' => 'string|max:500',
            'features'          => 'nullable|array',
            'features.*'        => 'string|max:255',
            'whatsapp_community_url' => ['nullable', 'string', 'starts_with:https://chat.whatsapp.com/'],
            'slug'              => 'sometimes|nullable|string|max:255',
        ]);

        // a title change never changes the link (links already sent must keep working); only an explicit slug does, normalized the
        // program way, and the old one is kept as an alias by the Course model
        unset($validated['slug']);
        if ($request->filled('slug') && is_string($request->input('slug'))) {
            $slug = ProgramSlug::normalizeInput((string) $request->input('slug'));
            if ($slug !== '' && $slug !== $course->slug) {
                if (ProgramSlug::isTaken($slug, $course->id)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['slug' => 'هذا الرابط مستخدم لبرنامج آخر.']);
                }
                $validated['slug'] = $slug;
            }
        }

        if (isset($validated['type'])) {
            $validated['price'] = $validated['type'] === 'free' ? 0 : ($validated['price'] ?? $course->price);
        }

        $features = $validated['features'] ?? null;
        unset($validated['features']);

        $course->update($validated);

        if ($features !== null) {
            $course->features()->delete();
            foreach ($features as $index => $feature) {
                $course->features()->create(['title' => $feature, 'sort_order' => $index + 1]);
            }
        }

        $course->load(['instructor.user', 'features', 'track']);

        return (new CourseResource($course))
            ->additional(['success' => true, 'message' => 'Course updated successfully'])
            ->response();
    }

    public function destroy(Course $course): JsonResponse
    {
        $course->delete();

        return response()->json(['success' => true, 'message' => 'Course deleted successfully']);
    }
}
