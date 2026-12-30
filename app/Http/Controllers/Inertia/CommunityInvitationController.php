<?php

namespace App\Http\Controllers\Inertia;

use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Exceptions\BusinessException;
use App\Exceptions\PlanRefusalException;
use App\Http\Controllers\Controller;
use App\Models\CommunityInvitation;
use App\Support\AccessReasonFor;
use App\Support\Landing;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The link of an invitation email (#1242). The route is signed and temporary; a guest signs in or creates an account
 * first, then comes back here. A person who joins goes to the page after a join (#1398, Landing::afterJoin()).
 */
class CommunityInvitationController extends Controller
{
    /**
     * The words of the join when the invitation hid the person (#1396, ADR 0079): where the choice comes from, and that
     * the switch is one per account
     */
    public const string HIDDEN_FROM_MEMBER_LIST = 'In the tool that this community used before, you chose to be hidden from its member list. So you are hidden from the member lists of all your communities here. You can change this in your account settings.';

    /**
     * The link of that message to the switch of the account settings (#1795). WARNING: aligned with MEMBER_LIST_SETTING_LINK and
     * MEMBER_LIST_SECTION_ID (membership-texts.ts)
     */
    public const string MEMBER_LIST_SETTING_LINK = 'Open the member list setting';

    public const string MEMBER_LIST_SECTION_ID = 'member-list';

    /**
     * @throws AuthenticationException
     */
    public function accept(Request $request, CommunityInvitation $invitation): RedirectResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $wasShown = $user->showsInMemberList();
        try {
            $accepted = app(AcceptsCommunityInvitations::class)->accept($user, $invitation);
        } catch (PlanRefusalException $e) {
            // The community is full, and the person keeps the invitation (#1910): the message has its last day, so it stays until they close it
            return redirect()->route('dashboard')->with('flash', ['banner' => $e->getMessage(), 'bannerStyle' => 'danger', 'bannerSticky' => true]);
        } catch (BusinessException $e) {
            return redirect()->route('dashboard')->with('flash', ['banner' => $e->getMessage(), 'bannerStyle' => 'danger']);
        }

        // A person who became a member now goes to the page after a join (#1398, ADR 0083); a member already goes to the
        // community home. The banner is the same
        $community = $accepted->community;
        $target = $accepted->joined
            ? Landing::afterJoin($user, $community)
            : route(Landing::HOME_ROUTE, ['communitySlug' => $community->slug], false);

        return redirect()->to($target)
            ->with('flash', self::joinFlash($community->name, $wasShown && ! $user->showsInMemberList(), AccessReasonFor::earlierInWords($accepted->hadAccess, $user)));
    }

    /**
     * The one message of a join by the mail link or an invite link (#1795): "Welcome to <community>", or, when the join hid
     * a person who was shown (#1396, ADR 0079 decision 16), the welcome with the words of the hide and a link to the
     * switch. That message stays until the person closes it, so that they read it at their own speed. The same for an access
     * group that gave nothing because the person had it for a time before (`$earlier`, #1452).
     *
     * @return array{banner: string, bannerStyle: string, bannerSticky?: bool, bannerAction?: array{label: string, href: string}}
     */
    public static function joinFlash(string $communityName, bool $hidden, string $earlier = ''): array
    {
        if (! $hidden) {
            return $earlier === ''
                ? ['banner' => 'Welcome to '.$communityName, 'bannerStyle' => 'success']
                : ['banner' => 'Welcome to '.$communityName.'. '.$earlier, 'bannerStyle' => 'success', 'bannerSticky' => true];
        }

        return [
            'banner' => 'Welcome to '.$communityName.'. '.($earlier === '' ? '' : $earlier.' ').self::HIDDEN_FROM_MEMBER_LIST,
            'bannerStyle' => 'success',
            'bannerSticky' => true,
            'bannerAction' => [
                'label' => self::MEMBER_LIST_SETTING_LINK,
                'href' => route('profile.show', absolute: false).'#'.self::MEMBER_LIST_SECTION_ID,
            ],
        ];
    }
}
