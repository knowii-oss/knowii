<?php

namespace App\Http\Controllers\Inertia;

use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\CommunityInvitation;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The link of an invitation email (#1242). The route is signed and temporary; a guest signs in or creates an account
 * first, then comes back here.
 */
class CommunityInvitationController extends Controller
{
    /**
     * The words of the join when the invitation hid the person (#1396, ADR 0079): where the choice comes from, and that
     * the switch is one per account
     */
    public const string HIDDEN_FROM_MEMBER_LIST = 'In the tool that this community used before, you chose to be hidden from its member list. So you are hidden from the member lists of all your communities here. You can change this in your profile.';

    /**
     * @throws AuthenticationException
     */
    public function accept(Request $request, CommunityInvitation $invitation): RedirectResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        try {
            $community = app(AcceptsCommunityInvitations::class)->accept($user, $invitation);
        } catch (BusinessException $e) {
            return redirect()->route('dashboard')->with('flash', ['banner' => $e->getMessage(), 'bannerStyle' => 'danger']);
        }

        $banner = 'Welcome to '.$community->name;
        if ($invitation->hidden_from_member_list && ! $user->showsInMemberList()) {
            $banner .= '. '.self::HIDDEN_FROM_MEMBER_LIST;
        }

        return redirect()->route('communities.show', ['communitySlug' => $community->slug])
            ->with('flash', ['banner' => $banner, 'bannerStyle' => 'success']);
    }
}
