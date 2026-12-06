<?php

// Program journey: admin routes. Added by its own phase; required from routes/program_journey.php (inherits the api prefix + middleware).

use App\Http\Controllers\Admin\ProgramAttendanceOverviewController;
use App\Http\Controllers\Admin\ProgramEvaluationControlController;
use App\Http\Controllers\Admin\ProgramOverviewController;
use App\Http\Controllers\Admin\ProgramsManagerDashboardController;
use App\Support\Permissions;
use App\Support\ProgramAccess;
use Illuminate\Support\Facades\Route;

// ─── The program details page: overview, participants, evaluation results, mail log (read-only) ───
// Exactly the gate of the admin courses routes in routes/api.php (same role list), so whoever manages programs there manages them here.
// The programs-manager's own instructor / student / other roles are refused by the role middleware before the controller runs.
// Same gate as the attendance routes: the role list OR the delegated manage_programs permission (a holder of the permission alone gets no
// e-mail / phone in these payloads: ProgramOverviewController::shape).
Route::middleware(['auth:sanctum', 'role.or.permission:manage_programs,'.implode(',', ProgramAccess::MANAGER_ROLES), 'throttle:120,1'])
    ->prefix('admin/programs/{course}')
    ->where(['course' => '[0-9]+'])
    ->group(function () {
        Route::get('overview',      [ProgramOverviewController::class, 'overview']);
        Route::get('participants',  [ProgramOverviewController::class, 'participants']);
        Route::get('evaluations',   [ProgramOverviewController::class, 'evaluations']);
        Route::get('notifications', [ProgramOverviewController::class, 'notifications']);
        // round 6: the program's evaluation control (state, validity, history), read on the same gate
        Route::get('evaluation-control', [ProgramEvaluationControlController::class, 'show']);
    });

// ─── Round 6: changing a program's evaluation (open / pause / reopen / validity / cancel) ───
// The program pages' READ gate above (a programs role OR manage_programs) AND the program_evaluations.manage permission (the
// instructor_invitations.manage pattern): no role passes by its role alone, and a per-person deny takes it away. Default holders:
// super_admin / tech_admin, admin, programs_manager. Refused while impersonating (in the controller). Re-checked by canManage().
Route::middleware(['auth:sanctum', 'role.or.permission:manage_programs,'.implode(',', ProgramAccess::MANAGER_ROLES), 'permission:'.Permissions::PROGRAM_EVALUATIONS_MANAGE, 'throttle:30,1'])
    ->prefix('admin/programs/{course}/evaluation-control')
    ->where(['course' => '[0-9]+'])
    ->group(function () {
        Route::post('open',     [ProgramEvaluationControlController::class, 'open']);
        Route::post('pause',    [ProgramEvaluationControlController::class, 'pause']);
        Route::post('reopen',   [ProgramEvaluationControlController::class, 'reopen']);
        Route::put('validity',  [ProgramEvaluationControlController::class, 'validity']);
        Route::post('cancel',   [ProgramEvaluationControlController::class, 'cancel']);
    });

// ─── The programs manager's attendance overview: every program, read-only, aggregated (same gate as above) ───
Route::middleware(['auth:sanctum', 'role.or.permission:manage_programs,'.implode(',', ProgramAccess::MANAGER_ROLES), 'throttle:120,1'])
    ->prefix('admin/programs-attendance')
    ->group(function () {
        Route::get('overview', [ProgramAttendanceOverviewController::class, 'overview']);
    });

// ─── PMD-1: the programs manager dashboard (quick cards, now / next, attention, last finished, per-program performance) ───
// Exactly the gate of the attendance overview above; read-only, no e-mail / phone. Actions stay on their own endpoints and gates.
Route::middleware(['auth:sanctum', 'role.or.permission:manage_programs,'.implode(',', ProgramAccess::MANAGER_ROLES), 'throttle:120,1'])
    ->prefix('admin/programs-dashboard')
    ->group(function () {
        Route::get('summary', [ProgramsManagerDashboardController::class, 'summary']);
        Route::get('programs/{course}/performance', [ProgramsManagerDashboardController::class, 'performance'])->where('course', '[0-9]+');
    });
