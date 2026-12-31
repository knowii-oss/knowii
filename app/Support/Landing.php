<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiSpaceType;
use App\Models\Community;
use App\Models\Program;
use App\Models\Space;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Facades\URL;

/**
 * The landing (#1612, ADR 0057): the page of a community that a person was reading when they signed up or asked for a
 * sign-in link. The session keeps it as the intended address (ADR 0044, point 15). The link of the address check and the
 * sign-in link carry it too, so that the person lands in the community when the link opens in another browser.
 *
 * A landing is never a full address and never a text that the application received. It is a path that the router of this
 * instance gives to one of the routes of ROUTES or of JOIN_ROUTES, and the code builds it again from the name of the route and its
 * parameters. The host, the scheme, the query and the fragment of the text are never used (after a join only, the question of the
 * search and of the members goes along, see QUESTION_ROUTES). A text that fails a check
 * gives null, without an error: the person then lands as before (the address of the session, else the dashboard).
 *
 * The class holds no state and writes to no table. It chooses an address only: the page answers with its own rules, and
 * nobody joins a community here. afterJoin() chooses the first page after a join (#1398, ADR 0083), beside remember().
 */
final class Landing
{
    /**
     * The pages that a visitor may open: the named GET routes of the group `auth.optional` of routes/web.php.
     *
     * WARNING: this list must remain aligned with that group. tests/Feature/LandingTest.php compares the two.
     */
    public const array ROUTES = ['communities.show', 'spaces.show', 'posts.show', 'pages.show', 'resources.show', 'events.show'];

    /**
     * The page of a program (#1862)
     */
    public const string PROGRAM_ROUTE = 'programs.show';

    /**
     * The pages for signed-in people whose address stays in the link of an email for a person who is not a member, in an open community
     * (#1883, ADR 0044, "Who can join", point 7): the way back after a sign-up, a check of the address and a join. More pages offer "Join".
     *
     * An allow list of its own: a visitor cannot open these pages, so they are not in the group `auth.optional`.
     */
    public const array JOIN_ROUTES = [self::PROGRAM_ROUTE];

    /**
     * The pages for the members that a person opens with a question (`?query=`). A join from such a link goes on to the answer
     * (afterJoin()). An allow list of its own: a landing in a link of an email or in the session has no question
     */
    public const array QUESTION_ROUTES = ['members.index', 'search.index'];

    /**
     * The question of a page of QUESTION_ROUTES in its address
     */
    private const string QUESTION_PARAMETER = 'query';

    /**
     * The home of a community: the landing when the page of the link is not for this person
     */
    public const string HOME_ROUTE = 'communities.show';

    /**
     * The page of a space: the landing space of a community after a join (#1398)
     */
    public const string SPACE_ROUTE = 'spaces.show';

    /**
     * The link of an invitation (ADR 0019): the session that holds it keeps it
     */
    public const string INVITATION_ROUTE = 'community-invitations.accept';

    /**
     * The page of an invite link (#1391, ADR 0062): the session that holds it keeps it. It is not a landing: its token is
     * in the session, never in a link of a mail
     */
    public const string INVITE_LINK_ROUTE = 'invite-links.show';

    /**
     * The intended addresses that a link of the address check or a sign-in link never replaces
     */
    public const array KEPT_ROUTES = [self::INVITATION_ROUTE, self::INVITE_LINK_ROUTE];

    /**
     * The name of the landing in the query of the link of the address check. Its value is the path with "." in the place of
     * "/" and without the first slash (linkValueOf): no character of it needs an escape in an address
     */
    public const string LINK_PARAMETER = 'landing';

    /**
     * A longer text is not read
     */
    public const int MAX_LENGTH = 2048;

    /**
     * Where the session keeps the intended address (the key of the framework)
     */
    private const string SESSION_KEY = 'url.intended';

    private const string COMMUNITY_PARAMETER = 'communitySlug';

    private const string SPACE_PARAMETER = 'spaceSlug';

    private const string PAGE_PARAMETER = 'pageSlug';

    private const string PROGRAM_PARAMETER = 'programSlug';

    /**
     * Where the session keeps the landing of a sign-in link while the challenge of the second factor runs, beside the
     * `login.id` of Fortify. The value is a path of pathOf(): it depends on no account
     */
    private const string HELD_SESSION_KEY = 'login.landing';

    /**
     * The characters of a slug, for each parameter of a landing
     */
    private const string SLUG_PATTERN = '/\A[a-z0-9-]+\z/';

    /**
     * The longest parameter of a landing: the longest slug that the application makes. A slug has at most
     * Constants::MAX_LENGTH_SLUG characters (config/sluggable.php), plus the number that makes it unique in its parent
     * ("-2"): a separator and the digits of an integer (19 at most)
     */
    private const int MAX_LENGTH_PARAMETER = Constants::MAX_LENGTH_SLUG + 20;

