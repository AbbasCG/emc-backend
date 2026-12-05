<?php

// Program journey: evaluation routes. Added by its own phase; required from routes/program_journey.php (inherits the api prefix + middleware).

use App\Http\Controllers\Public\ProgramEvaluationController;
use Illuminate\Support\Facades\Route;

// Public post-program evaluation: no login, the secret link (token in the request body) is the credential. Throttled per IP.
Route::prefix('program-evaluations')->middleware('throttle:30,1')->group(function () {
    Route::post('inspect', [ProgramEvaluationController::class, 'inspect'])->name('program-evaluations.inspect');
    Route::post('submit', [ProgramEvaluationController::class, 'submit'])->name('program-evaluations.submit');
});
