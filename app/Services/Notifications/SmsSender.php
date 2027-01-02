<?php

namespace App\Services\Notifications;

/**
 * Hands a text message to who sends it.
 */
interface SmsSender
{
    /**
     * @param  string  $phone  01XXXXXXXXX
     * @return string the provider's reference of the message
     *
     * @throws \Throwable when it was not taken; trying later may help
     */
    public function send(string $phone, string $text): string;
}