    /**
     * The value of a landing in a link: slugs and the fixed words of the routes, with a "." between them
     */
    private const string LINK_VALUE_PATTERN = '/\A[a-z0-9-]+(?:\.[a-z0-9-]+)*\z/';

    /**
     * The landing of any text (the address of the session, the parameter of a link, a value of the cache), or null.
     * The result holds no character of the text by another way than the parameters of the route, which are slugs.
     */
    public static function pathOf(?string $address): ?string
    {
        $page = self::pageOf(self::routeOf($address));

        return $page === null ? null : route($page['name'], $page['parameters'], false);
    }

    /**
     * The page after a join (#1398, ADR 0083, design 3.11), after the commit of the join: a path, in this order:
     *
     * 1. The page that the person opened (`$from`), when it is a page of ROUTES in a space of this community, other than
     *    the home, the space is not a link space, and the member now reads that space (`SpacePolicy::view`). The space is
     *    checked, not the item: the page answers with its own rules. Or a page of JOIN_ROUTES: a program of this community that
     *    the member now sees (`ProgramPolicy::view`). A draft and an address of nothing give the next point (#1883).
     * 2. A page of QUESTION_ROUTES of this community, when the link has a question: the search or the members, with that question.
     * 3. The landing space of the community, when it is a space of this community, not a link space, and the member
     *    reads it.
     * 4. The home of the community.
     *
     * It asks `view` only: a member never lands on a page without access or on a lock page. The memberships and the access
     * groups of the account are read again first, so the groups that the join gave count. It writes nothing.
     */
    public static function afterJoin(User $member, Community $community, ?string $from = null): string
    {
        $member->unsetRelation('communities')->unsetRelation('accessGroups');
        $gate = Gate::forUser($member);

        $page = self::pageOf(self::routeOf($from));
        if ($page !== null && ($page['parameters'][self::COMMUNITY_PARAMETER] ?? null) !== $community->slug) {
            $page = null;
        }
        if ($page !== null && $page['name'] === self::PROGRAM_ROUTE) {
            $program = Program::query()->where('community_id', $community->id)->where('slug', $page['parameters'][self::PROGRAM_PARAMETER] ?? '')->first()
                // The rule of the program reads its community: the one that is already here
                ?->setRelation('community', $community);
            if ($program !== null && $gate->allows('view', $program)) {
                return route($page['name'], $page['parameters'], false);
            }
        }

        $spaceSlug = $page['parameters'][self::SPACE_PARAMETER] ?? null;
        if ($page !== null && $page['name'] !== self::HOME_ROUTE && $spaceSlug !== null) {
            $space = Space::query()->where('community_id', $community->id)->where('slug', $spaceSlug)->first();
            if ($space !== null && $space->type !== KnowiiSpaceType::Link && $gate->allows('view', $space)) {
                return route($page['name'], $page['parameters'], false);
            }
        }

        $asked = self::questionPageOf($from, $community);
        if ($asked !== null && $gate->allows('view', $community)) {
            return $asked;
        }

        $landing = self::landingSpaceOf($member, $community);
        if ($landing !== null) {
            return route(self::SPACE_ROUTE, [self::COMMUNITY_PARAMETER => $community->slug, self::SPACE_PARAMETER => $landing->slug], false);
        }

        return route(self::HOME_ROUTE, [self::COMMUNITY_PARAMETER => $community->slug], false);
    }

    /**
     * The landing space of the community for this member (#1398, design 3.11.3), as the setting is stored now: a space of
     * this community, not a link space, that the member reads (`SpacePolicy::view`, never a space that they see locked).
     * Else null. The first page after a join and the step "Read" of the "Getting started" card use the same rule.
     */
    public static function landingSpaceOf(User $member, Community $community): ?Space
    {
        $landing = Space::query()
            ->where('community_id', $community->id)
            ->whereIn('id', Community::query()->whereKey($community->id)->select('landing_space_id'))
            ->first()
            // The rules of the space read its community: the one that is already here
            ?->setRelation('community', $community);

        return $landing !== null && $landing->type !== KnowiiSpaceType::Link && Gate::forUser($member)->allows('view', $landing) ? $landing : null;
    }

    /**
     * The landing of the intended address of the session, or null (also without a session: a command, a job)
     */
    public static function fromSession(): ?string
    {
        return self::pathOf(self::intended(request()));
    }

    /**
     * Whether the address that waits in the session has the form of the page of a program (#1883): the sign-in page and the
     * sign-up page then say why the person is there. Only the form counts, and nothing is read: the answer is the same for each
     * community and each program, also for one that does not exist
     */
    public static function waitsForProgram(Request $request): bool
    {
        return (self::pageOf(self::routeOf(self::intended($request)))['name'] ?? null) === self::PROGRAM_ROUTE;
    }

