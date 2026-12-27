# 0093. A place in a room ends with the access

- Status: Proposed. Not built yet
- Date: 2026-12-27
- Issue: #1412
- Design: [Live rooms, recordings and replays](../design/rooms/design.md), sections 4.1 and 15
- Extends: [0075](0075-live-connections-end-with-the-access.md)

## Context

A place in a room is given once, and the voices go on without asking our server again. The access of a person can end in the middle: a removal, an access group with an end date ([ADR 0088](0088-each-access-keeps-its-reasons-and-one-row-says-who-is-in-a-group.md)), a space that changes, a sign-out. `LiveConnections` is called at each of these places. It is also called for changes that take no right to a room away, for example a block.

## Decision

1. One function ends places: `App\Support\RoomPlaces::check(session)`. It asks the media server who is there, asks `EventPolicy::joinRoom` for each person, and removes the ones for whom it is false.
2. It runs at three moments: after each call of `LiveConnections` (a job of the queue `broadcasts`, after the commit), when the media server says that something happened in the session, and each minute.
3. For the accounts that changed and may not be there, the removal is called also when they are not in the session: it makes every earlier place of that person in that session worthless.
4. The end of a sign-in (a sign-out, a new password, "Log out other browsers", a deleted account) ends every place of the account, with no question.
5. A removal that got no answer is tried again after 1, 5 and 15 seconds, then each minute until it is answered.

## Consequences

1. A new change of access that follows ADR 0075 reaches the rooms without a line of code for them.
2. A block or a new online status interrupts no conversation, because the right is asked again.
3. A dated access ends in a room at most about a minute after its time, as everywhere.
4. A test walks every caller of `LiveConnections` with a person in a room.

## Alternatives considered

1. End every place at each call of `LiveConnections`: a block of a third person would throw people out of a session.
2. Store who is in a room and look there: the list could differ from the truth, and it is a record of who came.
3. Places that end after some minutes and are asked for again: the media server renews them by itself, and each renewal could interrupt the sound.
