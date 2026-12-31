<?php

namespace App\Exceptions\Notifications;

use RuntimeException;

/**
 * No push service took a message; the queue tries again later.
 */
final class PushServiceUnavailable extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No push service took the message; it is tried again.');
    }
}
