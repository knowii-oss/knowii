<?php

namespace App\Http\Controllers\API;

use App\Contracts\Communities\CreatesCommunities;
use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\Communities\UpdatesCommunities;
use App\Contracts\Communities\VerifiesCommunityNameAvailability;
use App\Enums\KnowiiCommunityVisibility;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Support\Pagination;
use App\Support\PublicCommunity;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CommunityApiController extends Controller
{
    use ApiResponses;

    /**
     * The end of a sentence about a 403. For the join policy too
     */
    public const string NOT_IN_THE_PLAN = 'its plan has no private community. `metadata.reason` then says it. The owner and the admins get `plan_required` (a token needs `communities:read` too), with the `plan` that has it, or null, and with `plan_url` when there is one. A token without `communities:read` gets `not_available`';

    /**
     * List the communities of the current member: the ones they own and the ones they belong to, by name (#828).
     * Offset pagination (ADR 0011). Lists never carry the large fields (moderator rights, member count): get one community.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('limit', description: 'Number of communities (default 10, maximum 100)', type: 'int', example: 10)]
    #[QueryParameter('offset', description: 'Number of communities to skip (default 0)', type: 'int', example: 0)]
    #[QueryParameter('visibility', description: 'Only this visibility: personal, private or public', type: 'string', example: 'public')]
    #[QueryParameter('query', description: 'Only the communities whose name contains this text (case-insensitive)', type: 'string', example: 'knowledge')]
    final public function index(Request $request): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;

        $visibility = KnowiiCommunityVisibility::tryFrom((string) $request->query('visibility', ''));
        $search = trim((string) $request->query('query', ''));

        $communities = Community::query()
            ->where(static fn ($query) => $query
                ->where('owner_id', $user->id)
                ->orWhereHas('users', static fn ($members) => $members->whereKey($user->id)))
            ->when($visibility !== null, static fn ($query) => $query->where('visibility', $visibility))
            ->when($search !== '', static fn ($query) => $query->whereRaw('name ILIKE ?', ['%'.addcslashes($search, '%_\\').'%']))
            ->orderBy('name')
            ->orderBy('id');

        $page = Pagination::fromRequest($request)->apply($communities);

        return self::success('Communities', $page['metadata'], $page['items']->toResourceCollection());
    }

    /**
     * Check whether a shared (private or public) community can take a name (#1136, ADR 0033): no other shared community
     * has this name, whatever the case, or the address that it gives. The answer never tells which community took it.
     * To check a new name for a community that you own, send its cuid in `community`: its own name stays available.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('name', description: 'Name to check (3 to 64 characters: letters, digits, spaces, dashes, apostrophes, @)', required: true, type: 'string', example: 'Knowledge Builders')]
    #[BodyParameter('community', description: 'cuid of the community that you rename (its owner only)', required: false, type: 'string')]
    final public function isNameAvailable(Request $request): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;

        $available = app(VerifiesCommunityNameAvailability::class)->verify($user, $request->only(['name', 'community']));

        return self::success('Community name availability checked', null, ['available' => $available]);
    }

    /**
     * Create a community that you own. One account owns at most `COMMUNITY_MAX_OWNED` shared communities (private or
     * public; 10 by default, ADR 0077): at the limit a shared one is refused (400 on `visibility`), and a personal one
     * is still created. On some instances everybody with an account can join a new shared community: send
     * `visibility: public` and `join_policy: open` there. Any other value, and a request without `join_policy`, is a 403
     * with `metadata.reason` `not_available`: nothing becomes open unless the request says so.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('name', description: 'Name of the community (3 to 64 characters: letters, digits, spaces, dashes, apostrophes, @)', required: true, type: 'string', example: 'Knowledge Builders')]
    #[BodyParameter('description', description: 'Short description (up to 255 characters)', required: false, type: 'string')]
    #[BodyParameter('visibility', description: 'personal, private or public', required: true, type: 'string', example: 'public')]
    #[BodyParameter('join_policy', description: 'Who can join: invitation (the default) or open. Never for a personal community (400)', required: false, type: 'string', example: 'open')]
    #[OpenApiResponse(403, 'A token without the ability `communities:write`. Or a new shared community of this instance is open to everybody with an account, and the request asks for another one or does not say it: `metadata.reason` is then `not_available`, and nothing is created', type: 'array{message: string, errors?: array{visibility?: list<string>, join_policy?: list<string>}, metadata: array{reason: "not_available"}|null}')]
    final public function store(Request $request): JsonResponse
    {
        Log::info('Processing API request to create a new community.');
        Log::debug('User: ', [$request->user()]);

        // Filter the input to only include the fields that are needed/accepted
        $input = $request->only(['name', 'description', 'visibility', 'join_policy']);
        Log::debug('Input', [$input]);

        $creator = app(CreatesCommunities::class);
        $createdItem = $creator->create($request->user() ?? throw new AuthenticationException, $input);

        return self::created($createdItem->toResource()->withLargeFields(), 'Community created');
    }

    /**
     * Get a community. A member gets it with its description, its moderator rights and its number of members (#1135).
     * A visitor and a signed-in person who is not a member get the public shape (cuid, name, slug, description,
     * visibility, `is_member` false) when the community has at least one public space that is not a chat space (#1485,
     * ADR 0044), with `join_policy`: `open` or `invitation`. When an open community has no free place in its plan, and this person could
     * join it otherwise, the shape has `is_full: true` too (#1910); the key is not there in every other case. During a pause of the joins,
     * it has `joins_paused_until` in its place, with the end; the owner and the admins have this field too, with the shape of a member.
     * Otherwise a visitor gets 404 (like for a community that does not exist) and a signed-in person who is not a member gets 403.
     */
    final public function show(Request $request, Community $community): JsonResponse
    {
        if (! PublicCommunity::isMember($request->user(), $community)) {
            PublicCommunity::ensureExists($community, $request);

            return self::success('Community', null, $community->toResource());
        }

        Gate::authorize('view', $community);

        return self::success('Community', null, $community->loadCount('users')->toResource()->withLargeFields());
    }

    /**
     * Change the name, the description or the visibility of a community (owner only, #1129). The slug stays the same.
     * The visibility changes between private and public only. On an instance with plans, a community can become private when
     * its plan has it: else a 403 with `metadata.reason` `plan_required` (`not_available` for a token without
     * `communities:read`). One that is private stays private on every plan.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('name', description: 'Name of the community', required: false, type: 'string', example: 'Knowii Community')]
    #[BodyParameter('description', description: 'Description of the community (can be empty)', required: false, type: 'string')]
    #[BodyParameter('visibility', description: 'private or public (a personal community stays personal)', required: false, type: 'string', example: 'private')]
    #[BodyParameter('direct_messages_enabled', description: 'false: nobody starts a conversation or sends a direct message; the members still read theirs (#1186). A personal community has no direct messages: 400 on `community`', required: false, type: 'boolean', example: true)]
    #[OpenApiResponse(403, 'Not the owner, or a token without the ability `communities:write`. Or the community would become private, and '.self::NOT_IN_THE_PLAN, type: 'array{message: string, errors?: array{visibility: list<string>}, metadata: array{reason: "plan_required"|"not_available", feature?: "private", plan?: string|null, plan_url?: string}|null}')]
    final public function update(Request $request, Community $community): JsonResponse
    {
        $community = app(UpdatesCommunities::class)->update($request->user() ?? throw new AuthenticationException, $community, $request->only(['name', 'description', 'visibility', 'direct_messages_enabled']));

        return self::success('Community updated', null, $community->loadCount('users')->toResource()->withLargeFields());
    }

    /**
     * Transfer the ownership of the community to one of its members (owner only, #1339, #1910, ADR 0035). The new owner gets
     * an email. The former owner becomes an admin. When the community has a plan whose team has no free place and the new owner is not in
     * the team, the former owner becomes a member instead, and only with `accept_member_role: true`: without it, nothing changes (a 400 on
     * `accept_member_role`). With a free place, the field changes nothing. The owner confirms with their password: after 5 wrong passwords in
     * 15 minutes of the tokens of the account together, each token of the account gets a 429 until the 15 minutes are over
     * (`Retry-After`). A session of the web application ends at its fifth wrong password (401). An owner with two-factor
     * authentication sends `code` too: a code of the authenticator app or a recovery code (a 400 on `code` when it is missing
     * or wrong; after 5 wrong codes in a minute or 10 in an hour for the account on every path, every code waits). Never for
     * a personal community. A new owner who did not confirm their email address, or who already owns the most shared communities that one
     * account can own here, is refused (422, ADR 0077): the answer does not say which of the two. A person who leaves at the same moment is
     * refused too (422). 409 when the community got another owner meanwhile. Returns the community.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('member', description: 'The user cuid of the new owner: a member of the community', required: true, type: 'string', example: 'tz4a98xxat96iws9zmbrgj3a')]
    #[BodyParameter('password', description: 'The password of the current owner', required: true, type: 'string')]
    #[BodyParameter('code', description: 'The code of the authenticator app or a recovery code of the current owner: required with two-factor authentication', required: false, type: 'string', example: '123456')]
    #[BodyParameter('accept_member_role', description: 'true: the current owner agrees to become a member when the team has no free place for them. Default: false', required: false, type: 'boolean', example: false)]
    final public function transferOwnership(Request $request, Community $community): JsonResponse
    {
        app(TransfersCommunityOwnership::class)->transfer($request->user() ?? throw new AuthenticationException, $community, $request->only(['member', 'password', 'code', 'accept_member_role']));

        return self::success('Ownership transferred', null, $community->refresh()->loadCount('users')->toResource()->withLargeFields());
    }

    /**
     * Delete the community, with its spaces, the content of every member and the files, at once and for good: the owner
     * only. The body names the community: `name` must be its name (whatever the case), as the screen asks.
     *
     * Needs the ability `communities:delete`, which is never in the default set of a token: `communities:write` does not
     * delete a community. Answers 204.
     *
     * @throws AuthenticationException
     * @throws ValidationException
     */
    #[BodyParameter('name', description: 'The name of the community that you delete (whatever the case)', required: true, type: 'string', example: 'Knowledge Builders')]
    final public function destroy(Request $request, Community $community): Response
    {
        Log::info('Processing API request to delete a community.');
        Log::debug('User: ', [$request->user()]);

        $deleter = app(DeletesCommunities::class);
        $deleter->deleteWithName($request->user() ?? throw new AuthenticationException, $community, $request->only(['name']));

        return self::deleted();
    }
}
