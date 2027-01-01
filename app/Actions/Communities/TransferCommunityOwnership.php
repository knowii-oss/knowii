<?php

namespace App\Actions\Communities;

use App\Actions\CommunityMembers\FindsCommunityMembers;
use App\Constants;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Enums\KnowiiCommunityMemberRole;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Mail\CommunityOwnershipTransferred;
use App\Mail\OwnershipAnswered;
use App\Mail\OwnershipAsked;
use App\Mail\OwnershipQuestionSent;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\OwnershipOffer;
use App\Models\User;
use App\Support\EntitlementReads;
use App\Support\JoinGrants;
use App\Support\LegalPages;
use App\Support\LiveConnections;
use App\Support\NewMemberGrants;
use App\Support\NotificationEvents;
use App\Support\OwnedCommunities;
use App\Support\OwnershipOffers;
use App\Support\PasswordTries;
use App\Support\PlanGate;
use App\Support\SecondFactorTries;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The owner gives the community to one of its members (#1339, #1910, ADR 0035): the owner asks, and the member says yes. Nothing changes
 * before the yes, and a community always has one owner. Each act takes the lock of the community first, so of two acts at the same moment
 * the second one finds what the first one left.
 */
class TransferCommunityOwnership implements TransfersCommunityOwnership
{
    use FindsCommunityMembers;

    /**
     * The transaction runs again after a deadlock or a serialization failure, up to this number of times in all, as the
     * deletion of an account does
     */
    public const int ATTEMPTS = 3;

    public const string OWNS_IT = 'You own this community already. Choose another member';

    public const string NOT_A_MEMBER = 'This person is not a member of the community any more. Choose another new owner';

    /**
     * The member did not confirm their email address, or owns the most communities that one account can own (ADR 0077). Only the person
     * reads which one: both are facts about their account
     */
    public const string CANNOT_OWN = 'This member cannot own a community at the moment. Choose another new owner';

    public const string BECOMES_A_MEMBER = 'The team has no free place, so you would become a member. Send `accept_member_role: true` when you agree.';

    public const string OTHER_OWNER = 'This community has another owner now. Nothing was changed';

    public const string ASKED_ALREADY = 'You asked a member already. Take that question back first';

    /**
     * The question was answered, was taken back or ended, or it was never for this person: the same words for each
     */
    public const string OVER = 'This question is over';

    private const int DAY_SECONDS = 86400;

    /**
     * The owner asks a member who can own one more community. The owner confirms with their password, and with the code of two-factor
     * authentication when it is on: after the yes, they cannot undo the change by themselves.
     *
     * After the yes, the owner becomes an admin when the team of the plan has a place for them (PlanGate::keepsTeamPlace()), else a member.
     * The second one only with `accept_member_role`: the owner read it before. When the team has no place now, the question needs this field.
     *
     * @throws AuthenticationException When the session made too many wrong tries of the password: it is ended
     * @throws AuthorizationException
     * @throws BusinessException
     * @throws ConflictException When a question is open, or the community got another owner meanwhile
     * @throws ThrottleRequestsException When the API tokens of the account made too many wrong tries of the password
     * @throws ValidationException Also when the account of the owner changed since the request read it
     */
    final public function ask(User $user, Community $community, array $input): OwnershipOffer
    {
        Gate::forUser($user)->authorize('transferOwnership', $community);

        /** @var array{member: string, password: string, code?: string|null, accept_member_role?: bool|int|string} $validated */
        $validated = Validator::make($input, [
            'member' => ['required', 'string'],
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:64'],
            'accept_member_role' => ['sometimes', 'boolean'],
        ])->validate();
        $acceptsMemberRole = filter_var($validated['accept_member_role'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // The password is checked with the tries of what signed the request in (App\Support\PasswordTries): a wrong one
        // counts. An account without a password (created by a sign-in provider) sets one first: Forgot your password?
        $storedPassword = $user->password;
        if (! PasswordTries::check($user, static fn (): bool => $storedPassword !== null && Hash::check($validated['password'], $storedPassword))) {
            throw ValidationException::withMessages(['password' => [__('auth.password')]]);
        }

        // Every other rule comes before the second factor, so a question that is refused uses no code and counts no try
        [$member, $role] = $this->findMember($community, $validated['member']);
        if ($role === null) {
            throw new BusinessException(self::OWNS_IT);
        }
        // An account needs a confirmed address to make a community, and to do anything as its owner. A new owner takes a place among the
        // shared communities that one account owns (ADR 0077). The yes asks both again
        if (! $member->hasVerifiedEmail() || OwnedCommunities::reached($member)) {
            throw new BusinessException(self::CANNOT_OWN);
        }
        if (OwnershipOffers::open($community) !== null) {
            throw new ConflictException(self::ASKED_ALREADY);
        }
        // Nobody loses a role of the team without knowing it
        if (! $acceptsMemberRole && ! PlanGate::keepsTeamPlaceNow($community, $role)) {
            throw ValidationException::withMessages(['accept_member_role' => [self::BECOMES_A_MEMBER]]);
        }
        // Each question sends an email to somebody who did not ask for it
        $places = 'ownership-questions:'.$user->id;
        if (RateLimiter::tooManyAttempts($places, Constants::OWNERSHIP_QUESTIONS_PER_DAY)) {
            // With a name of its own: this refusal is not about the member
            $words = 'You asked '.Constants::OWNERSHIP_QUESTIONS_PER_DAY.' times today. You can ask again tomorrow.';
            throw new BusinessException($words, 0, null, ['questions' => [$words]]);
        }

        // Two-factor authentication is never skipped, as for the deletion of the account: the wrong codes count per account
        // with every other place that checks a code
        $code = $input['code'] ?? null;
        SecondFactorTries::validate($user, is_string($code) ? $code : null);

        [$offer, $emails] = DB::transaction(static function () use ($community, $user, $member, $acceptsMemberRole): array {
            $locked = PlanGate::lockToChange($community)->community;
            if ($locked->owner_id !== $user->id) {
                throw new ConflictException(self::OTHER_OWNER);
            }
            // The password was the one of the account that the request read. A new password ends the questions of the account
            // (OwnershipOffers::endOf()), so of the two the second one finds what the first one left (ADR 0059)
            if (self::lockOwner($locked)?->sessionVersion() !== $user->sessionVersion()) {
                throw ValidationException::withMessages(['password' => [__('auth.password')]]);
            }
            if (OwnershipOffers::open($locked) !== null) {
                throw new ConflictException(self::ASKED_ALREADY);
            }
            // With the row locked: a removal at the same moment comes before, or takes the question with it (Community::removeUser())
            if (self::lockMembership($locked, $member) === null) {
                throw new BusinessException(self::NOT_A_MEMBER);
            }
            // One row for a community: the one of a question that ended goes, with its message
            OwnershipOffers::forget($locked);
            $now = CarbonImmutable::now()->startOfSecond();

            $offer = OwnershipOffer::query()->create([
                'community_id' => $locked->id,
                'owner_id' => $user->id,
                'user_id' => $member->id,
                'accept_member_role' => $acceptsMemberRole,
                'created_at' => $now,
                // Each text says the minute of the end
                'ends_at' => $now->addDays(Constants::OWNERSHIP_QUESTION_DAYS)->ceilMinute(),
            ])->setRelation('owner', $user)->setRelation('member', $member);

            // The delivery row of each email is stored with its change. The owner comes first: a queue that refuses one does not lose theirs
            return [$offer, [(new OwnershipQuestionSent($user, $offer, $member))->recordDelivery($user), (new OwnershipAsked($member, $offer))->recordDelivery($member)]];
        }, self::ATTEMPTS);

        RateLimiter::hit($places, self::DAY_SECONDS);
        foreach ($emails as $email) {
            Mail::queue($email);
        }
        OwnershipOffers::changed($offer, $community);
        Log::info('A member is asked to own the community', ['community' => $community->cuid, 'by' => $user->cuid, 'member' => $member->cuid]);

        return $offer;
    }

    /**
     * The member says yes: the community has a new owner, in one transaction. The new owner leaves the member table (the owner is not a row of
     * it), and the owner before gets a row. Each attempt of the transaction reads the question, both people and the free places of the team
     * again under its locks. When a rule says no, nothing changes and the question stays open.
     *
     * @throws AuthorizationException
     * @throws BusinessException
     * @throws ConflictException When the question is over
     * @throws ValidationException
     */
    final public function accept(User $user, Community $community, array $input): Community
    {
        Gate::forUser($user)->authorize('answerOwnershipOffer', $community);
        $question = self::questionOf($input);

        [$transferred, $former, $formerRole, $toOwner, $toFormer, $offer, $line] = DB::transaction(static function () use ($user, $community, $question): array {
            // The community before the memberships; `for no key update`, as the change of its owner takes it. Each attempt
            // changes the row that it read under the lock: a model that an undone attempt changed would hide its change
            $gate = PlanGate::lockToChange($community);
            $locked = $gate->community;
            // Then the rows of both accounts, always in the order of their numbers. A create locks the one of the person too (ADR 0077): a
            // create or another yes of the same account at the same moment counts one after the other. A new password locks the one of
            // the owner, and ends the question: it is read after this lock
            $people = User::query()->whereKey([$locked->owner_id, $user->id])->orderBy('id')->lockForUpdate()->get();
            $offer = OwnershipOffers::open($locked);
            // The role again, with the row locked: a change of the role or a removal at the same moment comes before or after
            $role = $offer?->cuid === $question && $offer->user_id === $user->id ? self::lockMembership($locked, $user) : null;
            if ($offer === null || $role === null) {
                throw new ConflictException(self::OVER);
            }
            $person = $people->findOrFail($user->id);
            // The places of the team of now: another person can have taken the last one, or left one, since the question
            $keepsPlace = $gate->keepsTeamPlace($role);
            $refusal = OwnershipOffers::refusal($offer, $person, $keepsPlace);
            if ($refusal !== null) {
                throw new BusinessException($refusal);
            }

            $former = $people->findOrFail($locked->owner_id);
            $formerRole = $keepsPlace ? KnowiiCommunityMemberRole::Admin : KnowiiCommunityMemberRole::Member;
            // The agreement is the one of the owner of now: the new owner accepts it with the yes, as at the create of a community
            $acceptsDpa = LegalPages::exists('dpa');
            // Each of the two people keeps the date of their first join: an owner has no row, and an owner who made the community was there first
            $joined = CommunityMember::query()->where('community_id', $locked->id)->where('user_id', $user->id)->sole()->created_at;
            $formerJoined = $locked->owner_joined_at ?? $locked->created_at;
            $locked->users()->detach($user);
            $locked->forceFill(['owner_joined_at' => $joined])->update([
                'owner_id' => $user->id,
                'dpa_accepted_at' => $acceptsDpa ? now() : null,
                'dpa_version' => $acceptsDpa ? LegalPages::updated('dpa') : null,
            ]);
            $locked->users()->attach($former, ['role' => $formerRole]);
            CommunityMember::query()->where('community_id', $locked->id)->where('user_id', $former->id)->toBase()->update(['created_at' => $formerJoined]);
            // An admin reads every space. A member reads what every new member reads: the owner had no access group (ADR 0083)
            if ($formerRole === KnowiiCommunityMemberRole::Member) {
                JoinGrants::apply($locked, $former, NewMemberGrants::lockDefaults($locked), [], isNew: true);
            }
            $line = OwnershipOffers::answeredYes($offer, $person);

            return [
                $locked, $former, $formerRole,
                (new CommunityOwnershipTransferred($person, $locked, $former, $formerRole))->recordDelivery($person),
                (new OwnershipAnswered($former, $locked, $person, $formerRole))->recordDelivery($former),
                $offer,
                $line,
            ];
        }, self::ATTEMPTS);
        // The model of the caller tells the new owner, and the role of this request is the one of now
        $community->setRawAttributes($transferred->getAttributes(), true);
        $user->unsetRelation('communities')->unsetRelation('ownedCommunities')->unsetRelation('accessGroups');

        Mail::queue($toOwner);
        Mail::queue($toFormer);

        Log::info('Community ownership transferred', ['community' => $community->cuid, 'from' => $former->cuid, 'to' => $user->cuid, 'former_owner_role' => $formerRole->value]);
        CommunityMembersChanged::dispatch($community->cuid);
        OwnershipOffers::changed($offer, $community);
        NotificationEvents::changed([$line]);
        // An admin reads every space, as the owner. A member does not: their live connections end (ADR 0075)
        if ($formerRole === KnowiiCommunityMemberRole::Member) {
            LiveConnections::endFor($former);
            // The groups that the rules of the community give, at once, as after a join (ADR 0047)
            EntitlementReads::afterJoin($former, $community);
        }

        return $community;
    }

    /**
     * The owner takes the question back, or the member says no. The owner gets an email about a no. Nothing else changes.
     *
     * @throws AuthorizationException
     * @throws ConflictException When the question is over
     * @throws ValidationException
     */
    final public function end(User $user, Community $community, array $input): void
    {
        Gate::forUser($user)->authorize('answerOwnershipOffer', $community);
        $question = self::questionOf($input);

        [$offer, $no] = DB::transaction(static function () use ($user, $community, $question): array {
            $locked = PlanGate::lockToChange($community)->community;
            self::lockOwner($locked);
            $offer = OwnershipOffers::for($user, $locked);
            if ($offer?->cuid !== $question) {
                throw new ConflictException(self::OVER);
            }
            if ($offer->user_id !== $user->id) {
                $offer->delete();

                return [$offer, null];
            }
            // The settings of the owner say it, also when they open them later
            $offer->update(['ends_at' => now(), 'said_no' => true]);

            return [$offer, (new OwnershipAnswered($offer->owner, $community, $user, null))->recordDelivery($offer->owner)];
        }, self::ATTEMPTS);

        $isNo = $no !== null;
        if ($isNo) {
            Mail::queue($no);
        }
        OwnershipOffers::changed($offer, $community);
        Log::info($isNo ? 'A member does not want to own the community' : 'The owner took back the question to a member', ['community' => $community->cuid, 'by' => $user->cuid]);
    }

    /**
     * The question that the person read: an answer from an old page is never for a newer question
     *
     * @param  array<mixed>  $input
     */
    private static function questionOf(array $input): string
    {
        /** @var array{offer: string} $validated */
        $validated = Validator::make($input, ['offer' => ['required', 'string']])->validate();

        return $validated['offer'];
    }

    /**
     * The row of the owner after the one of the community and before the question, as a new password takes the last two
     */
    private static function lockOwner(Community $community): ?User
    {
        return User::query()->whereKey($community->owner_id)->sharedLock()->first();
    }

    private static function lockMembership(Community $community, User $member): ?KnowiiCommunityMemberRole
    {
        return CommunityMember::query()->where('community_id', $community->id)->where('user_id', $member->id)->lockForUpdate()->first()?->role;
    }
}