    /**
     * The landing as the link of the address check carries it, or null: the path of pathOf() without its first slash, with
     * "." in the place of "/" ("community.x.space.y.post.z"). A slug holds no ".", so the path comes back as it was. The
     * value needs no escape, so the query of the link stays the same when a program writes its escapes again.
     */
    public static function linkValueOf(?string $address): ?string
    {
        $path = self::pathOf($address);
        if ($path === null) {
            return null;
        }

        $value = str_replace('/', '.', ltrim($path, '/'));

        // Only a value that reads back as the same landing goes in a link
        return self::pathOfLinkValue($value) === $path ? $value : null;
    }

    /**
     * The landing of the value that a link of the address check carries, or null. The value holds only the characters of
     * LINK_VALUE_PATTERN (so no "/", no "%" and no empty part), and every check of pathOf() runs on the path that it gives.
     */
    public static function pathOfLinkValue(?string $value): ?string
    {
        if ($value === null || strlen($value) > self::MAX_LENGTH || preg_match(self::LINK_VALUE_PATTERN, $value) !== 1) {
            return null;
        }

        return self::pathOf('/'.str_replace('.', '/', $value));
    }

    /**
     * After the link of the address check proved who the person is: the page of the link becomes the intended address of
     * the session, and the answer of the address check goes there. It stops at the first point that applies:
     *
     * 1. The session already holds a page of a community, the link of an invitation or the page of an invite link: it wins
     *    (it is the newer intent of this browser, and the flow of an invitation or of an invite link stays as it is).
     * 2. The text is not a landing.
     * 3. No community has the slug, or it is a personal community.
     * 4. The home of the community is the target.
     * 5. A page of JOIN_ROUTES is the target when the person is a member, or when the community is open: the page offers "Join"
     *    then (#1883). Else the home of the community. The program is not read.
     * 6. A page in a space is the target when the space exists and the person may read it or sees it locked, or when the page
     *    is a free lesson for them (#1881). Else the home of the community.
     *
     * "It stops" means the landing of before: the address of the session when it has one, else the dashboard.
     */
    public static function remember(Request $request, User $user, ?string $address): void
    {
        self::intend($request, $user, $address, false);
    }

    /**
     * After a sign-in link signed the person in: the same as remember(), with one more stop after point 3: the account is
     * not a member of the community (the owner is a member). The person who asks for a sign-in link is not always the
     * person who owns the address, so a sign-in link never takes an account to a community that it did not join.
     */
    public static function rememberForMember(Request $request, User $user, ?string $address): void
    {
        self::intend($request, $user, $address, true);
    }

    /**
     * A sign-in link of an account with the second factor: the session keeps the path of the landing of the link until the
     * code is accepted, and replaces the one of an earlier challenge. Only pathOf() runs here: nothing is read of the
     * account, and the intended address of the session does not change.
     */
    public static function holdForChallenge(Request $request, ?string $address): void
    {
        self::forgetHeld($request);

        $path = self::pathOf($address);
        if ($path !== null && $request->hasSession()) {
            $request->session()->put(self::HELD_SESSION_KEY, $path);
        }
    }

    /**
     * The landing that the session kept for the challenge of the second factor, read and removed at once, or null
     */
    public static function pullHeld(Request $request): ?string
    {
        $path = $request->hasSession() ? $request->session()->pull(self::HELD_SESSION_KEY) : null;

        return is_string($path) ? $path : null;
    }

