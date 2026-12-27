<?php

namespace App\Http\Middleware;

use App\Constants;
use App\Enums\KnowiiCommunityVisibility;
use App\Http\Resources\UserProfileResource;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\User;
use App\Models\UserProfile;
use App\Support\Analytics;
use App\Support\BrowserHistory;
use App\Support\Features;
use App\Support\InstanceValues;
use App\Support\LegalPages;
use App\Support\Newsletter;
use App\Support\OpenIdConnect;
use App\Support\SecretAddresses;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tighten\Ziggy\Ziggy;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * A page asks the browser to encrypt its history only where the browser can do it (App\Support\BrowserHistory).
     *
     * A visit of a browser that has the files of an earlier version gets the answer "load the page again" before the page
     * runs: a page that nobody sees writes nothing (#1398). The parent gives the same answer, but after the page ran.
     */
    public function handle(Request $request, Closure $next)
    {
        BrowserHistory::decideEncryption($request);

        Inertia::version(fn (): ?string => $this->version($request));
        if ($request->method() === 'GET' && $request->header(Header::INERTIA) && $request->header(Header::VERSION, '') !== Inertia::getVersion()) {
            return $this->onVersionChange($request, new SymfonyResponse);
        }

        return parent::handle($request, $next);
    }

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * An Inertia visit to an address that holds a secret never becomes the previous address of the session (ADR 0064),
     * also when `inertia.store_previous_url` is on
     */
    public function shouldStoreCurrentUrl(Request $request, SymfonyResponse $response): bool
    {
        return ! SecretAddresses::holdsASecret($request) && parent::shouldStoreCurrentUrl($request, $response);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $retVal = [...parent::share($request),
            'ziggy' => fn () => [
                ...(new Ziggy)->toArray(),
                'location' => $request->url(),
            ],
            // The newsletter form of the footer (#938). Off at an address that holds a secret (ADR 0064): the form loads the
            // bot check of another host
            'newsletter' => fn () => SecretAddresses::holdsASecret($request) ? ['enabled' => false, 'turnstileSiteKey' => null] : Newsletter::pageProp(),
            // The values of this instance (#1653): the contact address, the publisher, the footer and the social links
            'instance' => fn () => InstanceValues::pageProp(),
            // The features that this instance has (#1908, ADR 0087): useFeature() reads it, and GET /features gives the same
            'features' => fn () => Features::names(),
            // The page view of the statistics (#1316, ADR 0064): null when the instance sets none and at an address that
            // holds a secret. Read when the response is built, so the error page of such an address gets null too
            'statistics' => fn () => Analytics::pageProp($request),
            // The legal pages that this instance has a text for (#1653): the footer, the sign-up and the forms name only
            // these, and a page that is not in the list answers 404
            'legalPages' => fn () => LegalPages::available(),
            // Sign in with an OpenID Connect provider (#1385): null when the instance has none, so that no page shows a
            // button. The error and the status come from the callback, for one request
            'oidc' => function () use ($request) {
                $error = $request->hasSession() ? $request->session()->get('oidc_error') : null;
                $status = $request->hasSession() ? $request->session()->get('oidc_status') : null;

                return OpenIdConnect::pageProp(is_string($error) ? $error : null, is_string($status) ? $status : null);
            },
        ];

        // The "Catch up" card (#1476): the date of the last visit when it was 7 days old or more, else null. Read when the
        // response is built, after the middleware that records the visit
        $retVal['catchUp'] = function () use ($request): ?array {
            if ($request->user() === null || ! $request->hasSession()) {
                return null;
            }
            $since = $request->session()->get(Constants::SESSION_CATCH_UP_SINCE);

            return is_string($since) ? ['since' => $since] : null;
        };

        // The account (`auth.user`, shared by ShareJetstreamData, which runs directly before this middleware) and the profile
        // of the member are API resources (ADR 0005): their keys
        // are named one by one, so a relation that the request loaded on the account (a policy reads the access groups or the
        // owned communities) never travels with them. tests/Feature/SharedPageDataTest.php holds the list of the keys
        $user = $request->user();
        if ($user instanceof User) {
            // The profile is read without becoming a relation of the account
            $userProfile = UserProfile::query()->where('user_id', $user->id)->first();
            $retVal['userProfile'] = $userProfile === null ? null : static fn () => UserProfileResource::make($userProfile)->resolve($request);
            // The bell shows the name of the community on each notification when the member is in more than one (#1484). The owner
            // of a community has no row of member there, and counts once also with one. The personal community of an account is
            // its own place, not a community that it shares: it does not count, as in "My events"
            // The closure keeps the user of this moment: a later middleware can change who the request answers for
            $retVal['communityCount'] = fn () => Community::query()
                ->where('visibility', '!=', KnowiiCommunityVisibility::Personal)
                ->where(static fn (Builder $mine) => $mine
                    ->where('owner_id', $user->id)
                    ->orWhereIn('id', CommunityMember::query()->where('user_id', $user->id)->select('community_id')))
                ->count();
        }

        return $retVal;
    }
}
