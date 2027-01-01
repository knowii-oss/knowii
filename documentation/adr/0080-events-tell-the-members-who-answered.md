# 0080. Events tell the members who answered: a change, two reminders and the replay

- Status: Accepted
- Date: 2026-12-19
- Issue: #1482 (part E4: the lines in the application; part E5, the mails, follows #1393)
- Pull request: #NNNN (the number is written at the merge)
- Amends: [0042](0042-notifications.md) (five kinds, three reasons, `notifications.event_change`, and a block that keeps the lines of the own answer), [0053](0053-events-a-space-type-with-its-own-table.md) (decision 10: the kinds 26 to 29 of the events design, which it left to E4)

## Context

A member who answers an event (ADR 0053, "The answers and the places") needs to know when it moves, when it is cancelled, when it starts, and when its replay is ready. The approved events design (#1388, sections 8.1 to 8.6, decision 12) and the notification design (section 3, rows 25 to 29, and journey 4.F) give the moments and the levels. Row 25 (`event_new`) exists since #1513. This record adds rows 26 to 29, in the application only: the mails are part E5, after the mail layer of #1393.

The rules of [ADR 0042](0042-notifications.md) stay: one table, one action behind `Notifies`, the level gives the channel, rows hold no text of content, the access is checked when a row is written and when it is read.

## Decision

### The kinds

1. Five cases of `KnowiiNotificationKind`, each with one level and one reason (`KnowiiNotificationReason`):

   | Row | Kind                 | Level | Reason           | Who                                     |
   | --- | -------------------- | ----- | ---------------- | --------------------------------------- |
   | 26  | `event_changed`      | 1     | `answered_event` | the members who said Yes or Replay only |
   | 27  | `event_reminder_24h` | 1     | `said_yes`       | the members who said Yes                |
   | 28  | `event_reminder_1h`  | 1     | `said_yes`       | the members who said Yes                |
   | 29  | `event_replay`       | 1     | `asked_replay`   | the members who said Replay only        |
   | 29  | `event_replay_yes`   | 2     | `said_yes`       | the members who said Yes                |

   Row 29 has two kinds because the level is a function of the kind (events design 8.4, point 1).

2. Never a member who answered No, never a member without an answer, never the person who made the change or added the replay. Only the answers that count (`EventAnswer::scopeOfReaders`, ADR 0053): a member who left the community or cannot read the space gets nothing, and `NotificationAccess` checks the space again when the rows are written and read. A member who muted the space gets nothing (mute is full, ADR 0042 point 35). "Everything" and "Only what is for me" both get these lines: they are about the own answer of the member. Events have no thread follows, so no thread mute applies.
3. A block of the host does not stop these lines, and a new block does not delete them (events design 7.7): they are about the own answer of the member and never name the host. They have no author: `actor_id` is null, the list names nobody and the line shows a calendar icon. A block still deletes the `event_new` rows of the host and of the creator (ADR 0053 point 10).
4. No count of people: a line never says how many members answered, come or were told. `items_count` is 1 for one event.

### The rows

5. The item is `notifications.event_id` (ADR 0053). One row per member, kind and event: the partial unique index `notifications_event_unique` on `(user_id, kind, event_id)` makes a retry harmless. `dedupe_key` is `{kind}:event:{id}`. One line stands beside the one of its kind: the line about the people who did not agree to be in a replay ([ADR 0104](0104-a-person-can-take-themselves-out-of-a-replay.md)), with the key `event_recording:requests:{id}`. So the index has a fourth part: whether the key is this one.
6. `notifications.event_change` (`KnowiiEventChange`: `moved`, `details`, `cancelled`, `restored`, with a check; null for the other kinds) says what an `event_changed` line is about: a code, not a text of content (ADR 0042 point 9). The client writes "Moved: <title>. New time: <start> to <end>", "Place or meeting address changed: <title>", "Cancelled: <title>" and "Back on: <title>, <start> to <end>", every time in the zone of the reader. The resource gives `event_starts_at` and `event_ends_at`: a change of the end alone shows the new range, so the line never shows an unchanged start as the "new time" (the smaller of the two fixes: no code of its own for an end).
7. A second change updates the row of the member: the code of the last change, "New" again (`seen_at` null), unread (`read_at` null), and it moves up the list. Its `created_at` is set to now at every change, read or not, so the retention (90 days never read, by `created_at`) counts from the last change and never deletes a line that a change renewed.
8. One row per member and event for `event_changed`, opened again by the next change (decided on 2026-12-19, the owner can overrule it). This differs from the notification design 6.6 point 2 ("A row that I read is not opened again. A new comment makes a new row.") and from the events design 8.2 point 3, which asks for one open row. Reason: the line shows the state of the last change, two quick fixes give one line (5.C point 4), and the unique index of the event rows stays one rule for every kind of an event. The rule for part E5: the mail of a change is keyed on the notification and on `events.sequence`, so that a cancel after a move (one row, two changes) still sends its own mail; the mail tables do not change in this part.

### The moments

9. `UpdateEvent`: a new `starts_at` or `ends_at` gives `moved`, else a new `meeting_url` or `place` gives `details` (decision 12 of the events design). Only for a published event that is not over after the change. Another title, description, limit, cover or answer setting tells nobody. At once: the line has no wait (the 5 minutes of design 8.2 point 4 are for the mail of E5). A new place or meeting address goes only to the members who may see them (decided on 2026-12-19, the option that sends less; the owner can overrule it): with `location_visibility` `going`, the Yes answers, and the host, the owner and the admins among the members who answered (`EventPolicy::viewLocation`); a member with Replay only would get a line about an address that the page does not show. A move, a cancel and a restore still go to Yes and Replay only.
10. `SetEventState`: published to cancelled gives `cancelled`, cancelled to published gives `restored`, both only while the event is not over. Draft to published is `event_new` (row 25, unchanged).
11. `UpdateEvent`: the first replay link (from empty to a value) tells the members, once: `events.replay_notified_at`. A new link, or a link removed and added again, tells nobody. An event that was over and moves to a time that is not over, after its replay was told, is a new session (decided on 2026-12-28): the lines of the old replay go, and the new replay tells the members, once.
12. Inside `Notify::silenced()` nothing is queued; the guards (`replay_notified_at`, the reminder guards) are still set, so a later moment does not catch up.
13. A new answer takes away the lines that it does not give: Yes to Replay only removes the reminders and `event_replay_yes`, Replay only to Yes removes `event_replay`, No and a cleared answer remove every line of the event for that member (`PrunesNotifications::forAnswer`).
14. A move of the start and a cancel delete the reminder rows of the event for every member: the line of the change replaces them. Back to draft deletes every row of the event.

### The reminders

15. The command `events:remind` runs every minute (`routes/console.php`, `withoutOverlapping(5)`, `onOneServer`) and calls `RemindsEvents`. For each reminder (24 hours, then 1 hour before the start, as instants: 24 real hours, also over a change of summer time) it reads the published events whose start is in the future and whose reminder time came, with the guard of that reminder open (`events.reminded_24h_at`, `events.reminded_1h_at`; the partial index on `starts_at` of the published events serves the query).
16. Each guard is claimed with one conditional update (still open, still published, the same start): two runs, or a run and a move, never both queue a reminder. The job (`NotifyEventAnswers`, queue `notifications`) gets the start that the run saw and reads the event again: a cancel, a move or a late worker writes nothing.
17. Every chunk of the lines (a change, a reminder, the replay) runs in one transaction after `lockForUpdate()` on the row of the event, the lock that `UpdateEvent`, `SetEventState` and `AnswerEvent` take: the check of the moment, the read of the answers and the write are serialized with every change of the event and every answer. A change that runs at the same moment comes before the chunk (the chunk sees the new answer, the cancel or the new start and writes nothing for it) or after its commit (its prune deletes the line: `forAnswer`, `forEventReminders`). Two jobs of changes of one event run one after the other, so the last change is the one that the row says. `UpdateEvent` takes the same lock for every change of the start, the end, the meeting address or the place, and fills the model from the locked row: a guard that the command claimed after the request loaded the event is opened again by the move.
18. A guard that is set means "sent or skipped". A publication (a create that publishes, draft to published, cancelled to published) closes the guard of a reminder whose time already passed: an event published less than 24 hours before its start has no 24-hour reminder, and a restore sends no late reminder. A new start opens both guards, then closes the ones whose new time passed: the members have the line of the move.
19. A late run: the 24-hour reminder is due until the 1-hour reminder is due; after that it is skipped (its guard set, nothing sent) and only the 1-hour reminder goes. The 1-hour reminder is due until the start. Nothing is ever sent for an event that started.
20. The migration closes the guards of the events whose reminder time passed and sets `replay_notified_at` for the events that have a replay link, so the release sends nothing late: one statement, only for the guards that are still open. Like `2026_12_18_100100_add_notice_to_chat_messages`, it runs outside the transaction of the migration: the columns and the check `NOT VALID` in one short transaction, each step only when its result is missing (a run that stopped goes on), then `VALIDATE CONSTRAINT` alone, which reads `notifications` without stopping its reads and writes.
21. The reminder lines keep the absolute time in the zone of the reader: "Tomorrow, 17:00 Central European Standard Time: <title>" and "Today, 17:00 ...: <title>" (decided on 2026-12-19, the owner can overrule it). The catalogue and design 8.3 point 5 give "In 1 hour: <title>. Join": a relative "In 1 hour" goes stale in a list that the member reads later. The 1-hour line ends with ". Join" only when the event has a meeting address that the member may see and has not ended (`can_join` in the resource: a 1-hour row exists only for a Yes, which sees the address, ADR 0053 point 6); else it has no "Join". The line links to the event page, never to the address (design 3.7 point 3).

### No mail in this part

22. These kinds send no mail. A test fakes the mail and checks that the four moments queue and send none. `KnowiiNotificationKind::emailGroup()` names the group of notification emails of a kind and returns null for these kinds, with a test that pins it over all the kinds (ADR 0084, point 34): part E5 adds the kinds of events, each with its own moment. Part E5 (#1393) adds the mails of rows 26 to 29 (with the `.ics` file, the settle time of a change, the budget rule of decision 12 and the quiet hours) and the "Coming up" block of the weekly summary (#191).

### API

23. No new route: the rows come through `GET /api/v1/notifications` (`notifications:read`): the four level 1 kinds in "Needs you" (counted by the bell), `event_replay_yes` in "Following" (`level=2`). They are marked seen and read with the routes that exist. Each row has `kind`, `reason`, `event_change`, `event_starts_at` and `event_ends_at` (for every row of an event), `can_join` (point 21), and the `target` of the event page. The "Catch up" card gives `notification_kind`, `event_change`, `event_starts_at` and `event_ends_at` on a line of these kinds, so that it writes what happened ("Cancelled: <title>") and not only the title. The answers, the changes and the replay link use the routes of ADR 0053. No setting is new: the level of the space and the mute exist, with their routes.

### Data

24. The guards are about the event, not about a person: kept with the event. The rows are notifications: the retention of ADR 0042 (60 days after read, 90 never read), the member export (the kind and the cuid of the event), deleted with the account, the membership, the event. The privacy policy names the lines about the events that the member answered (section 2, the notifications), with words that hold for lines that have no author: "the notifications about an event that you answered Yes or Replay only, when it moves or gets another place or meeting address, is cancelled or is back on, starts soon, or has its replay (about which event, and when you saw it)".

### Open points, with the option that sends less

25. The reason of `event_changed` is one sentence for both answers: "You said Yes or Replay only to this event." (the catalogue gives "You said yes to this event.").
26. The reason of `event_replay_yes` is "You said Yes to this event." (the catalogue gives "You asked for the replay." to both rows of 29).
27. A move of a cancelled event, a cancel of an event that is over and a change of an event that is over tell nobody.
28. A change of `ends_at` alone is a move (design 8.2 point 1); the reminders keep their guards, because the start did not move. The line shows the new range, start and end (point 6).
29. "The member saw the event since the last change" (design 8.3 point 3) does not skip a reminder line: the platform records no visit of an event page. It matters for the mail, where a seen line sends no mail (E5).
30. A member who muted the events space gets no reminder.

## Consequences

1. A member who said Yes gets at most four lines for one event (a change, two reminders, the replay at level 2), each once, and fewer when the answer changes.
2. The scheduler runs one more command every minute. Without the scheduler no reminder is written; without the worker of the queue `notifications` no line is written. A run reads only the events whose reminder time came.
3. Every new way into an event (a new state, a new field that members rely on) has to say whether it is a change of row 26.
4. Part E5 reads the same rows: a mail of row 26 to 29 is sent for a row, never for a moment without a row.

## Alternatives considered

1. One kind per row 29 with the level read from the answer: the level is a function of the kind (ADR 0042 point 1), and the list and the bell filter by kind.
2. A guard per member for the reminders (a row per member and reminder): more personal data, and the per-event guard with the answer read at the moment of the run gives the same result ("answered after the reminder time" gets no reminder).
3. The kind of the change read from the live event alone: "Cancelled" is the state, but "Moved", "Back on" and "new place" cannot be told apart without a code.
4. A new row for each change: two quick fixes would give two lines (design 5.C point 4), and the unique index of the event rows allows one.
5. The host as the author of the lines: a block of the host would hide the reminder of an event that the member still attends, and the line would name the host (design 7.7).
6. Reminders sent by a delayed job queued at the answer: a move or a cancel would need to find and cancel the jobs; a guard and a command every minute need nothing of that.
