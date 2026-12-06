<?php

use App\Http\Controllers\ProgramCalendarController;
use Illuminate\Support\Facades\Route;

// Program journey: the calendar (.ics) links used by program mail. Required from routes/program_journey.php (inherits the api prefix + middleware).
// Public (a mail client has no session) but SIGNED: only a link EMC built is accepted, a changed id or signature is a 403.
Route::middleware(['signed', 'throttle:60,1'])->prefix('calendar/programs')->group(function () {
    Route::get('{course}/occurrences/{occurrence}.ics', [ProgramCalendarController::class, 'occurrence'])
        ->whereNumber(['course', 'occurrence'])->name('programs.occurrence.ics');
    Route::get('{course}.ics', [ProgramCalendarController::class, 'course'])
        ->whereNumber('course')->name('programs.course.ics');
});
