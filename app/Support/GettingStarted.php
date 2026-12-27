<?php

namespace App\Support;

use App\Enums\KnowiiFeature;
use App\Enums\KnowiiGettingStartedState;
use App\Enums\KnowiiProgramState;
use App\Enums\KnowiiSpaceType;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\Post;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\Space;
use App\Models\SpaceVisit;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Reads the "Getting started" card of a member (#1398, ADR 0083, design 3.14 to 3.16). Only the state is stored, on the
 * membership (`community_members.getting_started`). The steps are read from the data that exists, as it is now, with a
 * number of queries that does not depend on the number of spaces. This class writes nothing: UpdateGettingStarted does.
 *
 * @phpstan-import-type Step from GettingStartedCard
 * @phpstan-import-type LandingStep from GettingStartedCard
 */
final class GettingStarted
{
    public const string STEP_PROFILE = 'profile';

    public const string STEP_LANDING_SPACE = 'landing_space';

    public const string STEP_PROGRAM = 'program';

    public const string STEP_FIRST_POST = 'first_post';

    /**
     * The types of a space where a member writes a post or a message
     */
    private const array FIRST_POST_TYPES = [KnowiiSpaceType::Discussion, KnowiiSpaceType::Chat];

    /**
     * The stored state of the card, or null: no membership (a person outside, the owner), or a membership without a card
     */
    public static function stateOf(User $member, Community $community): ?KnowiiGettingStartedState
    {
        return CommunityMember::query()->where('community_id', $community->id)->where('user_id', $member->id)->first()?->getting_started;
    }

    /**
     * The card of the member in the community with its steps, in any state, or null without a card
     */
    public static function of(User $member, Community $community): ?GettingStartedCard
    {
        $state = self::stateOf($member, $community);

        return $state === null ? null : new GettingStartedCard($state, self::steps($member, $community));
    }

    /**
     * The card of the member in the community when it is open, else null: the steps of another card are not read
     */
    public static function openIn(User $member, Community $community): ?GettingStartedCard
    {
        return self::stateOf($member, $community) === KnowiiGettingStartedState::Open
            ? new GettingStartedCard(KnowiiGettingStartedState::Open, self::steps($member, $community))
            : null;
    }

    /**
     * The card of the member in the community when they hid it, else null: the page "About" shows it again
     */
    public static function hiddenIn(User $member, Community $community): ?GettingStartedCard
    {
        return self::stateOf($member, $community) === KnowiiGettingStartedState::Hidden
            ? new GettingStartedCard(KnowiiGettingStartedState::Hidden, self::steps($member, $community))
            : null;
    }

    /**
     * The open cards of the account, the newest join first, each with its community. Only the first one holds its steps:
     * the queries of the steps run once, whatever the number of cards.
     *
     * @return list<GettingStartedCard>
     */
    public static function openOf(User $member): array
    {
        $cards = [];
        foreach (self::openMemberships($member)->with('community')->get() as $membership) {
            $steps = $cards === [] ? self::steps($member, $membership->community) : null;
            $cards[] = new GettingStartedCard(KnowiiGettingStartedState::Open, $steps, $membership->community);
        }

        return $cards;
    }

    /**
     * The community of the newest membership whose card is open: the card of the dashboard
     */
    public static function newestOpenCommunity(User $member): ?Community
    {
        return self::openMemberships($member)->with('community')->first()?->community;
    }

    /**
     * @return Builder<CommunityMember>
     */
    private static function openMemberships(User $member): Builder
    {
        return CommunityMember::query()
            ->where('user_id', $member->id)
            ->where('getting_started', KnowiiGettingStartedState::Open)
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * The steps, in the order of the card. The step of the landing space is there only when the community has one that the
     * member reads now, and the step of the programs only when a published one is marked "Start here" (#1864).
     *
     * @return list<Step>
     */
    private static function steps(User $member, Community $community): array
    {
        $steps = [['key' => self::STEP_PROFILE, 'done' => self::completedProfile($member)]];

        $landing = Landing::landingSpaceOf($member, $community);
        $firstPost = null;
        if ($landing !== null) {
            $canContribute = $member->can('contribute', $landing);
            $firstPost = $canContribute && in_array($landing->type, self::FIRST_POST_TYPES, true) ? $landing : null;
            $steps[] = [
                'key' => self::STEP_LANDING_SPACE,
                'done' => SpaceVisit::query()->where('user_id', $member->id)->where('space_id', $landing->id)->exists(),
                'space' => self::spaceDetails($landing, $canContribute),
            ];
        }

        $program = self::programStep($member, $community);
        if ($program !== null) {
            $steps[] = $program;
        }

        $firstPost ??= self::firstPostSpace($member, $community);
        $steps[] = [
            'key' => self::STEP_FIRST_POST,
            'done' => self::wroteIn($member, $community),
            ...($firstPost === null ? [] : ['space' => self::spaceDetails($firstPost, true)]),
        ];

        return $steps;
    }

    /**
     * @return LandingStep
     */
    private static function spaceDetails(Space $space, bool $canContribute): array
    {
        return ['cuid' => $space->cuid, 'name' => $space->name, 'slug' => $space->slug, 'type' => $space->type->value, 'can_contribute' => $canContribute];
    }

    /**
     * Where the member writes a first post or message when the landing space does not take it: the first space in the order
     * of the navigation that is a discussion or a chat space, that they read, and that takes what they write. Null when there
     * is none. The number of queries does not depend on the number of spaces.
     */
    private static function firstPostSpace(User $member, Community $community): ?Space
    {
        $spaces = Space::query()->select('spaces.*')->join('space_groups', 'space_groups.id', '=', 'spaces.space_group_id')
            ->where('spaces.community_id', $community->id)->whereIn('spaces.type', self::FIRST_POST_TYPES)
            ->orderBy('space_groups.position')->orderBy('space_groups.id')->orderBy('spaces.position')->orderBy('spaces.id')
            ->get()
            // The rules of the space read its community: the one that is already here, so one query less
            ->each(static fn (Space $space): Space => $space->setRelation('community', $community));

        // For the spaces that the member reads, the policy differs only by who posts there: one question for each of the two
        return ReadableSpaces::among($member, $spaces)
            ->unique(static fn (Space $space): string => $space->posting_policy->value)
            ->first(static fn (Space $space): bool => $member->can('contribute', $space));
    }

    /**
     * Start a program. The step is there while one is marked "Start here" whose door lets the member in (#1867), and it is done when the member started any program of
     * the community: they chose. It names the program when one is marked, unless the member started another one instead, and
     * says how many are marked; with a token, only with `programs:read`, as every answer about the programs. One query, and
     * no step on an instance without programs (#1908)
     *
     * @return Step|null
     */
    private static function programStep(User $member, Community $community): ?array
    {
        if (! Features::exists(KnowiiFeature::Programs) || ! Gate::forUser($member)->allows('viewAny', [Program::class, $community])) {
            return null;
        }
        $started = ProgramEnrolment::query()->where('user_id', $member->id)->where('community_id', $community->id);
        $programs = Program::query()->where('community_id', $community->id)->where('state', KnowiiProgramState::Published)->whereNotNull('start_here_for')->letsIn($member)
            ->orderBy('position')->orderBy('id')
            ->select(['id', 'title', 'slug', 'cuid'])
            ->selectSub($started->clone()->selectRaw('count(*) > 0'), 'started_any')
            ->selectSub($started->clone()->whereColumn('program_id', 'programs.id')->selectRaw('count(*) > 0'), 'started_it')
            ->get();
        if ($programs->isEmpty()) {
            return null;
        }

        $first = $programs->firstOrFail();
        $isDone = $first->getAttribute('started_any') === true;
        $step = ['key' => self::STEP_PROGRAM, 'done' => $isDone];
        if (! InvitationGrants::tokenAllows($member, 'programs:read')) {
            return $step;
        }

        $step['programs'] = $programs->count();
        $startedAnother = $isDone && $first->getAttribute('started_it') !== true;

        return $programs->count() > 1 || $startedAnother ? $step : [...$step, 'program' => ['cuid' => $first->cuid, 'title' => $first->title, 'slug' => $first->slug]];
    }

    /**
     * A picture, or a headline that is not blank. Both belong to the account. The picture comes from the account of the
     * request, which is already read
     */
    private static function completedProfile(User $member): bool
    {
        if ($member->avatar_url !== null) {
            return true;
        }

        $headline = $member->profile()->first(['headline'])?->headline;

        return $headline !== null && Str::trim($headline) !== '';
    }

    /**
     * Whether a post, a comment or a chat message of the community (a direct message too) names the member as its author.
     * A deleted post or comment names nobody. A deleted chat message keeps its author, so it counts (design 3.15.4). The
     * notice of a leave is no message. One query asks for the three.
     */
    private static function wroteIn(User $member, Community $community): bool
    {
        $own = ['author_id' => $member->id, 'community_id' => $community->id];

        return User::query()->whereKey($member->id)->where(static fn (Builder $written): Builder => $written
            ->whereExists(Post::query()->where($own))
            ->orWhereExists(Comment::query()->where($own))
            ->orWhereExists(ChatMessage::query()->where($own)->whereNull('notice')))->exists();
    }
}
