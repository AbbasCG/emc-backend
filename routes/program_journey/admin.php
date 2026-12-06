<?php

// Program journey: admin routes. Added by its own phase; required from routes/program_journey.php (inherits the api prefix + middleware).

use App\Http\Controllers\Admin\ProgramAttendanceOverviewController;
use App\Http\Controllers\Admin\ProgramOverviewController;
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
    });

// ─── The programs manager's attendance overview: every program, read-only, aggregated (same gate as above) ───
Route::middleware(['auth:sanctum', 'role.or.permission:manage_programs,'.implode(',', ProgramAccess::MANAGER_ROLES), 'throttle:120,1'])
    ->prefix('admin/programs-attendance')
    ->group(function () {
        Route::get('overview', [ProgramAttendanceOverviewController::class, 'overview']);
    });
