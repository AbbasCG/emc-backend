<?php

// Program journey: share + join routes. Required from routes/program_journey.php (inherits the api prefix + middleware).
//
// The slug is the COURSE slug (a one-session workshop has one too), the code is the public meeting code of program_occurrences.
// The external meeting link is returned ONLY by the join POSTs, to a signed-in participant who passed the server checks.

use App\Http\Controllers\ProgramJourney\ProgramShareController;
use Illuminate\Support\Facades\Route;

Route::middleware(['optional.sanctum', 'throttle:120,1'])->group(function () {
    Route::get('programs/{slug}/share',                [ProgramShareController::class, 'show']);
    Route::get('programs/{slug}/sessions/{code}/share', [ProgramShareController::class, 'show']);
});

Route::middleware(['auth:sanctum', 'throttle:40,1'])->group(function () {
    Route::post('programs/{slug}/join',                [ProgramShareController::class, 'join']);
    Route::post('programs/{slug}/sessions/{code}/join', [ProgramShareController::class, 'join']);
});
