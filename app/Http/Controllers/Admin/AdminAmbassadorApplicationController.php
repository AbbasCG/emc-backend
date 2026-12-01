<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\AmbassadorApplicationResource;
use App\Mail\AmbassadorStatusChangedMail;
use App\Models\AmbassadorApplication;
use App\Models\AmbassadorApplicationNote;
use App\Models\AmbassadorApplicationStatusHistory;
use App\Exceptions\AmbassadorActivationException;
use App\Services\AmbassadorActivationService;
use App\Services\AmbassadorProfileService;
use App\Services\AuditLogService;
use App\Services\EmailService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminAmbassadorApplicationController extends Controller
{
    /**
     * GET /api/admin/ambassador-applications
     * Query params: status, country, city, university|university_name,
     *               specialization|major, gender, search, date_from, date_to, per_page, page
     */
    public function index(Request $request): JsonResponse
    {
        // Filter-aware base excludes status so KPI cards stay status-agnostic.
        $base = $this->filteredQuery($request, includeStatus: false);

        $statusCounts = (clone $base)
            ->select('status', DB::raw('COUNT(*) as cnt'))
            ->groupBy('status')
            ->pluck('cnt', 'status');

        $statistics = [
            'total'               => $statusCounts->sum(),
            'new'                 => (int) ($statusCounts['new']                  ?? 0),
            'under_review'        => (int) ($statusCounts['under_review']         ?? 0),
            'interview_scheduled' => (int) ($statusCounts['interview_scheduled']  ?? 0),
            'approved'            => (int) ($statusCounts['approved']             ?? 0),
            'rejected'            => (int) ($statusCounts['rejected']             ?? 0),
            'waitlisted'          => (int) ($statusCounts['waitlisted']           ?? 0),
            'cancelled'           => (int) ($statusCounts['cancelled']            ?? 0),
        ];

        $byCountry = (clone $base)
            ->select('country', DB::raw('COUNT(*) as cnt'))
            ->groupBy('country')
            ->orderByDesc('cnt')
            ->limit(10)
            ->get()
            ->map(fn ($r) => ['country' => $r->country, 'count' => (int) $r->cnt]);

        $driver = DB::connection()->getDriverName();
        $monthExpr = $driver === 'sqlite'
            ? "strftime('%Y-%m', created_at)"
            : "DATE_FORMAT(created_at, '%Y-%m')";

        $monthlyTrend = (clone $base)
            ->select(DB::raw("{$monthExpr} as month"), DB::raw('COUNT(*) as cnt'))
            ->groupBy('month')
            ->orderBy('month', 'desc')
            ->limit(12)
            ->get()
            ->map(fn ($r) => ['month' => $r->month, 'count' => (int) $r->cnt]);

        $perPage = min(max((int) $request->query('per_page', 20), 1), 100);
        $paginated = $this->filteredQuery($request, includeStatus: true)
            ->with(['reviewer', 'statusUpdatedBy', 'user'])
            // one subquery for the whole page: «بانتظار إكمال الدعوة» in the state column without a query per row
            ->withExists(['invitations as has_pending_invitation' => fn ($q) => $q->whereNull('used_at')->whereNull('revoked_at')])
            ->latest()
            ->paginate($perPage)
            ->withQueryString();

        $paginatedData = AmbassadorApplicationResource::collection($paginated)->response()->getData(true);

        return response()->json([
            'success'       => true,
            'data'          => $paginatedData['data']  ?? [],
            'meta'          => $paginatedData['meta']  ?? [],
            'links'         => $paginatedData['links'] ?? [],
            'statistics'    => $statistics,
            'by_country'    => $byCountry,
            'monthly_trend' => $monthlyTrend,
            // what THIS viewer may do with ambassadors' accounts (the bulk «إرسال التوثيق للمحدّدين» is offered only when true)
            'capabilities'  => ['manage_accounts' => AmbassadorActivationService::canActivate($request->user())],
        ]);
    }

    /**
     * GET /api/admin/ambassador-applications/filter-options
     * Optional query: country, city — narrow dependent city/university lists.
     */
    public function filterOptions(Request $request): JsonResponse
    {
        $base = AmbassadorApplication::query()->where('is_draft', false);

        $country = trim((string) $request->query('country', ''));
        $city = trim((string) $request->query('city', ''));

        $countries = (clone $base)
            ->whereNotNull('country')
            ->where('country', '!=', '')
            ->distinct()
            ->orderBy('country')
            ->pluck('country')
            ->values();

        $citiesQuery = (clone $base)
            ->whereNotNull('city')
            ->where('city', '!=', '');
        if ($country !== '') {
            $citiesQuery->where('country', $country);
        }
        $cities = $citiesQuery->distinct()->orderBy('city')->pluck('city')->values();

        $universitiesQuery = (clone $base)
            ->whereNotNull('university_name')
            ->where('university_name', '!=', '');
        if ($country !== '') {
            $universitiesQuery->where('country', $country);
        }
        if ($city !== '') {
            $universitiesQuery->where('city', $city);
        }
        $universities = $universitiesQuery->distinct()->orderBy('university_name')->pluck('university_name')->values();

        $specializations = (clone $base)
            ->whereNotNull('major')
            ->where('major', '!=', '')
            ->distinct()
            ->orderBy('major')
            ->pluck('major')
            ->values();

        return response()->json([
            'success' => true,
            'data'    => [
                'countries'       => $countries,
                'cities'          => $cities,
                'universities'    => $universities,
                'specializations' => $specializations,
            ],
        ]);
    }

    /**
     * GET /api/admin/ambassador-applications/{id}
     */
    public function show(AmbassadorApplication $ambassadorApplication): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data'    => new AmbassadorApplicationResource(
                $ambassadorApplication->load(['reviewer', 'statusUpdatedBy', 'user', 'notes.author', 'statusHistory.changedBy'])
            ),
        ]);
    }

    /**
     * PATCH /api/admin/ambassador-applications/{id}/status
     */
    public function updateStatus(Request $request, AmbassadorApplication $ambassadorApplication): JsonResponse
    {
        $validated = $request->validate([
            'status'                 => ['required', 'string', 'in:' . implode(',', AmbassadorApplication::allowedStatuses())],
            'reason'                 => ['nullable', 'string', 'max:1000'],
            'admin_notes'            => ['nullable', 'string', 'max:3000'],
            'interview_scheduled_at' => ['nullable', 'date', 'required_if:status,interview_scheduled'],
        ]);

        $oldStatus = $ambassadorApplication->status;
        $newStatus = $validated['status'];

        if ($oldStatus === $newStatus) {
            return response()->json(['success' => true, 'message' => 'الحالة لم تتغير.', 'data' => new AmbassadorApplicationResource($ambassadorApplication)]);
        }

        $acceptanceQueued = false;
        DB::transaction(function () use ($request, $ambassadorApplication, $validated, &$oldStatus, $newStatus, &$acceptanceQueued) {
            // The status the row REALLY has now (a concurrent approve / reject may have moved it since this request loaded it): the
            // ambassador record is kept in step from that, not from a stale copy.
            $oldStatus = AmbassadorApplication::query()->lockForUpdate()->findOrFail($ambassadorApplication->id)->status;
            if ($oldStatus === $newStatus) {
                return;   // a concurrent request already made this very change
            }

            $ambassadorApplication->update([
                'status'                 => $newStatus,
                'admin_notes'            => $validated['admin_notes'] ?? $ambassadorApplication->admin_notes,
                'interview_scheduled_at' => $newStatus === 'interview_scheduled'
                    ? ($validated['interview_scheduled_at'] ?? null)
                    : $ambassadorApplication->interview_scheduled_at,
                'reviewed_by'            => $request->user()->id,
                'reviewed_at'            => now(),
                'status_updated_by'      => $request->user()->id,
                'status_updated_at'      => now(),
                'updated_by'             => $request->user()->id,
            ]);

            AmbassadorApplicationStatusHistory::create([
                'ambassador_application_id' => $ambassadorApplication->id,
                'changed_by'                => $request->user()->id,
                'from_status'               => $oldStatus,
                'to_status'                 => $newStatus,
                'reason'                    => $validated['reason'] ?? null,
                'changed_at'                => now(),
            ]);

            // Approving makes the person an ambassador (number issued once, account linked by the signed-in submitter or verified email); leaving «approved»
            // retires an active / paused ambassador. The ambassador's own status stays separate from the application's.
            app(AmbassadorProfileService::class)->syncWithApplicationStatus($ambassadorApplication, $oldStatus, $newStatus);

            // An approval also activates the linked account when that is safe (link, role and profile in this same transaction), and queues
            // the ONE acceptance message after the commit; otherwise it stands as «pending link» / «pending activation».
            if ($newStatus === 'approved') {
                $acceptanceQueued = app(AmbassadorActivationService::class)->atApproval($ambassadorApplication, $request->user()) !== null;
            }
        });

        // Notify the applicant
        NotificationService::ambassadorStatusChanged(
            $ambassadorApplication->id,
            $ambassadorApplication->full_name,
            $oldStatus,
            $newStatus,
        );

        // Send status change email. An APPROVAL is not sent from here: AmbassadorActivationService queued its single message (pending
        // link / pending activation / activated) inside the transaction, so the applicant never gets two messages for one event.
        if (! $acceptanceQueued) {
            EmailService::dispatch(
                'ambassador_status_changed',
                $ambassadorApplication->email,
                $ambassadorApplication->full_name,
                null,
                new AmbassadorStatusChangedMail(
                    $ambassadorApplication->full_name,
                    $newStatus,
                    $validated['reason'] ?? null,
                    $ambassadorApplication->interview_scheduled_at,
                ),
                'تحديث حالة طلبك — منصة EMC',
            );
        }

        AuditLogService::log(
            'ambassador_application.status_changed',
            'AmbassadorApplication',
            $ambassadorApplication->id,
            $ambassadorApplication->full_name,
            ['status' => $oldStatus],
            ['status' => $newStatus, 'reason' => $validated['reason'] ?? null],
        );

        return response()->json([
            'success' => true,
            'message' => 'تم تحديث الحالة بنجاح.',
            'data'    => new AmbassadorApplicationResource(
                $ambassadorApplication->fresh()->load(['reviewer', 'statusUpdatedBy', 'notes.author', 'statusHistory.changedBy'])
            ),
        ]);
    }

    /**
     * POST /api/admin/ambassador-applications/{id}/activate-account — «تفعيل حساب السفير».
     *
     * Switches the linked account's role to `ambassador`, turns the profile on and queues the activation message once (all in one
     * transaction). Gated by `ambassadors.activate_account` in the route AND re-checked here. An account that holds another role is
     * replaced only with `confirm_role_replace: true` (bound to `expected_role`), and an account whose ownership the server could not prove
     * (the application was not submitted from inside it) only with `confirm_ownership: true` from someone other than the submitter. Calling it again changes nothing and sends nothing more.
     * The answer is the activation state only, never the applicant's data.
     */
    public function activateAccount(Request $request, AmbassadorApplication $ambassadorApplication): JsonResponse
    {
        if (! AmbassadorActivationService::canActivate($request->user())) {
            return response()->json(['success' => false, 'message' => 'ليست لديك صلاحية تفعيل حساب السفير.'], 403);
        }

        $request->validate(['confirm_role_replace' => ['sometimes', 'boolean'], 'expected_role' => ['sometimes', 'nullable', 'string', 'max:64'], 'confirm_ownership' => ['sometimes', 'boolean']]);

        $service = app(AmbassadorActivationService::class);

        try {
            $result = $service->activate($ambassadorApplication, $request->user(), $request->boolean('confirm_role_replace'), $request->input('expected_role'), $request->boolean('confirm_ownership'));
        } catch (AmbassadorActivationException $e) {
            return response()->json([
                'success' => false,
                'reason'  => $e->reason,
                'message' => $e->getMessage(),
                'errors'  => ['activation' => [$e->getMessage()]],
            ], $e->httpStatus);
        }

        $fresh = $ambassadorApplication->fresh();

        return response()->json([
            'success' => true,
            'message' => $result['already'] ? 'الحساب مفعَّل من قبل؛ لم يتغير شيء.' : 'تم تفعيل حساب السفير.',
            // the state only: the linked account's data belongs to the details view, behind its own read rules
            'data'    => ['id' => $fresh->id, 'already' => $result['already']] + array_intersect_key(
                $service->describe($fresh, $request->user()),
                array_flip(['state', 'activated_at', 'activated_by', 'role_before']),
            ),
        ]);
    }

    /**
     * POST /api/admin/ambassador-applications/{id}/link-account
     *
     * «ربط الحساب»: links an approved ambassador to the account an authorised admin VERIFIED belongs to the applicant (`email` of the
     * account, or `user_id`), with an explicit `confirm_ownership`. Behind `ambassadors.activate_account` in the route AND re-checked
     * here. The link and who confirmed it go to the audit log; no role changes and no message is sent (activation does that).
     */
    public function linkAccount(Request $request, AmbassadorApplication $ambassadorApplication): JsonResponse
    {
        if (! AmbassadorActivationService::canActivate($request->user())) {
            return response()->json(['success' => false, 'message' => 'ليست لديك صلاحية ربط حساب السفير.'], 403);
        }

        $data = $request->validate([
            'email'             => ['sometimes', 'nullable', 'string', 'max:255'],
            'user_id'           => ['sometimes', 'nullable', 'integer', 'min:1'],
            'confirm_ownership' => ['sometimes', 'boolean'],
        ]);

        try {
            $result = app(AmbassadorActivationService::class)->link(
                $ambassadorApplication, $request->user(), isset($data['user_id']) ? (int) $data['user_id'] : null, $data['email'] ?? null, $request->boolean('confirm_ownership'),
            );
        } catch (AmbassadorActivationException $e) {
            return response()->json([
                'success' => false,
                'reason'  => $e->reason,
                'message' => $e->getMessage(),
                'errors'  => ['link' => [$e->getMessage()]],
            ], $e->httpStatus);
        }

        return response()->json([
            'success' => true,
            'message' => $result['already'] ? 'الحساب مرتبط من قبل؛ لم يتغير شيء.' : 'تم ربط الحساب. فعّله بعد التحقق من ملكيته.',
            'data'    => ['id' => $ambassadorApplication->id, 'already' => $result['already'], 'state' => $result['state']],
        ]);
    }

    /**
     * PATCH /api/admin/ambassador-applications/{id}/ambassador-status
     *
     * The ambassador's OWN status (active / paused / former), separate from the application's status and from the account's
     * is_active. Gated by the `ambassadors.change_status` permission in the route AND re-checked here. The change, who made it, when,
     * and the old and new value go to the audit log.
     */
    public function updateAmbassadorStatus(Request $request, AmbassadorApplication $ambassadorApplication): JsonResponse
    {
        if (! AmbassadorProfileService::canChangeStatus($request->user())) {
            return response()->json(['success' => false, 'message' => 'ليست لديك صلاحية تغيير حالة السفير.'], 403);
        }

        $validated = $request->validate([
            'ambassador_status' => ['required', 'string', 'in:'.implode(',', AmbassadorApplication::ambassadorStatuses())],
            'reason'            => ['nullable', 'string', 'max:1000'],
        ]);

        if ($ambassadorApplication->ambassador_status === null) {
            return response()->json([
                'success' => false,
                'message' => 'هذا الطلب ليس لسفير معتمد بعد؛ اعتمد الطلب أولًا.',
                'errors'  => ['ambassador_status' => ['هذا الطلب ليس لسفير معتمد بعد؛ اعتمد الطلب أولًا.']],
            ], 422);
        }

        $refusal = null;
        DB::transaction(function () use ($ambassadorApplication, $validated, &$refusal) {
            $locked = AmbassadorApplication::query()->lockForUpdate()->findOrFail($ambassadorApplication->id);

            // An ambassador is active or paused only while the application is approved; otherwise only «لم يعد سفيرًا» fits.
            if ($validated['ambassador_status'] !== AmbassadorApplication::AMBASSADOR_FORMER && $locked->status !== 'approved') {
                $refusal = 'لا يمكن جعل السفير نشطًا أو متوقفًا ما دام الطلب غير معتمد. اعتمد الطلب أولًا.';

                return;
            }

            app(AmbassadorProfileService::class)->changeStatus($locked, $validated['ambassador_status'], $validated['reason'] ?? null);
        });

        if ($refusal !== null) {
            return response()->json(['success' => false, 'message' => $refusal, 'errors' => ['ambassador_status' => [$refusal]]], 422);
        }

        // Deliberately NOT the whole application: holding this one permission does not open the applicant's data.
        $fresh = $ambassadorApplication->fresh();

        return response()->json([
            'success' => true,
            'message' => 'تم تحديث حالة السفير.',
            'data'    => [
                'id'                      => $fresh->id,
                'ambassador_status'       => $fresh->ambassador_status,
                'ambassador_status_label' => $fresh->ambassadorStatusLabel(),
                'ambassador_number'       => $fresh->ambassador_number,
            ],
        ]);
    }

    /**
     * POST /api/admin/ambassador-applications/{id}/notes
     */
    public function storeNote(Request $request, AmbassadorApplication $ambassadorApplication): JsonResponse
    {
        $validated = $request->validate([
            'content'    => ['required', 'string', 'min:2', 'max:3000'],
            'is_private' => ['boolean'],
        ]);

        $note = AmbassadorApplicationNote::create([
            'ambassador_application_id' => $ambassadorApplication->id,
            'created_by'                => $request->user()->id,
            'content'                   => strip_tags($validated['content']),
            'is_private'                => $validated['is_private'] ?? true,
        ]);

        return response()->json([
            'success' => true,
            'data'    => [
                'id'         => $note->id,
                'content'    => $note->content,
                'is_private' => $note->is_private,
                'author'     => $request->user()->name,
                'created_at' => $note->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * DELETE /api/admin/ambassador-applications/{id}/notes/{noteId}
     */
    public function deleteNote(Request $request, AmbassadorApplication $ambassadorApplication, int $noteId): JsonResponse
    {
        $note = $ambassadorApplication->notes()->where('id', $noteId)->firstOrFail();

        // Only the author or super_admin may delete
        if ($note->created_by !== $request->user()->id && $request->user()->role !== 'super_admin') {
            return response()->json(['success' => false, 'message' => 'غير مصرح.'], 403);
        }

        $note->delete();

        return response()->json(['success' => true, 'message' => 'تم حذف الملاحظة.']);
    }

    // downloadCv() removed — privacy policy: staff may preview an applicant's
    // CV in-app but never download the raw file.

    /**
     * GET /api/admin/ambassador-applications/{id}/cv/view
     */
    public function viewCv(AmbassadorApplication $ambassadorApplication): Response|JsonResponse
    {
        $path = $ambassadorApplication->cvStoragePath();

        if (! $path || ! Storage::disk('private')->exists($path)) {
            return response()->json(['success' => false, 'message' => 'الملف غير موجود.'], 404);
        }

        return response(
            Storage::disk('private')->get($path),
            200,
            ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline']
        );
    }

    // downloadStudentId() removed — privacy policy: no student-ID download.

    /**
     * GET /api/admin/ambassador-applications/{id}/photo
     */
    public function viewPhoto(AmbassadorApplication $ambassadorApplication): Response|JsonResponse
    {
        $path = $ambassadorApplication->photo_path;

        if (! $path || ! Storage::disk('private')->exists($path)) {
            return response()->json(['success' => false, 'message' => 'الصورة غير موجودة.'], 404);
        }

        $mime = Storage::disk('private')->mimeType($path);

        return response(
            Storage::disk('private')->get($path),
            200,
            ['Content-Type' => $mime, 'Content-Disposition' => 'inline']
        );
    }

    /**
     * GET /api/admin/ambassador-applications/analytics
     */
    public function analytics(): JsonResponse
    {
        $base = AmbassadorApplication::where('is_draft', false);

        $total      = (clone $base)->count();
        $approved   = (clone $base)->where('status', 'approved')->count();
        $rejected   = (clone $base)->where('status', 'rejected')->count();
        $interviews = (clone $base)->where('status', 'interview_scheduled')->count();

        $byCountry = (clone $base)
            ->select('country', DB::raw('COUNT(*) as cnt'))
            ->groupBy('country')
            ->orderByDesc('cnt')
            ->limit(15)
            ->pluck('cnt', 'country');

        $byUniversity = (clone $base)
            ->select('university_name', DB::raw('COUNT(*) as cnt'))
            ->groupBy('university_name')
            ->orderByDesc('cnt')
            ->limit(15)
            ->pluck('cnt', 'university_name');

        $byMajor = (clone $base)
            ->select('major', DB::raw('COUNT(*) as cnt'))
            ->whereNotNull('major')
            ->groupBy('major')
            ->orderByDesc('cnt')
            ->limit(15)
            ->pluck('cnt', 'major');

        $byGender = (clone $base)
            ->select('gender', DB::raw('COUNT(*) as cnt'))
            ->groupBy('gender')
            ->pluck('cnt', 'gender');

        $monthly = (clone $base)
            ->select(DB::raw("DATE_FORMAT(created_at, '%Y-%m') as month"), DB::raw('COUNT(*) as cnt'))
            ->groupBy('month')
            ->orderBy('month', 'desc')
            ->limit(12)
            ->get()
            ->map(fn ($r) => ['month' => $r->month, 'count' => (int) $r->cnt]);

        $conversionRate = $total > 0 ? round(($approved / $total) * 100, 1) : 0;

        return response()->json([
            'success' => true,
            'data'    => [
                'total'           => $total,
                'approved'        => $approved,
                'rejected'        => $rejected,
                'interviews'      => $interviews,
                'conversion_rate' => $conversionRate,
                'by_country'      => $byCountry,
                'by_university'   => $byUniversity,
                'by_major'        => $byMajor,
                'by_gender'       => $byGender,
                'monthly_trend'   => $monthly,
            ],
        ]);
    }

    /**
     * DELETE /api/admin/ambassador-applications/{id}
     */
    public function destroy(Request $request, AmbassadorApplication $ambassadorApplication): JsonResponse
    {
        // Only super_admin can delete
        if ($request->user()->role !== 'super_admin') {
            return response()->json(['success' => false, 'message' => 'غير مصرح.'], 403);
        }

        // A deleted record must not keep holding its account's one-and-only ambassador slot.
        // an invitation link for a deleted record must stop working at once
        // (and an account that was created by the invitation and never used is not left holding the applicant's email)
        app(\App\Services\AmbassadorInvitationService::class)->abandon($ambassadorApplication);
        $ambassadorApplication->refresh();
        $ambassadorApplication->update(['deleted_by' => $request->user()->id, 'user_id' => null, 'account_activated_at' => null, 'account_activated_by' => null, 'activation_role_before' => null]);
        $ambassadorApplication->delete();

        return response()->json(['success' => true, 'message' => 'تم حذف الطلب.']);
    }

    /**
     * Build the filtered ambassador applications query.
     *
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\AmbassadorApplication>
     */
    private function filteredQuery(Request $request, bool $includeStatus = true)
    {
        $university = trim((string) ($request->query('university') ?: $request->query('university_name', '')));
        $specialization = trim((string) ($request->query('specialization') ?: $request->query('major', '')));
        $country = trim((string) $request->query('country', ''));
        $city = trim((string) $request->query('city', ''));
        $gender = trim((string) $request->query('gender', ''));
        $status = trim((string) $request->query('status', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));
        $search = trim((string) $request->query('search', ''));

        return AmbassadorApplication::query()
            ->where('is_draft', false)
            ->when($includeStatus && $status !== '' && $status !== 'all', function ($q) use ($status) {
                $q->where('status', $status);
            })
            ->when($country !== '', fn ($q) => $q->where('country', $country))
            ->when($city !== '', fn ($q) => $q->where('city', $city))
            ->when($university !== '', fn ($q) => $q->where('university_name', $university))
            ->when($specialization !== '', fn ($q) => $q->where('major', $specialization))
            ->when($gender !== '' && $gender !== 'all', fn ($q) => $q->where('gender', $gender))
            ->when($dateFrom !== '', fn ($q) => $q->whereDate('created_at', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->whereDate('created_at', '<=', $dateTo))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%' . addcslashes($search, '%_\\') . '%';
                $q->where(function ($sub) use ($like, $search) {
                    $sub->where('full_name', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('mobile_phone', 'like', $like)
                        ->orWhere('university_name', 'like', $like)
                        ->orWhere('country', 'like', $like)
                        ->orWhere('city', 'like', $like)
                        ->orWhere('major', 'like', $like)
                        ->orWhere('nationality', 'like', $like)
                        ->orWhere('faculty', 'like', $like)
                        ->orWhere('uuid', 'like', $like);

                    if (ctype_digit($search)) {
                        $sub->orWhere('id', (int) $search);
                    }

                    // Support AMB-YYYY-NNNNNN reference numbers (computed, not stored).
                    if (preg_match('/^AMB-(\d{4})-0*(\d+)$/i', $search, $matches)) {
                        $sub->orWhere('id', (int) $matches[2]);
                    }
                });
            });
    }
}
