<?php

// Program journey: round 7 dashboard routes. Required from routes/program_journey.php (inherits the api prefix + middleware).
//
//   student  the signed-in user's join cards, workshop suggestions, suggestion views and (round 8) suggestion clicks (any account:
//            `learner`, learning is not a role)
//   admin    «أثر اقتراحات الورش», on exactly the gate of admin/programs-attendance/overview
//
// No meeting URL is returned here: only the join POSTs of join.php return it.

use App\Http\Controllers\Admin\ProgramSuggestionImpactController;
use App\Http\Controllers\ProgramJourney\ProgramDashboardController;
use App\Support\ProgramAccess;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'learner', 'throttle:60,1'])->prefix('student')->group(function () {
    Route::get('program-join-cards',   [ProgramDashboardController::class, 'joinCards']);
    Route::get('workshop-suggestions', [ProgramDashboardController::class, 'suggestions']);
});

Route::middleware(['auth:sanctum', 'learner', 'throttle:30,1'])
    ->post('student/workshop-suggestions/{course}/seen', [ProgramDashboardController::class, 'seen']);

// round 8: a click on a suggestion card's action — the server-side evidence behind «اقتراح اللوحة» (RegistrationSource::resolve); its
// own named limiter (30/min per user, AppServiceProvider)
Route::middleware(['auth:sanctum', 'learner', 'throttle:program-suggestion-engage'])
    ->post('student/workshop-suggestions/{course}/engage', [ProgramDashboardController::class, 'engage']);

Route::middleware(['auth:sanctum', 'role.or.permission:manage_programs,'.implode(',', ProgramAccess::MANAGER_ROLES), 'throttle:120,1'])
    ->prefix('admin/programs-suggestions')
    ->group(function () {
        Route::get('overview', [ProgramSuggestionImpactController::class, 'overview']);
    });
