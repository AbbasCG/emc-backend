<?php

namespace App\Http\Controllers\Instructor;

use App\Http\Controllers\Controller;
use App\Http\Resources\CourseAssignmentResource;
use App\Http\Resources\CourseMaterialResource;
use App\Http\Resources\CourseModuleResource;
use App\Http\Resources\CourseSessionResource;
use App\Http\Resources\LessonResource;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseMaterial;
use App\Models\CourseModule;
use App\Models\CourseSession;
use App\Models\Lesson;
use App\Models\ProgramOccurrence;
use App\Models\ProgramScheduleState;
use App\Services\ContentReorderService;
use App\Services\CourseAssignmentBridgeService;
use App\Services\NotificationService;
use App\Services\ProgramLifecycle;
use App\Services\ProgramOccurrenceService;
use App\Exceptions\ScheduleTimeException;
use App\Support\AmsterdamWallClock;
use Illuminate\Validation\ValidationException;
use App\Support\CourseContentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class InstructorCourseContentController extends Controller
{
    // ─── Individual content-type GET indexes ─────────────────────────────────

    /**
     * GET /api/instructor/courses/{course}/modules
     */
    public function indexModules(Request $request, Course $course): JsonResponse
    {
        $this->authorise($request, $course);

        $course->load([
            'modules' => fn ($q) => $q->orderBy('sort_order')->with([
                'sessions'          => fn ($s) => $s->orderBy('sort_order'),
                'materials'         => fn ($m) => $m->orderBy('sort_order'),
                'courseAssignments' => fn ($a) => $a->orderBy('sort_order'),
                'lessons',
            ]),
        ]);

        return response()->json([
            'success' => true,
            'data'    => CourseModuleResource::collection($course->modules),
        ]);
    }

    /**
     * GET /api/instructor/courses/{course}/sessions
     */
    public function indexSessions(Request $request, Course $course): JsonResponse
    {
        $this->authorise($request, $course);

        return response()->json([
            'success' => true,
            'data'    => CourseSessionResource::collection(
                $course->courseSessions()->orderBy('sort_order')->get()
            ),
        ]);
    }

    /**
     * GET /api/instructor/courses/{course}/materials
     */
    public function indexMaterials(Request $request, Course $course): JsonResponse
    {
        $this->authorise($request, $course);

        return response()->json([
            'success' => true,
            'data'    => CourseMaterialResource::collection(
                $course->materials()->orderBy('sort_order')->get()
            ),
        ]);
    }

    /**
     * GET /api/instructor/courses/{course}/assignments
     */
    public function indexAssignments(Request $request, Course $course): JsonResponse
    {
        $this->authorise($request, $course);

        return response()->json([
            'success' => true,
            'data'    => CourseAssignmentResource::collection(
                $course->courseAssignments()->orderBy('sort_order')->get()
            ),
        ]);
    }

    // ─── Full content tree ────────────────────────────────────────────────────

    public function content(Request $request, Course $course): JsonResponse
    {
        $this->authorise($request, $course);

        $course->load([
            'instructor.user',
            'modules' => fn ($q) => $q->orderBy('sort_order')->with([
                'lessons'           => fn ($l) => $l->orderBy('sort_order'),
                'sessions'          => fn ($s) => $s->orderBy('sort_order'),
                'materials'         => fn ($m) => $m->orderBy('sort_order'),
                'courseAssignments' => fn ($a) => $a->orderBy('sort_order'),
            ]),
        ]);

        $instructor = $course->instructor;

        return response()->json([
            'success' => true,
            'data'    => [
                'course' => [
                    'id'         => $course->id,
                    'title'      => $course->title,
                    'slug'       => $course->slug,
                    'image_url'  => $course->course_image ? asset('storage/' . $course->course_image) : null,
                    'instructor' => $instructor ? [
                        'id'   => $instructor->id,
                        'name' => $instructor->user?->name ?? $instructor->name,
                    ] : null,
                ],
                'modules'     => CourseModuleResource::collection($course->modules),
                'sessions'    => CourseSessionResource::collection(
                    $course->courseSessions()->whereNull('module_id')->orderBy('sort_order')->get()
                ),
                'materials'   => CourseMaterialResource::collection(
                    $course->materials()->whereNull('module_id')->orderBy('sort_order')->get()
                ),
                'assignments' => CourseAssignmentResource::collection(
                    $course->courseAssignments()->whereNull('module_id')->orderBy('sort_order')->get()
                ),
            ],
        ]);
    }

    // ─── Modules ─────────────────────────────────────────────────────────────

    public function storeModule(Request $request, Course $course): JsonResponse
    {
        $this->authorise($request, $course);

        $data = $request->validate([
            'title'       => 'required|string|max:255',
            'description' => 'nullable|string',
            'sort_order'  => 'nullable|integer|min:0',
            'status'      => ['nullable', Rule::in(CourseContentStatus::ALL)],
            'is_active'   => 'nullable|boolean',
        ]);

        $data['course_id']  = $course->id;
        $data['sort_order'] = $data['sort_order']
            ?? (int) CourseModule::where('course_id', $course->id)->max('sort_order') + 1;

        $module = CourseModule::create($data);

        return response()->json([
            'success' => true,
            'message' => 'تم الحفظ بنجاح',
            'data'    => new CourseModuleResource($module),
        ], 201);
    }

    /**
     * PUT /instructor/courses/{course}/modules/{module}
     * PUT /instructor/modules/{module}
     *
     * Uses $request->route() to resolve parameters so that both nested and flat
     * routes work without positional-injection issues for primitive int params.
     */
    public function updateModule(Request $request): JsonResponse
    {
        $module = CourseModule::findOrFail($this->routeId($request, 'module'));
        $this->enforceCourseScope($request, $module->course_id);
        $this->authoriseByCourse($request, $module->course_id);

        $data = $request->validate([
            'title'       => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'sort_order'  => 'nullable|integer|min:0',
            'status'      => ['nullable', Rule::in(CourseContentStatus::ALL)],
            'is_active'   => 'nullable|boolean',
        ]);

        $wasActive = $module->status === CourseContentStatus::ACTIVE;
        $module->update($data);
        $fresh = $module->fresh();

        if (! $wasActive && $fresh->status === CourseContentStatus::ACTIVE) {
            $fresh->loadMissing('course');
            NotificationService::moduleActivated($fresh->course_id, $fresh->course?->title ?? '', $fresh->title, $fresh->id);
        }

        return response()->json([
            'success' => true,
            'message' => 'تم الحفظ بنجاح',
            'data'    => new CourseModuleResource($fresh),
        ]);
    }

    public function destroyModule(Request $request): JsonResponse
    {
        $mod = CourseModule::findOrFail($this->routeId($request, 'module'));
        $this->enforceCourseScope($request, $mod->course_id);
        $this->authoriseByCourse($request, $mod->course_id);
        $mod->delete();

        return response()->json(['success' => true, 'message' => 'تم الحذف بنجاح']);
    }

    // ─── Sessions ────────────────────────────────────────────────────────────

    public function storeCourseSession(Request $request, Course $course): JsonResponse
    {
        $this->authorise($request, $course);

        $data               = $this->validateSession($request);
        $data['course_id']  = $course->id;
        $data['sort_order'] = $data['sort_order']
            ?? (int) CourseSession::where('course_id', $course->id)->max('sort_order') + 1;

        $session = CourseSession::create($data);

        $announcedBefore = $this->journeyAnnouncedProgram((int) $course->id);
        $this->syncJourney($session, $course);

        // Notify enrolled students about the new session, unless the program journey already tells them (one message, not two).
        if (! $this->journeyAnnouncesSession($session, $announcedBefore, null)) {
            NotificationService::sessionScheduled(
                courseId:     $course->id,
                courseTitle:  $course->title,
                sessionTitle: $session->title,
                startsAt:     $session->start_at?->toIso8601String(),
                isUpdate:     false,
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'تم الحفظ بنجاح',
            'data'    => new CourseSessionResource($session),
        ], 201);
    }

    /**
     * PUT /instructor/courses/{course}/sessions/{courseSession}
     * PUT /instructor/sessions/{courseSession}
     */
    public function updateCourseSession(Request $request): JsonResponse
    {
        $session = CourseSession::findOrFail($this->routeId($request, 'courseSession'));
        $this->enforceCourseScope($request, $session->course_id);
        $this->authoriseByCourse($request, $session->course_id);

        $data = $this->validateSession($request, required: false);
        $this->refuseMovingAHeldMeetingForward($request, $session, $data);
        $session->update($data);

        $fresh = $session->fresh();

        $announcedBefore = $this->journeyAnnouncedProgram((int) $session->course_id);
        $timesBefore     = $this->meetingTimes($fresh);
        $this->syncJourney($fresh, Course::find($session->course_id), instantsWritten: array_key_exists('start_at', $data) || array_key_exists('end_at', $data));

        // Notify enrolled students about the session update, unless the program journey already tells them (one message, not two).
        if (! $this->journeyAnnouncesSession($fresh, $announcedBefore, $timesBefore)) {
            $courseTitle = Course::where('id', $session->course_id)->value('title') ?? 'الدورة';
            NotificationService::sessionScheduled(
                courseId:     $session->course_id,
                courseTitle:  $courseTitle,
                sessionTitle: $fresh->title,
                startsAt:     $fresh->start_at?->toIso8601String(),
                isUpdate:     true,
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'تم الحفظ بنجاح',
            'data'    => new CourseSessionResource($fresh),
        ]);
    }

    public function destroyCourseSession(Request $request): JsonResponse
    {
        $session = CourseSession::findOrFail($this->routeId($request, 'courseSession'));
        $this->enforceCourseScope($request, $session->course_id);
        $this->authoriseByCourse($request, $session->course_id);
        $session->delete();

        // the meeting is cancelled (not erased) and the program journey hears about it
        $occurrences = app(ProgramOccurrenceService::class);
        $occurrences->guard(fn () => $occurrences->cancelForCourseSession($session));
        if ($course = Course::find($session->course_id)) {
            ProgramLifecycle::dispatchCourseChanged($course, ProgramLifecycle::CAUSE_SCHEDULE_CHANGED);
        }

        return response()->json(['success' => true, 'message' => 'تم الحذف بنجاح']);
    }

    // ─── Materials ────────────────────────────────────────────────────────────

    public function storeMaterial(Request $request, Course $course): JsonResponse
    {
        $this->authorise($request, $course);

        $data = $this->validateMaterial($request);
        $data['course_id'] = $course->id;
        $this->assertInstructorOwnsMaterialClassScope($request, $data);
        $this->assertMaterialScopeConsistent($data);

        if ($request->hasFile('file')) {
            $path              = $request->file('file')->store('course-materials', 'local');
            $data['file_path'] = $path;
            $data['file_url']  = null;
        }

        $data['sort_order'] = $data['sort_order']
            ?? (int) CourseMaterial::where('course_id', $course->id)->max('sort_order') + 1;
        unset($data['file']);

        $material = CourseMaterial::create($data);

        if ($material->is_visible) {
            NotificationService::materialVisible($material);
        }

        return response()->json([
            'success' => true,
            'message' => 'تم الحفظ بنجاح',
            'data'    => new CourseMaterialResource($material),
        ], 201);
    }

    /**
     * PUT /instructor/courses/{course}/materials/{material}
     * PUT /instructor/materials/{material}
     */
    public function updateMaterial(Request $request): JsonResponse
    {
        $mat = CourseMaterial::findOrFail($this->routeId($request, 'material'));
        $this->enforceCourseScope($request, $mat->course_id);
        $this->authoriseByCourse($request, $mat->course_id);

        $data = $this->validateMaterial($request, required: false);
        $scopeCheck = array_merge([
            'course_id'         => $mat->course_id,
            'class_group_id'    => $mat->class_group_id,
            'module_id'         => $mat->module_id,
            'lesson_id'         => $mat->lesson_id,
            'session_id'        => $mat->session_id,
            'course_session_id' => $mat->course_session_id,
        ], $data);
        $this->assertInstructorOwnsMaterialClassScope($request, $scopeCheck);
        $this->assertMaterialScopeConsistent($scopeCheck);

        if ($request->hasFile('file')) {
            if ($mat->file_path) {
                $this->deleteFile($mat->file_path);
            }
            $path              = $request->file('file')->store('course-materials', 'local');
            $data['file_path'] = $path;
            $data['file_url']  = null;
        }

        unset($data['file']);
        $wasVisible = $mat->is_visible;
        $mat->update($data);
        $fresh = $mat->fresh();

        if (! $wasVisible && $fresh->is_visible) {
            NotificationService::materialVisible($fresh);
        }

        return response()->json([
            'success' => true,
            'message' => 'تم الحفظ بنجاح',
            'data'    => new CourseMaterialResource($fresh),
        ]);
    }

    public function destroyMaterial(Request $request): JsonResponse
    {
        $mat = CourseMaterial::findOrFail($this->routeId($request, 'material'));
        $this->enforceCourseScope($request, $mat->course_id);
        $this->authoriseByCourse($request, $mat->course_id);

        if ($mat->file_path) {
            $this->deleteFile($mat->file_path);
        }
        $mat->delete();

        return response()->json(['success' => true, 'message' => 'تم الحذف بنجاح']);
    }

    // ─── Assignments ──────────────────────────────────────────────────────────

    public function storeAssignment(Request $request, Course $course): JsonResponse
    {
        $this->authorise($request, $course);

        $data               = $this->validateAssignment($request);
        $data['course_id']  = $course->id;
        $data['sort_order'] = $data['sort_order']
            ?? (int) CourseAssignment::where('course_id', $course->id)->max('sort_order') + 1;
        // Default to published so enrolled students can see newly created assignments immediately.
        $data['status']     = $data['status'] ?? 'published';
        $data['is_visible'] = $data['is_visible'] ?? true;

        $assignment = CourseAssignment::create($data);
        app(CourseAssignmentBridgeService::class)->ensureLmsAssignment($assignment);

        // Notify enrolled students about the new assignment.
        NotificationService::assignmentCreatedForStudents(
            courseId:          $course->id,
            courseTitle:       $course->title,
            assignmentTitle:   $assignment->title,
            deadline:          isset($assignment->deadline) ? $assignment->deadline->toDateString() : null,
            courseAssignmentId: $assignment->id,
        );

        return response()->json([
            'success' => true,
            'message' => 'تم الحفظ بنجاح',
            'data'    => new CourseAssignmentResource($assignment),
        ], 201);
    }

    /**
     * PUT /instructor/courses/{course}/assignments/{courseAssignment}
     * PUT /instructor/assignments/{courseAssignment}
     */
    public function updateAssignment(Request $request): JsonResponse
    {
        $assignment = CourseAssignment::findOrFail($this->routeId($request, 'courseAssignment'));
        $this->enforceCourseScope($request, $assignment->course_id);
        $this->authoriseByCourse($request, $assignment->course_id);

        $data = $this->validateAssignment($request, required: false);
        $assignment->update($data);
        app(CourseAssignmentBridgeService::class)->ensureLmsAssignment($assignment->fresh());

        return response()->json([
            'success' => true,
            'message' => 'تم الحفظ بنجاح',
            'data'    => new CourseAssignmentResource($assignment->fresh()),
        ]);
    }

    public function destroyAssignment(Request $request): JsonResponse
    {
        $assignment = CourseAssignment::findOrFail($this->routeId($request, 'courseAssignment'));
        $this->enforceCourseScope($request, $assignment->course_id);
        $this->authoriseByCourse($request, $assignment->course_id);
        $assignment->delete();

        return response()->json(['success' => true, 'message' => 'تم الحذف بنجاح']);
    }

    // ─── Lessons ─────────────────────────────────────────────────────────────

    public function storeLesson(Request $request, Course $course): JsonResponse
    {
        $this->authorise($request, $course);

        $data = $this->validateLesson($request);

        $moduleId = (int) ($data['module_id'] ?? 0);
        abort_if(
            ! CourseModule::where('id', $moduleId)->where('course_id', $course->id)->exists(),
            422,
            'الوحدة المحددة لا تنتمي إلى هذه الدورة.'
        );

        $data['sort_order'] = $data['sort_order']
            ?? (int) Lesson::where('module_id', $moduleId)->max('sort_order') + 1;
        $data['status'] = $data['status'] ?? 'active';

        $lesson = Lesson::create($data);

        return response()->json([
            'success' => true,
            'message' => 'تم الحفظ بنجاح',
            'data'    => new LessonResource($lesson),
        ], 201);
    }

    public function updateLesson(Request $request): JsonResponse
    {
        $lesson = Lesson::with('module.course')->findOrFail($this->routeId($request, 'lesson'));
        $this->enforceCourseScope($request, $lesson->module?->course_id);
        $this->authoriseByCourse($request, $lesson->module?->course_id);

        $data = $this->validateLesson($request, required: false);
        unset($data['module_id']); // module cannot be changed

        $wasActive = $lesson->status === CourseContentStatus::ACTIVE;
        $contentFieldsChanged = collect(['title', 'content', 'video_url'])
            ->contains(fn ($field) => array_key_exists($field, $data) && $data[$field] !== $lesson->$field);

        $lesson->update($data);
        $fresh = $lesson->fresh();
        $courseId = $lesson->module?->course_id;
        $courseTitle = $lesson->module?->course?->title ?? '';

        if ($courseId) {
            if (! $wasActive && $fresh->status === CourseContentStatus::ACTIVE) {
                NotificationService::lessonActivated($courseId, $courseTitle, $fresh->title, $fresh->id);
            } elseif ($wasActive && $fresh->status === CourseContentStatus::ACTIVE && $contentFieldsChanged) {
                NotificationService::lessonContentUpdated($courseId, $courseTitle, $fresh->title, $fresh->id);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'تم الحفظ بنجاح',
            'data'    => new LessonResource($fresh),
        ]);
    }

    public function destroyLesson(Request $request): JsonResponse
    {
        $lesson = Lesson::with('module')->findOrFail($this->routeId($request, 'lesson'));
        $this->enforceCourseScope($request, $lesson->module?->course_id);
        $this->authoriseByCourse($request, $lesson->module?->course_id);
        $lesson->delete();

        return response()->json(['success' => true, 'message' => 'تم الحذف بنجاح']);
    }

    // ─── Module reorder ───────────────────────────────────────────────────────

    public function reorderModules(Request $request, Course $course): JsonResponse
    {
        $this->authorise($request, $course);

        $data = $request->validate([
            'ids'         => 'sometimes|array',
            'ordered_ids' => 'sometimes|array',
            'module_ids'  => 'sometimes|array',
        ]);

        $orderedIds = array_map('intval', $data['ids'] ?? $data['ordered_ids'] ?? $data['module_ids'] ?? []);

        app(ContentReorderService::class)->reorder(
            CourseModule::query()->where('course_id', $course->id),
            $orderedIds
        );

        return response()->json(['success' => true, 'message' => 'تم حفظ الترتيب']);
    }

    /**
     * POST /instructor/courses/{course}/modules/{module}/lessons/reorder
     */
    public function reorderLessons(Request $request, Course $course, CourseModule $module): JsonResponse
    {
        $this->authorise($request, $course);
        abort_if((int) $module->course_id !== (int) $course->id, 404, 'Module not found in this course.');

        $data = $request->validate([
            'ids'         => 'sometimes|array',
            'ordered_ids' => 'sometimes|array',
            'lesson_ids'  => 'sometimes|array',
        ]);

        $orderedIds = array_map('intval', $data['ids'] ?? $data['ordered_ids'] ?? $data['lesson_ids'] ?? []);

        app(ContentReorderService::class)->reorder(
            Lesson::query()->where('module_id', $module->id),
            $orderedIds
        );

        return response()->json(['success' => true, 'message' => 'تم حفظ الترتيب']);
    }

    // ─── Route parameter resolution ───────────────────────────────────────────

    /**
     * Resolve a route parameter to an integer ID.
     *
     * Works for:
     *  - Flat routes (/modules/{module}) — parameter = raw string from URL
     *  - Nested routes (/courses/{course}/modules/{module}) — parameter may be
     *    a raw string OR an already-bound Eloquent model (from AppServiceProvider bindings).
     *
     * By reading via $request->route() instead of relying on method type-hints,
     * we completely bypass Laravel's positional injection for primitive parameters.
     */
    private function routeId(Request $request, string $param): int
    {
        $raw = $request->route($param);

        if ($raw instanceof Model) {
            return (int) $raw->getKey();
        }

        return (int) $raw;
    }

    /**
     * For nested routes, verify the resolved resource belongs to the {course}
     * route parameter (if present).  Flat routes skip this check.
     */
    private function enforceCourseScope(Request $request, ?int $actualCourseId): void
    {
        $rawCourse = $request->route('course');

        if ($rawCourse === null) {
            return; // flat route — no course scope to enforce
        }

        $scopeCourseId = $rawCourse instanceof Course
            ? $rawCourse->id
            : (int) $rawCourse;

        abort_if((int) $actualCourseId !== $scopeCourseId, 404, 'Resource not found in this course.');
    }

    // ─── Ownership helpers ────────────────────────────────────────────────────

    private function authorise(Request $request, Course $course): void
    {
        $profile = $request->user()->instructorProfile;

        if (in_array($request->user()->role, ['admin', 'super_admin'], true)) {
            return;
        }

        abort_if(
            ! $profile || $course->instructor_id !== $profile->id,
            403,
            'You can only manage your own courses.'
        );
    }

    private function authoriseByCourse(Request $request, ?int $courseId): void
    {
        if (in_array($request->user()->role, ['admin', 'super_admin'], true)) {
            return;
        }

        $profile = $request->user()->instructorProfile;

        abort_if(! $courseId, 403, 'Resource has no associated course.');

        $ownsCourse = Course::where('id', $courseId)
            ->where('instructor_id', $profile?->id)
            ->exists();

        abort_if(! $ownsCourse, 403, 'You can only manage your own courses.');
    }

    /**
     * When a material declares class_group_id, the class must belong to the
     * material's own course AND the authenticated instructor must own that
     * class (Course.instructor_id match) — admins bypass, matching every
     * other ownership check in this controller. Closes the material-scope
     * gap named in the Ticket 7 audit: this endpoint previously had no way
     * to set class_group_id at all, so instructor-created materials could
     * never be class-scoped through the API.
     */
    private function assertInstructorOwnsMaterialClassScope(Request $request, array $data): void
    {
        if (empty($data['class_group_id'])) {
            return;
        }

        if (in_array($request->user()->role, ['admin', 'super_admin'], true)) {
            return;
        }

        $profile = $request->user()->instructorProfile;
        abort_if(! $profile, 403, 'You can only manage your own courses.');

        $owns = \App\Models\ClassGroup::where('id', $data['class_group_id'])
            ->where('course_id', $data['course_id'] ?? null)
            ->where('instructor_id', $profile->id)
            ->exists();

        abort_unless($owns, 403, 'You can only scope materials to a class you own within this course.');
    }

    /**
     * Delegates to the canonical LearningContentEligibilityService — no
     * duplicated scope-consistency logic between the admin and instructor
     * material endpoints.
     */
    private function assertMaterialScopeConsistent(array $data): void
    {
        $errors = app(\App\Services\LearningContentEligibilityService::class)->materialScopeErrors($data);
        if ($errors !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
    }

    private function deleteFile(string $path): void
    {
        if (Storage::disk('local')->exists($path)) {
            Storage::disk('local')->delete($path);
        } elseif (Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }

    // ─── Shared validation helpers ────────────────────────────────────────────

    private function validateSession(Request $request, bool $required = true): array
    {
        $data = $request->validate([
            'module_id'     => 'nullable|exists:course_modules,id',
            'title'         => ($required ? 'required' : 'sometimes') . '|string|max:255',
            'description'   => 'nullable|string',
            'start_at'      => 'nullable|date',
            'end_at'        => 'nullable|date',
            'location_type' => 'nullable|in:online,offline,hybrid',
            'location'      => 'nullable|string|max:255',
            'meeting_link'  => 'nullable|url|max:500',
            'meeting_url'   => 'nullable|url|max:500',
            'sort_order'    => 'nullable|integer|min:0',
            'status'        => 'nullable|in:draft,published,archived,scheduled,live,completed,cancelled',
            'is_visible'    => 'nullable|boolean',
        ]);

        if (!empty($data['meeting_url']) && empty($data['meeting_link'])) {
            $data['meeting_link'] = $data['meeting_url'];
        }
        unset($data['meeting_url']);

        // Convert Amsterdam local time → UTC before storing.
        // The frontend datetime-local input sends bare "YYYY-MM-DDTHH:mm" which
        // represents Europe/Amsterdam local time. Carbon without a TZ hint would
        // treat it as UTC (wrong). Parsing with the Amsterdam context gives the
        // correct UTC value (e.g. Amsterdam 23:00 CEST → UTC 21:00).
        // A wall-clock time that does not exist (clocks go forward) or happens twice (clocks go back) in Amsterdam is refused with 422.
        foreach (['start_at', 'end_at'] as $field) {
            if (!empty($data[$field])) {
                try {
                    $data[$field] = AmsterdamWallClock::parseInput((string) $data[$field])->toDateTimeString();
                } catch (ScheduleTimeException $e) {
                    throw ValidationException::withMessages([$field => [$e->getMessage()]]);
                } catch (\Throwable) {
                    // leave original value; database cast will handle it
                }
            }
        }

        return $data;
    }

    /**
     * A program meeting that has already started and has attendance recorded cannot be moved into the future by its instructor: the
     * attendance screen treats a meeting that has not started as an early save (data only, never locked or approved), so moving a held
     * meeting forward would keep its sheet open indefinitely. Programs management may still reschedule it.
     */
    private function refuseMovingAHeldMeetingForward(Request $request, CourseSession $session, array $data): void
    {
        if (\App\Support\ProgramAccess::canManage($request->user())) {
            return;
        }

        $movesForward = collect(['start_at', 'end_at'])->contains(
            fn (string $field) => ! empty($data[$field]) && \Illuminate\Support\Carbon::parse((string) $data[$field], 'UTC')->isFuture()
        );
        if (! $movesForward) {
            return;
        }

        $occurrence = \App\Models\ProgramOccurrence::query()->where('course_session_id', $session->id)->first();
        if ($occurrence === null || $occurrence->starts_at === null || $occurrence->starts_at->isFuture()) {
            return;
        }

        $held = \App\Models\ProgramAttendance::query()->where('occurrence_id', $occurrence->id)->exists()
            || \App\Models\Attendance::query()->where('course_session_id', $session->id)->exists();

        if ($held) {
            throw ValidationException::withMessages([
                'start_at' => ['لا يمكن نقل لقاء بدأ وسُجّل حضوره إلى موعد لاحق. تواصل مع إدارة البرامج لتعديل الموعد.'],
            ]);
        }
    }

    /** Whether the journey had already announced this program's confirmed schedule to its people (read BEFORE a save is reported). */
    private function journeyAnnouncedProgram(int $courseId): bool
    {
        return ProgramScheduleState::query()->where('course_id', $courseId)->whereNotNull('confirmed_at')->where('announced_version', '>', 0)->exists();
    }

    /**
     * The program journey is the one that tells people about this meeting (bell + push + mail: `program_schedule_updated`, or the first
     * confirmation) when the meeting is one of the program's meetings AND, after this save, the program is confirmed and either:
     *   - its schedule had already been announced before the save (the change goes out as an update), or
     *   - its first announcement is now pending (announced_version 0: the confirmation carries the whole schedule).
     * Then the legacy `session_scheduled` notice would be a second message about the same change. Otherwise (no program meeting, a program
     * that is not confirmed, or one the journey just recorded silently as already running) the legacy notice stays the only one.
     *
     * An update of an already-announced schedule goes out only when the meeting's own time moved (or it was just created) and it is not
     * over before and after the move (ProgramLifecycle::meaningfulChange): an edit of the title, the place or the link, or moving a past
     * meeting, is announced by nobody else, so the legacy notice stays.
     *
     * @param  array{0: int, 1: int}|null  $timesBefore  the meeting's [starts_at, ends_at] timestamps before the save (null = none yet)
     */
    private function journeyAnnouncesSession(CourseSession $session, bool $announcedBefore, ?array $timesBefore): bool
    {
        $timesAfter = $this->meetingTimes($session);
        if ($session->course_id === null || $timesAfter === null) {
            return false;
        }
        $state = ProgramScheduleState::query()->where('course_id', $session->course_id)->first();
        if ($state === null || $state->confirmed_at === null) {
            return false;
        }

        if (! $announcedBefore) {
            return (int) $state->announced_version === 0;   // the first confirmation carries the whole schedule
        }

        return $timesBefore !== $timesAfter && max($timesBefore[1] ?? 0, $timesAfter[1]) > now()->getTimestamp();
    }

    /** @return array{0: int, 1: int}|null the [starts_at, ends_at] timestamps of this session's program meeting (null = it has none) */
    private function meetingTimes(CourseSession $session): ?array
    {
        $row = ProgramOccurrence::query()->where('course_session_id', $session->id)->first(['starts_at', 'ends_at']);

        return $row === null ? null : [(int) $row->starts_at?->getTimestamp(), (int) $row->ends_at?->getTimestamp()];
    }

    /** The program journey after a session was written here (already UTC, so no wall-clock conversion): its meeting and the lifecycle. */
    private function syncJourney(CourseSession $session, ?Course $course, bool $instantsWritten = true): void
    {
        $occurrences = app(ProgramOccurrenceService::class);
        $occurrences->guard(fn () => $occurrences->syncFromCourseSession($session, wallClock: false, instantsWritten: $instantsWritten));
        if ($course !== null) {
            ProgramLifecycle::dispatchCourseChanged($course, ProgramLifecycle::CAUSE_SCHEDULE_CHANGED);
        }
    }

    private function validateMaterial(Request $request, bool $required = true): array
    {
        $data = $request->validate([
            'module_id'         => 'nullable|exists:course_modules,id',
            'lesson_id'         => 'nullable|exists:lessons,id',
            'session_id'        => 'nullable|exists:lms_sessions,id',
            'course_session_id' => 'nullable|exists:course_sessions,id',
            'class_group_id'    => 'nullable|exists:class_groups,id',
            'title'             => ($required ? 'required' : 'sometimes') . '|string|max:255',
            'description'       => 'nullable|string',
            'type'              => 'nullable|in:pdf,video,link,file,image,audio,other,slides,document',
            'kind'              => 'nullable|in:pdf,video,link,file,image,audio,other,slides,document',
            'external_url'      => 'nullable|url|max:500',
            'sort_order'        => 'nullable|integer|min:0',
            'is_visible'        => 'nullable|boolean',
            'visibility'        => 'nullable|string',
            'file'              => [
                'nullable', 'file', 'max:51200',
                'mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,mp4,mov,avi,mp3,wav,jpg,jpeg,png,webp,gif,zip',
            ],
        ]);

        if (!empty($data['kind']) && empty($data['type'])) {
            $data['type'] = $data['kind'];
        }
        unset($data['kind']);

        if (array_key_exists('visibility', $data) && !array_key_exists('is_visible', $data)) {
            $data['is_visible'] = !in_array($data['visibility'], ['private', 'hidden', 'none'], true);
        }
        unset($data['visibility']);

        return $data;
    }

    private function validateLesson(Request $request, bool $required = true): array
    {
        return $request->validate([
            'module_id'        => ($required ? 'required' : 'sometimes') . '|exists:course_modules,id',
            'title'            => ($required ? 'required' : 'sometimes') . '|string|max:255',
            'description'      => 'nullable|string',
            'content'          => 'nullable|string',
            'video_url'        => 'nullable|url|max:500',
            'duration_minutes' => 'nullable|integer|min:1',
            'sort_order'       => 'nullable|integer|min:0',
            'status'           => ['nullable', Rule::in(CourseContentStatus::ALL)],
        ]);
    }

    private function validateAssignment(Request $request, bool $required = true): array
    {
        $data = $request->validate([
            'module_id'         => 'nullable|exists:course_modules,id',
            'course_session_id' => 'nullable|exists:course_sessions,id',
            'title'             => ($required ? 'required' : 'sometimes') . '|string|max:255',
            'description'       => 'nullable|string',
            'instructions'      => 'nullable|string',
            'deadline'          => 'nullable|date',
            'max_points'        => 'nullable|integer|min:1',
            'submission_type'   => 'nullable|in:file,text,url,any,both',
            'is_required'       => 'nullable|boolean',
            'is_visible'        => 'nullable|boolean',
            // Legacy aliases sent by older frontend clients
            'visible'           => 'nullable|boolean',
            'required'          => 'nullable|boolean',
            'status'            => 'nullable|in:draft,published',
            'sort_order'        => 'nullable|integer|min:0',
        ]);

        // Map legacy keys to canonical column names
        if (!array_key_exists('is_visible', $data) && array_key_exists('visible', $data)) {
            $data['is_visible'] = $data['visible'];
        }
        if (!array_key_exists('is_required', $data) && array_key_exists('required', $data)) {
            $data['is_required'] = $data['required'];
        }
        unset($data['visible'], $data['required']);

        // Convert Amsterdam local time → UTC before storing (see validateSession() above).
        if (!empty($data['deadline'])) {
            try {
                $data['deadline'] = \Carbon\Carbon::parse($data['deadline'], 'Europe/Amsterdam')
                    ->utc()
                    ->toDateTimeString();
            } catch (\Throwable) {
                // leave original value; database cast will handle it
            }
        }

        return $data;
    }
}
