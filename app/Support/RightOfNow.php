<?php

namespace App\Support;

use App\Models\Community;
use App\Models\Event;
use App\Models\Space;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;

/**
 * The right of a person in a community, asked on the community of now.
 *
 * An act of the people who run a community, or a part of it, asks the policy two times. First before it reads its input: a person without
 * the right gets one answer, whatever they send. Then here, as the first statement of the transaction that writes. Each change of a right
 * that a person makes takes the lock of `lock()`: another owner or role, the rights of the moderators, the groups of a member and the readers
 * of a space. So it comes before the act or after it, and the answer of the policy is true until the commit.
 *
 * `tests/Unit/RightOfNowTest.php` finds an act that does not ask again. An action that has the lock of a plan (`PlanGate::lockToChange`)
 * asks the policy about the community of that gate.
 */
final class RightOfNow
{
    /**
     * The community of now, locked until the end of the transaction. An action that changes the community changes this one
     *
     * @param  bool  $isAlone  The act also needs that nobody adds a row to the community meanwhile: `for update`
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException<Community>
     */
    public static function lock(User $user, string $ability, Community $community, bool $isAlone = false): Community
    {
        $now = Community::query()->whereKey($community->id)->lock($isAlone ? 'for update' : 'for no key update')->firstOrFail();
        Gate::forUser(self::person($user))->authorize($ability, $now);

        return $now;
    }

    /**
     * The community of now for an act that changes no right: it waits for a change of a right, and a change of a right waits for it. Two such
     * acts do not wait for each other. An action that also needs a stronger lock of this row takes that one first
     *
     * @throws ModelNotFoundException<Community>
     */
    public static function hold(Community $community): Community
    {
        return self::held($community->id);
    }

    private static function held(int $id): Community
    {
        return Community::query()->whereKey($id)->lock('for share')->firstOrFail();
    }

    /**
     * An act in one space, with the lock of `hold()`. The space of now is read after the lock
     *
     * @param  string  ...$abilities  Each of them is needed. `manageSpaces` is a right on the community, the others are on the space
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException<Community>|ModelNotFoundException<Space>
     */
    public static function lockSpace(User $user, Space $space, string ...$abilities): Space
    {
        $community = self::held($space->community_id);
        $now = Space::query()->whereKey($space->id)->firstOrFail()->setRelation('community', $community);
        $gate = Gate::forUser(self::person($user));
        foreach ($abilities as $ability) {
            $gate->authorize($ability, $ability === 'manageSpaces' ? $community : $now);
        }

        return $now;
    }

    /**
     * An act on an event, with the lock of `hold()`: the host and the state of now count too. The row of the event is locked here
     *
     * @return Event With its community and its space of now
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException<Community>|ModelNotFoundException<Event>
     */
    public static function lockEvent(User $user, Event $event, string $ability): Event
    {
        $community = self::held($event->community_id);
        $now = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail()->setRelation('community', $community);
        $now->setRelation('space', $now->space()->firstOrFail()->setRelation('community', $community));
        Gate::forUser(self::person($user))->authorize($ability, $now);

        return $now;
    }

    /**
     * The person without the communities and the groups that the request read before the lock
     */
    public static function person(User $user): User
    {
        return $user->withoutRelations();
    }
}
