# 0092. A live room is the place of an event, and the platform decides who is in it

- Status: Accepted (approved on 2026-12-27). Built by the API: points 1 to 8 (#1930, #1931, #1932). Not built yet: the page
- Date: 2026-12-27
- Issue: #1412
- Design: [Live rooms, recordings and replays](../design/rooms/design.md), sections 1, 4, 5, 10 and 11

## Context

A community meets live. An event has the date, the host, the audience, the reminders and the replay already ([ADR 0053](0053-events-a-space-type-with-its-own-table.md)), and it points at a meeting address elsewhere. The voices and the pictures need a media server, which PHP cannot be. Many instances want no rooms at all.

## Decision

1. A room is the place of an event: `events.has_room`, never together with a meeting address. One run of it is a row of `room_sessions`, and an event has one open session at most. There is no table of rooms, and a room of a space is not in the first version.
2. The media server is LiveKit, in an optional container of a Compose project of its own, so an update of the application never touches it. It is behind the contract `App\Contracts\Rooms\MediaServer`, with a client of our own over HTTP and JSON. No Redis.
3. **The platform decides, the media server carries.** `EventPolicy::joinRoom` says who can be there and `EventPolicy::runRoom` (`view` and `update`) who can run it. A person who was removed from the open session does neither until it ends, whoever they are. Our server gives a signed place of 2 minutes for one session, one person and one device. The media server takes it for one minute more, for the clock of another server, so it counts as a person for 3 minutes at most. It holds a cuid and no name, and no right to act on others. Only our server makes a room, and a room that is made again gets a new name.
4. To mute, to remove and to record are routes of our API, with their policy. Nobody can turn the microphone of another person on.
5. **A webhook says "look again" and nothing else.** Our server then asks the media server and settles its rows. `rooms:settle` does the same each minute.
6. Who is in a room is on the media server only, while the session runs. It is stored nowhere. A note that a place was given is in the cache for 12 minutes. A raised hand is on the media server too, with its person, and everybody in the room sees it ([ADR 0093](0093-a-place-in-a-room-ends-with-the-access.md), point 8).
7. A feature that needs a service exists only when the service is configured: without `ROOMS_URL`, `Features::exists` says no, and there is no route, header, script or button.
8. An event with a room keeps a slot, with 10 minutes before and after. The instance says how many sessions run at the same time, how long a slot is and how many a community can book. A publication above it is refused, with the next free times. A late session closes for the next slot. The size of an event is at most the size of the room. A member who said Yes is never refused at the door: the room of an event for the members who said Yes is as large as their answers and the people without a Yes who are in it, up to 100. Our server counts the people, because the media server never changes the size of a room.

## Consequences

1. The link of an event is the link of its room, its replay and its text, for ever.
2. A message of the media server that is late, repeated or lost changes no result.
3. An update of the media server interrupts the sessions for some seconds, so the update waits for a moment without one.
4. The whole back end is tested with a false media server, and one job of CI runs the real one.
5. On one server, a network that lets only TCP on port 443 through cannot take part. A second address or a second server closes this.

## Alternatives considered

1. A finished meeting application in a frame: its interface, chat and rights would be a second application beside ours.
2. A table of rooms with an event or a space as the owner, as the design of the programs proposed: a room of a space has no host, no date and no place for a replay.
3. Trust the content of the webhooks: they come without a promise of delivery, so a second way to the truth is needed anyway.
4. The ready PHP package for LiveKit: we need eight calls and one signature.