    /**
     * Removes the landing that the session kept for a challenge of the second factor: another sign-in started
     */
    public static function forgetHeld(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::HELD_SESSION_KEY);
        }
    }

    /**
     * The steps of remember() and of rememberForMember()
     */
    private static function intend(Request $request, User $user, ?string $address, bool $onlyForMember): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $held = self::routeOf(self::intended($request));
        if (self::pageOf($held) !== null || in_array($held?->getName(), self::KEPT_ROUTES, true)) {
            return;
        }

        $page = self::pageOf(self::routeOf($address));
        if ($page === null) {
            return;
        }

        $community = Community::query()->where('slug', $page['parameters'][self::COMMUNITY_PARAMETER] ?? '')->first();
        if ($community === null || $community->visibility === KnowiiCommunityVisibility::Personal) {
            return;
        }

        if ($onlyForMember && ! $user->belongsToCommunity($community)) {
            return;
        }

        $target = route(self::HOME_ROUTE, [self::COMMUNITY_PARAMETER => $community->slug]);

        if (in_array($page['name'], self::JOIN_ROUTES, true) && ($community->isOpen() || $user->belongsToCommunity($community))) {
            $target = route($page['name'], $page['parameters']);
        }

        $spaceSlug = $page['parameters'][self::SPACE_PARAMETER] ?? null;
        if ($page['name'] !== self::HOME_ROUTE && $spaceSlug !== null) {
            $space = $community->spaces()->where('slug', $spaceSlug)->first();

            // A member who sees the space locked lands on its lock page (#1421), and a member who reads a free lesson of a
            // space that is hidden for them on this lesson (#1881, ADR 0086)
            if ($space !== null && (Gate::forUser($user)->any(['view', 'viewLocked'], $space) || PreviewAccess::bySlug($user, $space->setRelation('community', $community), $page['parameters'][self::PAGE_PARAMETER] ?? '') !== null)) {
                $target = route($page['name'], $page['parameters']);
            }
        }

        $request->session()->put(self::SESSION_KEY, $target);
    }

    /**
     * The intended address of the session, or null
     */
    private static function intended(Request $request): ?string
    {
        $intended = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;

        return is_string($intended) ? $intended : null;
    }

    /**
     * The name and the parameters of a route of ROUTES or of JOIN_ROUTES, or null: no route, a route that is in no list, or a
     * parameter that holds another character than the ones of a slug, or that is longer than a slug. Every slug of the
     * application is made of these characters (the slugs that the models make from a name, and the marker of a deleted
     * post). On an instance without programs, the page of a program is the home of its community (#1908): a link of a mail
     * from before never lands on an address that does not exist.
     *
     * @return array{name: string, parameters: array<string, string>}|null
     */
    private static function pageOf(?Route $route): ?array
    {
        $name = $route?->getName();
        if ($route === null || $name === null || ! in_array($name, [...self::ROUTES, ...self::JOIN_ROUTES], true)) {
            return null;
        }

        $parameters = [];
        foreach ($route->parameterNames() as $parameter) {
            $value = is_string($parameter) ? $route->parameter($parameter) : null;
            if (! is_string($parameter) || ! is_string($value) || strlen($value) > self::MAX_LENGTH_PARAMETER || preg_match(self::SLUG_PATTERN, $value) !== 1) {
                return null;
            }

            $parameters[$parameter] = $value;
        }

        if ($name === self::PROGRAM_ROUTE && ! Features::exists(KnowiiFeature::Programs)) {
            return ['name' => self::HOME_ROUTE, 'parameters' => array_intersect_key($parameters, [self::COMMUNITY_PARAMETER => true])];
        }

        return ['name' => $name, 'parameters' => $parameters];
    }

    /**
     * The page of a link with a question, in this community: the search or the members, with that question and nothing else of the
     * address. Null for another page, and for a link without a question
     */
    private static function questionPageOf(?string $address, Community $community): ?string
    {
        $route = self::routeOf($address);
        $name = $route?->getName();
        if ($route === null || $name === null || ! in_array($name, self::QUESTION_ROUTES, true) || $route->parameter(self::COMMUNITY_PARAMETER) !== $community->slug) {
            return null;
        }

        parse_str((string) parse_url((string) $address, PHP_URL_QUERY), $values);
        $question = $values[self::QUESTION_PARAMETER] ?? null;
        if (! is_string($question) || ! mb_check_encoding($question, 'UTF-8') || trim($question) === '') {
            return null;
        }

        return route($name, [self::COMMUNITY_PARAMETER => $community->slug, self::QUESTION_PARAMETER => $question], false);
    }

    /**
     * The route that answers a GET of the path of the text, with the parameters of that path, or null: no text, a text
     * that is too long, no path, a path that does not start with "/", or a path that no route answers but the fallback
     * route (which has no name).
     */
    private static function routeOf(?string $address): ?Route
    {
        if ($address === null || $address === '' || strlen($address) > self::MAX_LENGTH) {
            return null;
        }

        $path = parse_url($address, PHP_URL_PATH);
        if (! is_string($path) || ! str_starts_with($path, '/')) {
            return null;
        }

        // A request for the path alone, on the host of the application. A REQUEST_URI that starts with "/" is read as it
        // is: no part of the text becomes a host
        $host = parse_url(URL::to('/'), PHP_URL_HOST);
        $probe = new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path, 'HTTP_HOST' => is_string($host) ? $host : 'localhost']);

        // The order of the router: the first route that answers, and the fallback route last (it has no name: it is no
        // landing). matches() changes nothing, and the parameters are bound to a copy: the routes of the collection are
        // shared with the request that runs, which keeps its own parameters
        foreach (Router::getRoutes()->get('GET') as $route) {
            if (! $route->isFallback && $route->matches($probe)) {
                return (clone $route)->bind($probe);
            }
        }

        return null;
    }
}
