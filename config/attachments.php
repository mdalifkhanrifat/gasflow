<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Where uploaded files are kept
    |--------------------------------------------------------------------------
    |
    | A disk of config/filesystems.php that no URL reaches. Each file names
    | the disk it was written to, so changing this moves only new files.
    |
    */

    'disk' => 'private',

    /*
    |--------------------------------------------------------------------------
    | Photos (owner, 2026-12-27)
    |--------------------------------------------------------------------------
    |
    | What may be sent, and the JPEG that is kept of it. The pixel limit keeps
    | opening one inside the memory_limit of 256M: a PNG takes 8 bytes a pixel.
    |
    */

    'photo' => [
        'mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
        'max_kilobytes' => 10240,
        'max_pixels' => 24_000_000,
        'long_side' => 1600,
        'quality' => 80,
    ],

];
