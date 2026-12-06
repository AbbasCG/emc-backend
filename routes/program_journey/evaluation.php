<?php

// Program journey: evaluation routes. Added by its own phase; required from routes/program_journey.php (inherits the api prefix + middleware).

use App\Http\Controllers\Public\ProgramEvaluationController;
use Illuminate\Support\Facades\Route;

// Post-program evaluation: the secret link (token in the request body) AND the invitee's own sign-in (round 6: a shared link does not
// work for anyone else; 401 without sign-in, 403 NOT_INVITEE for another account). Throttled.
Route::prefix('program-evaluations')->middleware(['auth:sanctum', 'throttle:30,1'])->group(function () {
    Route::post('inspect', [ProgramEvaluationController::class, 'inspect'])->name('program-evaluations.inspect');
    Route::post('submit', [ProgramEvaluationController::class, 'submit'])->name('program-evaluations.submit');
});
