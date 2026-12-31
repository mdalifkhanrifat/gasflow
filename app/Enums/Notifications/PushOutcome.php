<?php

namespace App\Enums\Notifications;

/**
 * What a push service did with a message.
 */
enum PushOutcome: string
{
    case Accepted = 'accepted';
    /** The subscription ended: the browser forgot it or notices were switched off. */
    case Gone = 'gone';
    /** Not now: busy, broken or not reached. */
    case Later = 'later';
    /** Never like this: the keys or the message are wrong. */
    case Refused = 'refused';
}
