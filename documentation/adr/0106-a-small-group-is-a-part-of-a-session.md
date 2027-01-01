# 0106. A small group is a part of a session, and has a room of its own

- Status: Accepted
- Date: 2027-01-01
- Issue: #2047
- Extends: [ADR 0092](0092-a-live-room-is-the-place-of-an-event.md), [ADR 0093](0093-a-place-in-a-room-ends-with-the-access.md), point 3 of [ADR 0103](0103-the-chat-of-a-session-belongs-to-the-event.md)
- Design: [Live rooms, recordings and replays](../design/rooms/design.md), section 18

## Context

In a session of 20 people, 3 speak. The host wants to send the people into small groups for some minutes, and have them all back.

The media server that we run cannot move a person from one room to another: only the paid cloud of its maker can. Its rooms know nothing of each other. Every rule about access, recordings and the chat was made for one room in a session.

## Decision

1. **A small group is a part of a session.** It has a room of its own on the media server, and no event, session, booking, setting or container of its own. A **round** is the time in which the groups of a session are open. A session has one open round at most.
2. **Every rule of the session looks at all its rooms**: who is there, who runs it, when it is empty, how many people it has, who is removed. A person in a group is in the session.
3. **Going is a press of the person. Coming back is by itself**, at the end that the page knows from the start, with the microphone off.
4. **A page opens the new connection before it closes the old one.** It sends into one room at a time. Our server counts a person one time, and after 10 seconds in two rooms takes them out of the older one.
5. **The recorder is in the room of the session only.** The recording stops when the groups open, and starts again by itself when everybody is back. The answers of the people stay.
6. **The chat stays the chat of the session.** People in a group write in it, and read above the field that everybody in the session reads it.
7. **Who is in which group is a state of the open session.** Its rows are deleted when the session ends. A member reads their own group, and the team reads all of them. A person outside of the session does not learn that a round is open.
8. **The split keeps two people apart of whom one blocked the other, when it can, and tells nobody.** The host can say which two people stay together, and this wish decides.

## Consequences

1. `RoomPlaces`, `RoomSessions`, the check of the places and `rooms:settle` work with the rooms of a session, and no more with its one room.
2. A list of who is in a session asks the media server up to 11 times. Our server keeps it for 1 second.
3. For a moment of the change, a person has two connections. The media server carries both for about the time of a connection.
4. The film of a session with groups has more than one part. It already can (design 7.3, point 4).
5. Without a round, every answer of the API is the same as before. A page of an earlier version stays in the session.

## Alternatives considered

1. **One room, and each page takes the voices of its group only.** Nobody changes a room, and it is fast. But then a page decides whom it hears, and the rule is that no right is in the browser.
2. **A session or an event for each group**: bookings, reminders, replays and rights of their own, for 10 minutes.
3. **The old connection closes first**: simpler, with one connection. But a person is nowhere for the time of a connection, and a person whose connection fails is out of the session.
4. **Everybody goes by themselves after a countdown**: a person who is away from the screen would be in a small group with the microphone on.
5. **The host presses "Record again" after the groups**: a host who is alone forgets it.
6. **Who is where only in the cache**: a restart in the middle of a round would leave people without a group. The rows are deleted with the same care instead.
