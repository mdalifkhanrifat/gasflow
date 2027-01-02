<?php

namespace App\Notifications\Customers;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An email to a customer in the name of the gas vendor, with a button to the
 * bill when there is a link to it. Its text comes from notification_templates.
 */
final class CustomerEmail extends Notification
{
    public function __construct(
        private readonly string $vendor,
        private readonly string $subject,
        private readonly string $text,
        private readonly ?string $billUrl,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->from(config()->string('mail.from.address'), $this->vendor)
            ->subject($this->subject)
            ->greeting($this->subject)
            ->line($this->text)
            ->salutation($this->vendor);

        return $this->billUrl === null ? $mail : $mail->action(__('billing.see_bill'), $this->billUrl);
    }
}
