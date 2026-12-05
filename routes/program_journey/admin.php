<?php

// Program journey: admin routes. Added by its own phase; required from routes/program_journey.php (inherits the api prefix + middleware).

use App\Http\Controllers\Admin\ProgramOverviewController;
use Illuminate\Support\Facades\Route;

// ─── The program details page: overview, participants, evaluation results, mail log (read-only) ───
// Exactly the gate of the admin courses routes in routes/api.php (same role list), so whoever manages programs there manages them here.
// The programs-manager's own instructor / student / other roles are refused by the role middleware before the controller runs.
Route::middleware(['auth:sanctum', 'role:admin,super_admin,tech_admin,department_manager,programs_manager', 'throttle:120,1'])
    ->prefix('admin/programs/{course}')
    ->where(['course' => '[0-9]+'])
    ->group(function () {
        Route::get('overview',      [ProgramOverviewController::class, 'overview']);
        Route::get('participants',  [ProgramOverviewController::class, 'participants']);
        Route::get('evaluations',   [ProgramOverviewController::class, 'evaluations']);
        Route::get('notifications', [ProgramOverviewController::class, 'notifications']);
    });
