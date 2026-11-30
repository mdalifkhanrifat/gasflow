<?php

namespace App\Http\Controllers\Tenancy;

use App\Actions\Tenancy\AcceptInvitation;
use App\Http\Controllers\Controller;
use App\Http\Resources\Tenancy\InvitationResource;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * An invitation opened from its signed link (D64-1): shown, then accepted.
 */
class InvitationController extends Controller
{
    /**
     * The organization and email of an open invitation.
     */
    public function show(Request $request, int $membership, AcceptInvitation $accept): InvitationResource
    {
        return new InvitationResource($accept->open($membership, $request->integer('user')));
    }

    /**
     * Accepts it: a new user chooses a name and password and is signed in.
     */
    public function update(Request $request, int $membership, AcceptInvitation $accept): Response
    {
        $user = $accept->handle($membership, $request->integer('user'), $request->user(), $request->only('name', 'password', 'password_confirmation'));

        if (! Auth::guard('web')->check()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
        }

        return response()->noContent();
    }
}
