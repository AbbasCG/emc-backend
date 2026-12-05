<?php

// Program journey: attendance routes. Required from routes/program_journey.php (inherits the api prefix + middleware).
//
// One controller, two surfaces. Who may do what is decided by ProgramOccurrencePolicy (a one-session workshop is managers-only; a course
// is its assigned instructor + managers); the meeting must belong to the course in the URL.

use App\Http\Controllers\ProgramJourney\ProgramAttendanceController;
use App\Support\ProgramAccess;
use Illuminate\Support\Facades\Route;

// ── admin: the admin-courses gate (role list) or the delegated manage_programs permission ─────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'role.or.permission:manage_programs,'.implode(',', ProgramAccess::MANAGER_ROLES)])
    ->prefix('admin/programs/{course}/occurrences/{occurrence}')
    ->where(['course' => '[0-9]+', 'occurrence' => '[0-9]+'])
    ->group(function () {
        Route::get('attendance',          [ProgramAttendanceController::class, 'show']);
        Route::put('attendance',          [ProgramAttendanceController::class, 'update'])->middleware('throttle:60,1');
        Route::post('attendance/approve', [ProgramAttendanceController::class, 'approve'])->middleware('throttle:30,1');
    });

// ── instructor: only the instructor assigned to the course (a workshop's own instructor is refused by the policy) ─────────────────────
Route::middleware(['auth:sanctum'])
    ->prefix('instructor/programs/{course}/occurrences/{occurrence}')
    ->where(['course' => '[0-9]+', 'occurrence' => '[0-9]+'])
    ->group(function () {
        Route::get('attendance',          [ProgramAttendanceController::class, 'show']);
        Route::put('attendance',          [ProgramAttendanceController::class, 'update'])->middleware('throttle:60,1');
        Route::post('attendance/approve', [ProgramAttendanceController::class, 'approve'])->middleware('throttle:30,1');
    });

// The meetings picker of the instructor page (a course the caller teaches; a workshop is refused with WORKSHOP_ATTENDANCE_RESTRICTED).
Route::middleware(['auth:sanctum'])
    ->get('instructor/programs/{course}/occurrences', [ProgramAttendanceController::class, 'occurrences'])
    ->where('course', '[0-9]+');
