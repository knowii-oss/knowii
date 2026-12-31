<?php

namespace App\Policies;

use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiEventState;
use App\Models\Event;
use App\Models\RoomSessionRemoval;
use App\Models\User;
use App\Support\CommunityRoles;
use App\Support\Rooms\RoomRights;
use App\Support\SessionChat;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

/**
 * Who can read and change an event of an events space (#1513, ADR 0053). Creating an event is SpacePolicy::contribute:
 * the posting policy of the space decides. SpacePolicy::view stays the one place of the reading rule: this policy never
 * tests the access groups itself.
 *
 * "Host": the member named in `host_id`, while still a member of the community and able to read the space. A host who
 * left keeps `host_id` and loses every right of a host.
 */
class EventPolicy
{
    use HandlesAuthorization;

    /**
     * A draft is for its host, the owner and the admins. A published or cancelled event follows its space.
     */
    final public function view(?User $user, Event $event): bool
    {
        if ($event->isDraft()) {
            return $user !== null && (self::isHost($user, $event) || CommunityRoles::isOwnerOrAdmin($user, $event->community));
        }

        return Gate::forUser($user)->check('view', $event->space);
    }

    /**
     * Edit, publish, back to draft, restore and duplicate: the owner, an admin, or the host
     */
    final public function update(User $user, Event $event): bool
    {
        return CommunityRoles::isOwnerOrAdmin($user, $event->community) || self::isHost($user, $event);
    }

    /**
     * Give the event to another host (ADR 0053 point 5): the owner and the admins, and only for an own event, an event
     * without a host, or an event whose host has a lower rank (#1394). The host is the author of the event for a report and
     * for its delete, so a change of the host follows the rank rule of a delete.
     */
    final public function giveToAnotherHost(User $user, Event $event): bool
    {
        return CommunityRoles::isOwnerOrAdmin($user, $event->community)
            && ($event->host_id === $user->id || CommunityRoles::ranksAbove($user, $event->host_id, $event->community));
    }

    /**
     * The people who change the event, and the moderators of the space (a moderator with the "delete content" right who
     * can read the space): they cancel the events of others that they can see, and do not edit them. A draft is not
     * theirs to see.
     */
    final public function cancel(User $user, Event $event): bool
    {
        return $this->update($user, $event)
            || (Gate::forUser($user)->check('moderate', $event->space) && $this->view($user, $event));
    }

    /**
     * Delete the event: its host, and a moderator of the space who can see the event and ranks above the host, as in the
     * queue of reports (#1394, ModerationCasePolicy). An event without a host is nobody's content: every moderator of the
     * space deletes it. This is the one place of the rule: the removal with a rule (TeamRemovals) asks this policy.
     */
    final public function delete(User $user, Event $event): bool
    {
        return self::isHost($user, $event)
            || (Gate::forUser($user)->check('moderate', $event->space)
                && $this->view($user, $event)
                && CommunityRoles::ranksAbove($user, $event->host_id, $event->community));
    }

    /**
     * The meeting address and the place: never a visitor, never a person who is not a member. With `members`, every
     * member who can see the event; with `going`, the host, the owner, the admins, and the members whose answer to this
     * event is Yes (#1515). "Replay only" and "No" do not pass. The answer counts also when the event is cancelled or
     * over.
     */
    final public function viewLocation(?User $user, Event $event): bool
    {
        if ($user === null || ! $user->belongsToCommunity($event->community) || ! $this->view($user, $event)) {
            return false;
        }

        return $event->location_visibility === KnowiiEventLocationVisibility::Members
            || CommunityRoles::isOwnerOrAdmin($user, $event->community)
            || self::isHost($user, $event)
            || $event->answerOf($user) === KnowiiEventAnswer::Yes;
    }

    /**
     * Be in the live room of the event (#1931, ADR 0092): the readers of the meeting address, while the event is published. A person
     * who was removed from the open session does not come back to it. The one rule of a place in a room: it is asked again
     * for the people who are there each time that an access changes (App\Support\Rooms\RoomPlaces).
     */
    final public function joinRoom(?User $user, Event $event): bool
    {
        return $user !== null
            && $event->has_room
            && $event->state === KnowiiEventState::Published
            && $this->viewLocation($user, $event)
            && ! RoomSessionRemoval::holds($user, $event);
    }

