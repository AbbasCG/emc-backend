<?php

namespace App\Http\Controllers;

use App\Enums\RegistrationStatus;
use App\Events\StudentRegisteredEvent;
use App\Exceptions\EnrollmentUnavailableException;
use App\Exceptions\InstructorEnrollmentConflictException;
use App\Http\Requests\StoreRegistrationRequest;
use App\Http\Resources\CourseResource;
use App\Http\Resources\PaymentResource;
use App\Http\Resources\RegistrationResource;
use App\Models\Course;
use App\Models\Payment;
use App\Models\Registration;
use App\Models\StudentProgress;
use App\Services\AuditLogService;
use App\Services\EnrollmentAvailability;
use App\Services\LearnerEnrollmentGuard;
use App\Services\NotificationService;
use App\Services\PaymentGatewayService;
use App\Support\CourseComputedStatus;
use App\Support\PaymentStatuses;
use App\Support\RegistrationSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException as StripeApiException;
use Throwable;

class RegistrationController extends Controller
{
    /**
     * POST /api/courses/{course}/register — same as store; course id from URL.
     */
    public function storeForCourse(
        StoreRegistrationRequest $request,
        Course $course,
        PaymentGatewayService $paymentGatewayService,
    ): JsonResponse {
        return $this->store($request, $paymentGatewayService);
    }

    public function store(StoreRegistrationRequest $request, PaymentGatewayService $paymentGatewayService): JsonResponse
    {
        $validated = $request->validated();
        $authUser  = $request->user(); // null for public (unauthenticated) submissions

        try {
            $course = Course::findOrFail($validated['course_id']);
            $course->loadMissing(['track', 'instructor.user', 'features']);

            // Anyone may learn, whatever their role; the one refusal is a person who TEACHES this course or workshop. A guest
            // registration is matched to an account by e-mail, so signing out is not a way around it.
            app(LearnerEnrollmentGuard::class)->assertCanEnroll($authUser, $course, $validated['email'] ?? null);

            // Path-owned courses can only be reached via Learning Path enrollment
            // (see StudentLearningPathController::enroll, which creates Registration rows
            // directly and never goes through this controller).
            if ($course->activeLearningPath()) {
                return response()->json([
                    'message'    => 'This course is part of a learning path and cannot be enrolled directly.',
                    'message_ar' => 'هذه الدورة جزء من مسار تعليمي ولا يمكن التسجيل فيها مباشرة. يرجى التسجيل في المسار التعليمي.',
                ], 422);
            }

            if ($course->requires_registration_code) {
                $submitted = trim((string) ($validated['registration_code'] ?? ''));
                $stored    = trim((string) ($course->registration_code ?? ''));
                if ($submitted === '' || $stored === '' || strcasecmp($submitted, $stored) !== 0) {
                    return response()->json([
                        'success'    => false,
                        'message'    => 'Invalid or missing registration code for this course.',
                        'message_ar' => 'رمز التسجيل غير صحيح أو مطلوب لهذه الدورة.',
                    ], 422);
                }
            }

            $courseIsPaid = $course->type === 'paid' || (bool) ($course->is_paid ?? false);

            if ($courseIsPaid && empty($validated['payment_provider'])) {
                // New checkout flow: client should use POST /courses/{id}/checkout instead
                return response()->json([
                    'success'      => false,
                    'message'      => 'يرجى استخدام نقطة نهاية الدفع لهذه الدورة.',
                    'requires_checkout' => true,
                    'checkout_endpoint' => "/api/courses/{$course->id}/checkout",
                ], 402);
            }

            $emailNorm = mb_strtolower(trim((string) (($authUser?->email) ?? $validated['email'])));

            // One active registration per course per identity (user_id or normalized email)
            $existing = Registration::query()
                ->where('course_id', $course->id)
                ->whereNotIn('status', [RegistrationStatus::CANCELLED->value])
                ->where(function ($q) use ($authUser, $emailNorm) {
                    if ($authUser) {
                        $q->where('user_id', $authUser->id)
                            ->orWhereRaw('LOWER(TRIM(email)) = ?', [$emailNorm]);
                    } else {
                        $q->whereRaw('LOWER(TRIM(email)) = ?', [$emailNorm]);
                    }
                })
                // the caller's own row first (then the oldest), so an owner always gets its own registration back, never another match
                ->when($authUser, fn ($q) => $q->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$authUser->id]))
                ->orderBy('id')
                ->first();

