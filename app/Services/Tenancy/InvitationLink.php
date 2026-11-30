<?php

namespace App\Services\Tenancy;

use App\Models\Tenancy\OrganizationMembership;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\URL;

/**
 * The link of an invitation (D64-1): a Laravel signed URL, valid for seven
 * days, naming the membership and its user, so the invitation is read as
 * that user before anyone signs in. The signature is relative (the path and
 * query, not the host), and the email opens the Vue page on the configured
 * address, which asks the API with the same path tail and query.
 */
final class InvitationLink
{
    public const int VALID_DAYS = 7;

    public const string ROUTE = 'api.invitations.show';

    private const string API_PREFIX = '/api/v1/invitations/';

    private const string PAGE_PREFIX = '/invitations/';

    public static function for(OrganizationMembership $membership): string
    {
        $signed = URL::temporarySignedRoute(
            self::ROUTE,
            Date::now()->addDays(self::VALID_DAYS),
            ['membership' => $membership->id, 'user' => $membership->user_id],
            absolute: false,
        );

        return rtrim((string) config('app.url'), '/').self::PAGE_PREFIX.substr($signed, strlen(self::API_PREFIX));
    }
}