    /**
     * Open the live room, end it for everyone, and act on the people in it (#1931): the people who change the event and can see it.
     * A person who was removed from the open session runs nothing until it ends, also the host and an admin
     */
    final public function runRoom(User $user, Event $event): bool
    {
        return $event->has_room
            && $event->state === KnowiiEventState::Published
            && $this->view($user, $event)
            && $this->update($user, $event)
            && ! RoomSessionRemoval::holds($user, $event);
    }

    /**
     * Turn off the microphone or the shared screen of a person in the room, and remove a person (#1931): the people who run the
     * room, and the moderators of the space who can be in it
     */
    final public function moderateRoom(User $user, Event $event): bool
    {
        return $this->runRoom($user, $event)
            || ($this->joinRoom($user, $event) && Gate::forUser($user)->check('moderate', $event->space));
    }

    /**
     * Remove this person from the session of the room. Whom, says RoomRights::removable, also for the list of the people there
     */
    final public function removeFromRoom(User $user, Event $event, User $person): bool
    {
        return $this->moderateRoom($user, $event) && RoomRights::removable($user, $event, [$person->id]) !== [];
    }

    /**
     * Read the published replay of the event (#1516): a member of the community for whom `view` passes, whatever
     * `location_visibility` says, so that a member who answered Replay only, No or nothing gets the replay of a `going`
     * event too. Never a visitor, never a person who is not a member, also in a public space.
     */
    final public function viewReplay(?User $user, Event $event): bool
    {
        return $user !== null && $user->belongsToCommunity($event->community) && $this->view($user, $event);
    }

    /**
     * Read the chat of the sessions of the event (#1935, ADR 0103): the people who can read its replay, also when there is none. While
     * a session is open, SessionChat::messagesFor says which messages
     */
    final public function readChat(?User $user, Event $event): bool
    {
        return $this->viewReplay($user, $event);
    }

    /**
     * Write in the chat of the open session: the people who may join the room, while it is open. A write also asks who is in the room
     * (SessionChat::assertWrites)
     */
    final public function writeChat(?User $user, Event $event): bool
    {
        return $this->joinRoom($user, $event) && SessionChat::openSessionOf($event) !== null;
    }

    /**
     * Add, publish, take back and remove the replay, and read it before it is published (#1936, ADR 0096): the people who
     * change the event and can see it
     */
    final public function manageReplay(User $user, Event $event): bool
    {
        return $this->view($user, $event) && $this->update($user, $event);
    }

    /**
     * Answer an event, change the answer or clear it (#1515): a member of the community who can see the event, while it
     * is published and not over. The owner, the admins and the moderators answer like members. Never a person who is
     * not a member, also in a public space.
     */
    final public function answer(User $user, Event $event): bool
    {
        return $user->belongsToCommunity($event->community)
            && $this->view($user, $event)
            && $event->state === KnowiiEventState::Published
            && ! $event->isPast();
    }

    /**
     * Comment the event, reply to a comment, and react to its comments (#1516): a member of the community who can see
     * the event, while it is not a draft. The owner, the admins and the moderators comment like members; a published, a
     * cancelled and a past event take comments. Never a person who is not a member, also in a public space. A draft takes
     * none, also from its host, the owner and the admins: a reply or a mention would tell a member who cannot see it.
     */
    final public function comment(User $user, Event $event): bool
    {
        return ! $event->isDraft()
            && $user->belongsToCommunity($event->community)
            && $this->view($user, $event);
    }

    /**
     * Read who answered Yes and Replay only, and how many answered No (#1515): the owner, the admins and the host.
     * Never a moderator, also with the right to delete content: the answers are personal data that moderation does not
     * need. The answers of a draft are read by nobody.
     */
    final public function viewAnswers(User $user, Event $event): bool
    {
        return ! $event->isDraft()
            && (CommunityRoles::isOwnerOrAdmin($user, $event->community) || self::isHost($user, $event));
    }

    /**
     * Whether the user is the host of the event and still holds the rights of a host
     */
    public static function isHost(User $user, Event $event): bool
    {
        return $event->host_id !== null
            && $event->host_id === $user->id
            && $user->belongsToCommunity($event->community)
            && Gate::forUser($user)->check('view', $event->space);
    }
}