            if ($existing) {
                // the registration is shown only to its owner: the account it belongs to, or a VERIFIED account of its address (the
                // rule of Registration::scopeForStudentVerified). Anyone else (a guest typing an address, an unverified account) gets a
                // bare answer: the row holds another person's name, phone, city, notes and payments.
                $own = $authUser !== null && (
                    ($existing->user_id !== null && (int) $existing->user_id === (int) $authUser->id)
                    || ($existing->user_id === null && $authUser->email_verified_at !== null
                        && mb_strtolower(trim((string) $existing->email)) === mb_strtolower(trim((string) $authUser->email)))
                );

                return response()->json(array_merge([
                    'success' => false,
                    'code'    => 'ALREADY_REGISTERED',
                    'message' => 'أنت مسجل بالفعل في هذه الدورة',
                ], $own ? ['registration' => new RegistrationResource($existing->loadMissing('course', 'payments'))] : []), 409);
            }

            // A NEW registration needs an open, published, not-ended, not-full program: the same rules for free and paid enrollment
            // (checked again under a lock below, so two requests for the last seat cannot both win). Someone who is already
            // registered got their answer above, whatever has happened to the program since.
            $availability = app(EnrollmentAvailability::class);
            $availability->assertOpen($course, $authUser?->id);

            $receiptPath = null;
            if ($request->hasFile('receipt') && $request->file('receipt')->isValid()) {
                $receiptPath = $request->file('receipt')->store('receipts', 'public');
            }

            $result = DB::transaction(function () use ($validated, $course, $paymentGatewayService, $receiptPath, $authUser, $courseIsPaid, $availability) {
                $locked = $availability->lockAndAssertOpen($course, $authUser?->id);
                // Re-checked now that the course row is locked: an instructor assigned a moment ago is seen, and an assignment that
                // arrives next waits for this registration (see GuardsInstructorAssignment).
                app(LearnerEnrollmentGuard::class)->assertCanEnroll($authUser, $locked, $validated['email'] ?? null);

                $attributes = [
                    'course_id'          => $validated['course_id'],
                    'user_id'            => $authUser?->id,
                    'full_name'          => $authUser?->name ?? $validated['full_name'],
                    'phone'              => $validated['phone'] ?? $authUser?->phone,
                    'email'              => $authUser?->email ?? $validated['email'],
                    'city'               => $validated['city'] ?? $authUser?->city,
                    'country'            => $validated['country'] ?? $authUser?->country,
                    'country_code'       => $validated['country_code'] ?? null,
                    'phone_country_code' => $validated['phone_country_code'] ?? null,
                    'gender'             => $validated['gender'] ?? null,
                    'notes'              => $validated['notes'] ?? null,
                    'status'             => $courseIsPaid ? RegistrationStatus::PENDING_PAYMENT->value : RegistrationStatus::REGISTERED->value,
                ];
                // where it came from (not fillable). Round 8: dashboard_suggestion only with a server-recorded suggestion click of this
                // account (RegistrationSource::resolve); a link source (whatsapp / share_link / other) is the last touch; a guest never
                // gets the dashboard
                $source = RegistrationSource::resolve($validated['source'] ?? null, $authUser?->id, (int) $course->id);

                // `registrations` is UNIQUE on (user_id, course_id), soft-deleted rows included: an account whose earlier registration
                // was CANCELLED, or SOFT-DELETED whatever its status (the duplicate check above does not see trashed rows), registers again
                // on that same row (as CheckoutController does) instead of inserting a second one and failing on the unique key. The row
                // is restored and takes the new status; its source is kept if it had one (written once, never overwritten).
                $registration = $authUser ? Registration::withTrashed()
                    ->where('user_id', $authUser->id)->where('course_id', $course->id)
                    ->where(fn ($q) => $q->whereIn('status', [RegistrationStatus::CANCELLED->value, 'Cancelled'])->orWhereNotNull('deleted_at'))
                    ->lockForUpdate()->first() : null;

                if ($registration !== null) {
                    if ($registration->trashed()) {
                        $registration->deleted_at = null;
                    }
                    $registration->fill($attributes);
                } else {
                    $registration = new Registration($attributes);
                }
                if ($registration->acquisition_source === null) {
                    $registration->acquisition_source = $source;
                }
                $registration->save();

                if (! $courseIsPaid) {
                    // Ensure student_progress exists for authenticated users; an existing row (a re-registration on a reused
                    // registration) keeps the progress already made, it is never zeroed
                    if ($authUser) {
                        StudentProgress::firstOrCreate(
                            ['user_id' => $authUser->id, 'course_id' => $course->id],
                            [
                                'progress_percentage'              => 0,
                                'status'                           => 'in_progress',
                                'total_sessions'                   => $course->sessions()->count(),
                                'completed_sessions'               => 0,
                                'attendance_percentage'            => 0,
                                'assignment_completion_percentage' => 0,
                            ]
                        );
                    }
                    return ['registration' => $registration, 'payment' => null];
                }

                if (($validated['payment_provider'] ?? null) === 'fake') {
                    $payment = Payment::create([
                        'registration_id'     => $registration->id,
                        'amount'              => $course->price,
                        'provider'            => 'fake',
                        'provider_payment_id' => null,
                        'receipt_url'         => $receiptPath,
                        'status'              => PaymentStatuses::PENDING,
                    ]);

                    $checkoutUrl = rtrim((string) config('app.frontend_url', config('app.url')), '/') . '/fake-payment/' . $payment->id;
                    $payment->update([
                        'provider_payment_id' => (string) $payment->id,
                        'checkout_url'        => $checkoutUrl,
                    ]);

                    return ['registration' => $registration, 'payment' => $payment->fresh()];
                }

                $gatewayPayment = $paymentGatewayService->createCoursePayment(
                    $registration,
                    $course,
                    $validated['payment_provider']
                );

                $payment = Payment::create([
                    'registration_id'     => $registration->id,
                    'amount'              => $course->price,
                    'provider'            => $gatewayPayment['provider'],
                    'provider_payment_id' => $gatewayPayment['provider_payment_id'],
                    'checkout_url'        => $gatewayPayment['checkout_url'],
                    'receipt_url'         => $receiptPath,
                    'status'              => PaymentStatuses::PENDING,
                ]);

                return ['registration' => $registration, 'payment' => $payment];
            });

