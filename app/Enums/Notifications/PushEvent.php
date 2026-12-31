<?php

namespace App\Enums\Notifications;

/**
 * What a user is told on their phone (owner, 2026-12-31). The value is the
 * event_code of its templates (migration 000167).
 */
enum PushEvent: string
{
    case ReadingsStarted = 'reading_period.collecting';
    case ReadingReturned = 'meter_reading.returned';

    /**
     * What the recipient must still be allowed to do in the building when
     * the message goes out.
     */
    public function permission(): string
    {
        return match ($this) {
            self::ReadingsStarted, self::ReadingReturned => 'reading.submit',
        };
    }

    /** The page the message opens. */
    public function page(): string
    {
        return match ($this) {
            self::ReadingsStarted, self::ReadingReturned => '/read',
        };
    }
}
