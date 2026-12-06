<?php

/*
|--------------------------------------------------------------------------
| Program journey routes (workshops + courses)
|--------------------------------------------------------------------------
|
| Required from the END of routes/api.php, so everything below inherits the `api` prefix and the `api` middleware group.
| One file per concern, each owned by one phase, so phases never edit the same lines:
|
|   mail        signed calendar (.ics) links used by the program mail
|   join        public share page payloads + «انضمام» (meeting link behind a server check)
|   attendance  confirmed attendance, sheets, approval (admin + instructor)
|   evaluation  public evaluation form + results
|   admin       the program details page (overview, participants, evaluations, notifications)
|   dashboard   round 7: the user's join cards + workshop suggestions, and the admin «أثر اقتراحات الورش»
*/

foreach (['mail', 'join', 'attendance', 'evaluation', 'admin', 'dashboard'] as $concern) {
    require __DIR__.'/program_journey/'.$concern.'.php';
}
