# 0103. The chat of a session belongs to the event, and only people in the room write in it

- Status: Accepted
- Date: 2026-12-31
- Issue: #1935
- Extends: [ADR 0028](0028-direct-messages.md), point 2 (the places of a message), and [ADR 0092](0092-a-live-room-is-the-place-of-an-event.md)
- Design: [Live rooms, recordings and replays](../design/rooms/design.md), sections 4, 6.6, 7.6 and 12

## Context

The people in a live session write to each other. The design asks for the chat of a space in its parts: Markdown, replies in place, reactions, images, mentions, links, reports, and the delete by the team. Afterwards the words stay on the page of the event, for everybody who can open it.

Two things make it different from a chat space. The people who write are the people in the room. And a member who may not join a room must not learn that it is open: only `joinRoom` and `runRoom` say it (design 4).

## Decision

1. **An event is the third kind of owner of a message.** `chat_messages.event_id` stands beside `space_id` and `conversation_id`, and the database allows exactly one of the three (`chat_messages_one_owner`). Threads exist in a chat space and in a session (`chat_messages_no_thread_in_conversations`). The actions, the resource, the reports and the exports of a message serve all three. `ChatMessage::spaceOfPlace()` gives the space whose readers and whose team a message has.
2. **No column names the session.** The sessions of one event never overlap, so the time says it: a message is of the open session when it is not older than its opening.
3. **Who writes** a message, a reply, a reaction or an edit: a person in `joinRoom`, while a session is open, who is in the room at that moment. The media server says who is in the room, for each write. A place that nobody uses does not count. When the media server does not answer, the note of the session decides ([ADR 0093](0093-a-place-in-a-room-ends-with-the-access.md)). A reply, a reaction and an edit are for a message of the open session only.
4. **Who reads:** `viewReplay`, so each member who can open the event, with or without a replay. The chat follows the event and never the replay. While a session is open, a reader without `joinRoom` gets the messages of the sessions before it, and nothing says that there are others: not the session that each message names (`session`), and not the number of the messages (`chat_count` of the event).
5. **Who deletes:** the author, at any time. And the team, as in a chat space: who has "delete content" in the space of the event and ranks above the author, with a rule and a statement for the author ([ADR 0081](0081-a-report-opens-a-moderation-case-per-item.md)). The host has no right of their own over the words of others, as for the comments of the event. The chat goes with its event.
6. **A reported message shows its session.** The case of a report holds the text, and each moderator who can read the space decides it, also one without a Yes while the room is open. So this moderator can learn from the case that a room is open. This cost is accepted: a report about hate or danger must not wait for the end of a session.
7. **The address is `/events/{event}/messages`**, not an address of the room. The chat is read when no room is open, and also when the live rooms are switched off on the instance. The abilities are `chat:read` and `chat:write`. The list gives the newest page, or reads on from the first message (`start`, `after`), because the page of the event is read after a session, in its order.
8. **Each session has a live channel of its own**, `community.{community}.event.{event}.session.{session}`, with identifiers only ([ADR 0075](0075-live-connections-end-with-the-access.md)). The channel of the space has every reader of the space, so it says nothing of a session. The channel is for a person in `joinRoom` who has a place in the open session, and a connection to one session hears nothing of the next one. When a person loses `joinRoom`, by their own answer, by a change of the event or by a removal from the room, all their live connections end after the commit. This does not wait for the media server. Their pages connect again with the rights of that moment. A message that is deleted after the end of its session is told to no channel: it is gone at the next load.
9. **A mention is the only notification.** It goes to a person in `joinRoom` who is not in the room. No thread of a session is followed, no level of the space gives a line, and nothing is unread afterwards. While the session is open, the line and its email need `joinRoom` too: they go when the right goes.

## Consequences

1. An event with a message of a session does not go back to a draft, as an event with a comment. A write holds the row of the event with a shared lock and asks its state again.
2. Each write asks the media server once, for the list of the people in the room. After a call without an answer, one write in 5 seconds asks again, and the note of the session answers the others at once.
3. "Delete my content too" and both exports hold the messages of the sessions.
4. The chat is never in a film. A message stands beside the replay with its time.
5. The version before this one has no place for such a message. It reads the table, and shows none of them.

## Alternatives considered

1. A chat space for each event: a space has readers, a level, a place in the navigation and an unread count of its own, and none of them fits an hour.
2. A table of its own: every part of a message would exist twice.
3. Writing for everybody in `joinRoom`, also from the page of the event: the people in a room see who is there, and a person outside would write unseen.
4. A column with the session: a second truth beside the time, for a question that only the open session asks.
5. The note of the session alone says who is in the room: it keeps a place for some minutes after the last look, also one that nobody used.
