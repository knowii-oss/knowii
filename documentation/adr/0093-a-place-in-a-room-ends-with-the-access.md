# 0093. A place in a room ends with the access

- Status: Accepted (approved on 2026-12-27). Built (#1931)
- Date: 2026-12-27
- Issue: #1412
- Design: [Live rooms, recordings and replays](../design/rooms/design.md), sections 4.1 and 15
- Extends: [0075](0075-live-connections-end-with-the-access.md)

## Context

A place in a room is given once, and the voices go on without asking our server again. The access of a person can end in the middle: a removal, an access group with an end date ([ADR 0088](0088-each-access-keeps-its-reasons-and-one-row-says-who-is-in-a-group.md)), a space that changes, a sign-out. `LiveConnections` is called at each of these places. It is also called for changes that take no right to a room away, for example a block.

## Decision

1. One function ends places: `App\Support\Rooms\RoomPlaces::check(session)`. It takes the people who are there and the ones who were there or got a place in the last 12 minutes, asks `EventPolicy::joinRoom` for each, and removes the ones for whom it is false. The recorder is known by the row of the recording, and only by it.
2. It runs at four moments: after each call of `LiveConnections` (one job for each open session on the queue `broadcasts`, after the commit), after a change of an answer, of the readers, of the host or of the state of the event, when the media server says that something happened in the session, and each minute.
3. `AnswerEvent`, `UpdateEvent` and `SetEventState` send that job themselves. The delete of an event, a space or a community ends the session.
4. The removal is called also for a person who is not in the session: it makes every earlier place of that person in that session worthless.
5. The end of a sign-in (a sign-out, a new password, "Log out other browsers", a deleted account) ends every place of the account, with no question. A new place is given after the earlier ones are taken away: until then the answer is 409, "Try again".
6. A removal that got no answer is tried again after 1, 5 and 15 seconds, then each minute until it is answered. When the media server refuses it for good, the session gets a room under another name, for which nobody holds a place. A place ends with each removal: without an answer about one person, our server asks again some times with short waits, and holds that name itself for the moment. A place ends also when there is still no answer: the others are checked all the same, and a person who is not in the session is gone when their place opens nothing any more. A person who is there is asked for again until there is an answer (#1976). A place that was taken back opens no room: after a removal the check reads the room three times more within a fifth of a second, and a connection that was on its way at that moment goes at once.
7. A place that a program got with an API token ends also when the token is deleted, expires or loses the ability `rooms:join`. The note keeps the token of each place, so a later place of the same account changes nothing about an earlier one.
8. A raised hand goes with the place (#1935). The media server shows it to everybody, as an attribute of the person that only our server writes. A second note in the cache says whose hand is up and since when, because the media server forgets it with each connection. So a person who comes back after a lost connection, or goes on with another device, keeps the place in the line. The time is the one of our server, when the request came, and two hands never have the same one. When the cache was emptied, the note starts again from what the media server shows. The hand goes with "Leave", with each removal of point 1, with the session, and 12 minutes at most after the person was last seen. `check` also makes the media server follow this note: a hand that the team lowered does not come back with an earlier place.

## Consequences

1. A new change of access that follows ADR 0075 reaches the rooms without a line of code for them. A new change of an event that decides who gets in sends the job.
2. A block or a new online status interrupts no conversation, because the right is asked again.
3. A dated access ends in a room at most about a minute after its time, as everywhere.
4. A test walks every caller of `LiveConnections` and every action of point 3 with a person in a room.

## Alternatives considered

1. End every place at each call of `LiveConnections`: a block of a third person would throw people out of a session.
2. Store who is in a room and look there: the list could differ from the truth, and it is a record of who came.
3. Hold the raised hands on the media server only: a person who lost the connection for some seconds would go to the end of the line.
4. Places that end after some minutes and are asked for again: the media server renews them by itself, and each renewal could interrupt the sound.
