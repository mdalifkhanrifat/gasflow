<?php

namespace App\Enums\Notifications;

/**
 * How a customer is reached; the channel of their notifications.
 */
enum MessageChannel: string
{
    case Sms = 'sms';
    case Email = 'email';
}
