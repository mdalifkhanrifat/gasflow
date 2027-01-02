<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\Log;

/**
 * Until an organization has an SMS account (Phase 10D), a text message goes
 * to the log only, without its text and the whole number.
 */
final class LoggedSms implements SmsSender
{
    /** provider_reference of a message that reached nobody. */
    public const string REFERENCE = 'log';

    public function send(string $phone, string $text): string
    {
        Log::info('SMS written to the log only: no SMS account.', ['to' => '*'.substr($phone, -3), 'characters' => mb_strlen($text)]);

        return self::REFERENCE;
    }
}
