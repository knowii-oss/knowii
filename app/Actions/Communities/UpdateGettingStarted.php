<?php

namespace App\Actions\Communities;

use App\Contracts\Communities\UpdatesGettingStarted;
use App\Enums\KnowiiGettingStartedState;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\User;
use App\Support\GettingStarted;
use App\Support\GettingStartedCard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UpdateGettingStarted implements UpdatesGettingStarted
{
    public const string FIELD_STATE = 'state';

    public const string IS_DONE = 'Getting started is done';

    public const string STEPS_LEFT = 'Some steps are not done yet';

    public const string IS_HIDDEN = 'Show the card again first';

    /**
     * The member changes the state of their own card (PATCH, #1398, design 7.5): `hidden` and `open` on a card that is open
     * or hidden, `done` on an open card whose steps are all done.
     *
     * The order of the refusals: a person who is not a member (403); a member without a card (404); another value (400); a
     * card that is done (422); `done` on a hidden card, or on a card with a step to do (409).
     *
     * @throws AuthorizationException
     * @throws BusinessException
     * @throws ConflictException
     * @throws ModelNotFoundException<CommunityMember>
     * @throws ValidationException
     */
    final public function update(User $user, Community $community, array $input): GettingStartedCard
    {
        Gate::forUser($user)->authorize('view', $community);
        if (GettingStarted::stateOf($user, $community) === null) {
            self::noCard();
        }

        Validator::make($input, [self::FIELD_STATE => ['required', 'string', Rule::enum(KnowiiGettingStartedState::class)]])->validate();
        $value = $input[self::FIELD_STATE] ?? null;
        $wanted = KnowiiGettingStartedState::from(is_string($value) ? $value : '');

        $card = DB::transaction(static function () use ($user, $community, $wanted): GettingStartedCard {
            // The membership as it is stored now, locked until the commit: a page load that finishes the card waits, or came first
            CommunityMember::query()->where('community_id', $community->id)->where('user_id', $user->id)->lockForUpdate()->first(['id']);
            $card = GettingStarted::of($user, $community) ?? self::noCard();

            if ($card->state === KnowiiGettingStartedState::Done) {
                throw new BusinessException(self::IS_DONE);
            }
            if ($wanted === KnowiiGettingStartedState::Done) {
                if ($card->state === KnowiiGettingStartedState::Hidden) {
                    throw new ConflictException(self::IS_HIDDEN);
                }
                if (! $card->allDone()) {
                    throw new ConflictException(self::STEPS_LEFT);
                }
            }
            self::write($user, $community, $card->state, $wanted);

            return $card->withState($wanted);
        });

        Log::info('Getting started card changed', ['community' => $community->cuid, 'member' => $user->cuid, 'state' => $wanted->value]);

        return $card;
    }

    /**
     * Only an open card shows on the community home and on the dashboard. When its steps are all done, one update that asks
     * for the state `open` stores `done`. So two pages that load at the same moment store it once and both show the finished
     * card, and a card that the member hid meanwhile stays hidden and does not show.
     */
    final public function showOnPage(User $user, Community $community): ?GettingStartedCard
    {
        $card = GettingStarted::openIn($user, $community);
        if ($card === null || ! $card->allDone()) {
            return $card;
        }

        $finished = self::write($user, $community, KnowiiGettingStartedState::Open, KnowiiGettingStartedState::Done);
        if (! $finished && GettingStarted::stateOf($user, $community) !== KnowiiGettingStartedState::Done) {
            return null;
        }

        return $card->withState(KnowiiGettingStartedState::Done);
    }

    /**
     * One update, only while the card is in the state `$from`. The date of the last change of the membership stays: it is
     * about the role.
     */
    private static function write(User $user, Community $community, KnowiiGettingStartedState $from, KnowiiGettingStartedState $to): bool
    {
        return CommunityMember::query()
            ->where('community_id', $community->id)
            ->where('user_id', $user->id)
            ->where('getting_started', $from)
            ->toBase()
            ->update(['getting_started' => $to->value]) === 1;
    }

    private static function noCard(): never
    {
        throw (new ModelNotFoundException)->setModel(CommunityMember::class);
    }
}