            if ($courseIsPaid) {
                $payment = $result['payment'];
                $registration = $result['registration']->loadMissing([
                    'course.track',
                    'course.instructor',
                    'course.features',
                    'payments',
                ]);

                AuditLogService::log('created', 'Registration', $registration->id,
                    "{$registration->full_name} → {$course->title}",
                    null,
                    ['status' => $registration->status, 'course_id' => $course->id, 'user_id' => $authUser?->id],
                    null, $request
                );

                if ($authUser) {
                    // Authenticated: fire event — listener handles both student + admin notifications
                    try {
                        $registration->loadMissing('course');
                        event(new StudentRegisteredEvent($registration));
                    } catch (Throwable $e) {
                        report($e);
                    }
                } else {
                    // Guest: no user_id — notify admins directly (studentUserId=0 filtered safely)
                    try {
                        NotificationService::studentRegistered(0, $course->id, $course->title, $registration->id);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }

                return response()->json([
                    'success'        => true,
                    'type'           => 'paid',
                    'message'        => 'تم بدء التسجيل — أكمل الدفع لإتمام طلبك.',
                    'registration'   => new RegistrationResource($registration),
                    'course'         => (new CourseResource($course))->withoutInstructorEmail(),   // learner-facing: no instructor e-mail
                    'payment'        => new PaymentResource($payment),
                    'checkout_url'   => $payment->checkout_url,
                ], 201);
            }

            $freeRegistration = $result['registration'];
            $freeRegistration->load('course.track', 'course.instructor', 'course.features');

            AuditLogService::log('created', 'Registration', $freeRegistration->id,
                "{$freeRegistration->full_name} → {$course->title}",
                null,
                ['status' => $freeRegistration->status, 'course_id' => $course->id, 'user_id' => $authUser?->id],
                null, $request
            );

            if ($authUser) {
                // Authenticated: fire event — listener handles both student + admin notifications
                try {
                    event(new StudentRegisteredEvent($freeRegistration));
                } catch (Throwable $e) {
                    report($e);
                }
            } else {
                // Guest: no user_id — notify admins directly (studentUserId=0 filtered safely)
                try {
                    NotificationService::studentRegistered(0, $course->id, $course->title, $freeRegistration->id);
                } catch (Throwable $e) {
                    report($e);
                }
            }

            return response()->json([
                'success'        => true,
                'type'           => 'free',
                'message'        => 'تم التسجيل بنجاح',
                'registration'   => new RegistrationResource($freeRegistration),
                'course'         => (new CourseResource($course))->withoutInstructorEmail(),   // learner-facing: no instructor e-mail
            ], 201);
        } catch (InstructorEnrollmentConflictException|EnrollmentUnavailableException $exception) {
            return $exception->render();
        } catch (StripeApiException $exception) {
            Log::error('Stripe API error during registration', [
                'course_id' => $validated['course_id'] ?? null,
                'message'   => $exception->getMessage(),
            ]);

            return response()->json([
                'success'    => false,
                'message'    => 'تعذّر الاتصال ببوابة الدفع. تحقق من إعدادات Stripe أو حاول مرة أخرى.',
                'message_en' => 'Payment gateway error: ' . $exception->getMessage(),
            ], 502);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'success' => false,
                'message' => 'تعذّر معالجة طلبك في الوقت الحالي. حاول مرة أخرى.',
            ], 500);
        }
    }
}
