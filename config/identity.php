<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Idle access sessions (decision D74, design V7.38)
    |--------------------------------------------------------------------------
    |
    | Minutes without a request after which an access session expires: the
    | scheduler runs the database sweep every five minutes with this value, and
    | the next request of an expired session is signed out. It follows the
    | Laravel session lifetime unless set on its own; a shorter value signs idle
    | users out sooner. The database refuses less than 15 minutes (the "online
    | now" window). Read only through App\Services\Identity\IdleSessions, so a
    | setting stored elsewhere later changes one place.
    |
    */

    'idle_session_minutes' => (int) env('IDLE_SESSION_MINUTES', env('SESSION_LIFETIME', 120)),

];
