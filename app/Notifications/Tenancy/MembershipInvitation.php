<?php

namespace App\Notifications\Tenancy;

use App\Models\Tenancy\OrganizationMembership;
use App\Services\Tenancy\InvitationLink;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The invitation email (D64-1), in the invitee's own language: the
 * organization's name and the signed link to accept, valid for seven days.
 */
final class MembershipInvitation extends Notification
{
    public function __construct(
        private readonly OrganizationMembership $membership,
        private readonly string $organizationName,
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
        return (new MailMessage)
            ->subject(__('You are invited to :organization', ['organization' => $this->organizationName]))
            ->line(__('You are invited to work in :organization on GasFlow.', ['organization' => $this->organizationName]))
            ->action(__('Accept the invitation'), InvitationLink::for($this->membership))
            ->line(__('This invitation link will expire in :count days.', ['count' => InvitationLink::VALID_DAYS]))
            ->line(__('If you did not expect this invitation, no further action is required.'));
    }
}
