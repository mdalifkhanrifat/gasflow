<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Keys the push services know this installation by (VAPID)
    |--------------------------------------------------------------------------
    |
    | Made once with `php artisan push:keys`. Without both keys push is off.
    | New keys make every subscription useless: each user has to switch
    | notices on again. The subject is where a push service reaches whoever
    | runs this installation: a mailto: or an https address.
    |
    */

    'public_key' => env('VAPID_PUBLIC_KEY'),
    'private_key' => env('VAPID_PRIVATE_KEY'),
    'subject' => env('VAPID_SUBJECT') ?: 'mailto:'.env('MAIL_FROM_ADDRESS', 'no-reply@example.com'),

    /*
    |--------------------------------------------------------------------------
    | Push services messages may go to
    |--------------------------------------------------------------------------
    |
    | A browser says itself where its messages go, and the server posts there:
    | only to these hosts, or a host below one that starts with a dot.
    | Chrome and Edge on Android, Firefox, Safari, Edge on Windows.
    |
    */

    'hosts' => ['fcm.googleapis.com', '.push.services.mozilla.com', '.push.apple.com', '.notify.windows.com'],

    // Seconds to wait for a push service, and seconds it keeps a message for a phone that is off.
    'timeout' => 10,
    'ttl' => 3 * 24 * 60 * 60,

];
