# 0084. The rules of the notification email: choices, a weekly budget, one email for one thing

- Status: Accepted
- Date: 2026-12-25
- Issue: #1393
- Pull requests: #1844 (the first of the four pull requests of #1393: the rules and the choices), and the second one (the settings on the screen, the stop of one community, the page after a stop). No email goes out yet
- Amends: [0054](0054-email-delivery-the-mail-queue-the-budget-bounces-and-the-one-click-stop.md) (points 23 and 25: the state `unsure` and the claim under a lock; point 29: the limits of the stop links, a link of several groups, the undo without the parameter `restore`, and the POST of the page that answers with JSON and not with a 303; point 30: the settings write the choices too, and a member can stop one community)
- Design: [notifications](../design/notifications/design.md), sections 5.6, 6.2, 6.5, 6.7 and 6.13

## Context

A member can miss a reply, a mention or a direct message when they are away. #1393 sends an email about it, on the ground of ADR 0054 (the queue, the limiter, the hold, the delivery log, the one-click stop). Before the first email, the platform needs rules: when an email may go, how many a member gets, what a member can choose, and what happens when the answer of the mail provider does not arrive.

This record holds these rules, the settings and the page after a stop. The next pull requests add the email about replies and mentions, then the email about direct messages.

## Decision

### What a member chooses

1. `notification_email_settings` holds one row per account, and no row means the defaults: the rhythm (`soon`), the quiet hours (22:00 to 08:00) and the end of a pause (none). `notification_email_choices` (ADR 0054) holds the groups that are not at their default. The choices count for every community.
2. The rhythm (`KnowiiNotificationEmailRhythm`) is for replies, mentions and direct messages. `soon`: the first email of the day goes 10 minutes after the item (`Constants::NOTIFICATION_MAIL_SOON_MINUTES`), the later items go together at 17:00 or 08:00. `twice_a_day`: at 08:00 and 17:00. `never`: no email of these groups. Other groups have a moment of their own.
3. At most two emails of the rhythm go in one local day (`Constants::NOTIFICATION_MAILS_PER_LOCAL_DAY`).
4. The quiet hours are wall times in the time zone of the account (ADR 0048; without one, the time zone of the instance). They hold for every notification email of this record. The design has exceptions (6.7 point 2: an event that is moved or cancelled when the start is within 12 hours, and the reminder of 1 hour for a Yes): the slices that send those emails add them. The same value twice means no quiet hours.
5. A pause lasts two weeks or one month (`KnowiiNotificationEmailPause`) and ends by itself, with no message, at the same local time. It holds for every notification email. Account mail (the sign-in link, the address check, an invitation) follows none of these choices.
6. "10 minutes", "24 hours" and "7 days" are real time. "08:00", "17:00", "a day" and the quiet hours are wall time. A wall time that does not exist on a day moves forward, and one that exists twice is the first one. Quiet hours that end at a time that the day does not have end when the clock changes. A moment that the rhythm gives does not depend on when it is asked, also after a day with two emails: the next one goes at 08:00.
7. `App\Support\NotificationMailChoices` reads the choices as one value. `App\Support\NotificationMailRhythm` and `App\Support\NotificationMailBudget` are pure: no database, and the caller gives the clock.

### The weekly budget

8. An account gets at most 7 notification emails in any 7 x 24 hours (`Constants::NOTIFICATION_MAILS_PER_WEEK`), for all groups and all communities. One place is kept for the weekly summary, so the other emails have 6. The design has one exception (6.5 point 3: an event that is moved or cancelled for a Yes always goes, and it is counted): the slice of that email adds it.
9. The budget reads the delivery log: `mail_deliveries.claimed_at` is the moment when the send took the row, and the states `sending`, `sent` and `unsure` count. The log therefore stays 8 days or more: `Retention::mailDeliveriesDays()` takes a smaller value of `RETENTION_MAIL_DELIVERIES_DAYS` as 8 (`Constants::MAIL_DELIVERIES_MIN_RETENTION_DAYS`).

### The check at the send

10. `App\Support\NotificationMailGate` is the one place that says whether an email may go now. The order: the address is verified, the address is not suppressed, no pause, each group of the email is on, the community of the email is not stopped (point 26), not in the quiet hours, a place in the day, a place in the week. It answers with a code for the log, with no personal data.
11. `NotificationMail::send()` asks the gate and takes its row in one short transaction that locks the row of the account (`for no key update`). So a choice that changes while the email waits in the queue counts, and two emails of one account that go at the same moment never share one place. The middleware `SkipSuppressedNotificationMail` asks the gate too, before the email takes a place of the rate limiter.
12. The email goes to the address that the account has at that moment, whatever address the caller gave. An account that does not exist any more ends the job.
13. One email can hold several groups (`NotificationMail::emailGroups()`): it goes when each one is on, its kind in the delivery log is the one of its first group in the order of `KnowiiNotificationEmailGroup`, and its stop link names them all. This rule is for an email whose content is fixed when it goes to the queue. The email about replies, mentions and direct messages chooses its content at the send: it leaves out the items of a group that is off, and it goes when one group is on. Its kind and its stop link then name only what it holds. The pull request that adds this email changes the check for it.

### One email when the answer does not arrive

14. With the transport `resend`, the email carries the header `Resend-Idempotency-Key` with the cuid of its delivery row. `App\Support\ResendClient` takes the header out of the message and gives it to the provider as the idempotency key of the call. The provider keeps a key for 24 hours; the retries of a notification email end after 2 hours. Account mail has no key. The calls of this transport have a limit of 5 seconds for the connection and 20 seconds in total.
15. `App\Support\MailSendAnswer` reads a failed send. An allow list holds the clear refusals: an answer of the provider with a known code, no connection, a refusal of the mail server, a conversation with the mail server that ended before the content (a refused sign-in, a closed connection), or an email that could not be built. The error of a list of mailers (`failover`, `roundrobin`) is never a clear refusal: one of them can have lost its answer. The row is `failed`, nothing went, and a retry does the whole check again. Every other error is `unsure` (`KnowiiMailDeliveryStatus::Unsure`): the email can have gone, so it counts in the budget, and only a retry with the same key follows.
16. A retry of an `unsure` row has four ends. The provider takes the email, or knows the key with this content and gives the first id without a second email: the row is `sent`. It knows the key with other content (`invalid_idempotent_request`): the row stays `unsure` and no other try follows, because its documentation does not say whether a key stays when the first call failed. It answers with a refusal: the row stays `unsure`, because this answer says nothing about the first call. The check or the hold of the budget refuses the retry (the quiet hours, a pause, a full day): the row stays `unsure`, the job ends, and the log says that an earlier try can have sent the email. After a clear refusal, every try gives the same key too: if the provider kept it, it can answer with its first refusal or with `invalid_idempotent_request`, and the row is `failed`.
17. A transport without keys (`smtp`, `log`) has no retry after a lost answer: the row stays `unsure` and the job ends with a warning in the log. At most one email goes, as in ADR 0054, point 25.

### The stop link

18. The three routes of the stop link have two limits before the check of the signature: 600 calls a minute per IP address (`Constants::MAIL_STOP_PER_ADDRESS_PER_MINUTE`, the number of the webhook of the provider), because a mailbox provider sends the one-click stops of many members from few addresses, and 10 calls a minute per link (`Constants::MAIL_STOP_PER_LINK_PER_MINUTE`).
19. A stop writes `stopped_by_link_at` and `state_before` on the row of the group. A group that is off already does not change, so a second click keeps the first state.
20. The undo reads the row and not the link. It acts for 24 hours after the stop (`Constants::MAIL_STOP_UNDO_HOURS`), gives the state before back, and does nothing for a group that the settings turned off. The page shows "Undo" for the same 24 hours (point 29). The parameter `restore` is gone.
21. A link signs nobody in and does one thing: it stops the groups of its email, and undoes that stop. A pause and the stop of one community need the session of the account: the stop page offers them only to a reader who is signed in to the account of the link, and it uses the API for them.

### The settings in the API

22. `GET` and `PATCH /api/v1/notifications/email-settings` (`rhythm`, `quiet_hours`, `groups`, each one optional), and `PUT` and `DELETE /api/v1/notifications/email-pause` (`duration`). The read needs `notifications:read`, a change needs `notifications:write`. Every route acts on the account of the request, and no input names another account: a manager never turns on the email of a member.
23. The settings show the groups of `NotificationMailChoices::SETTINGS_GROUPS` (replies and mentions, direct messages). The slice that builds the email of another group adds the group there.
24. A group that is turned off in the settings loses `stopped_by_link_at` and `state_before`. A group that is turned on loses its row.

### The data of the member

25. The member export holds the settings, the stop with its source, the stopped communities and the moment of the claim. The deletion of the account removes them. `retention:prune` clears the end of a pause that is over.

### The stop of one community

26. A member can stop all notification email of one community. `notification_email_community_stops` holds one row per account and community, and no row means that the emails of the community go. The groups count for every community; this stop is the one choice about a single community. `PUT` and `DELETE /api/v1/communities/{community}/email-stop` write it (`StopsCommunityEmail`), for the account of the request, and only for a member of the community. A stop exists only for a member: the check of the membership and the write are under one lock, on the account first (as the deletion of an account), then on the community and the membership, as the end of a membership takes them. The stop ends when the member turns the emails on again, when they leave the community, or when the community is deleted: a member who comes back starts with the defaults.
27. Each notification email says which community it is about (`NotificationMail::community()`, which every class must write; null for an email about several communities). The check refuses an email about a stopped community (`COMMUNITY_STOPPED`). An email about several communities chooses its content at the send, and leaves out the items of a stopped community (`NotificationMailChoices::allowsCommunity()`).

### The page of a stop link

28. The page has the same answer for every account. Its state comes from the signed address only, never from the choices of the account or from its existence. The link of an email shows the button that stops. The POST of the page answers with the address of the next state (`next`, JSON), a signed address with the result and its moment.
29. The address of a result shows "stopped" or "undone" for 24 hours after its moment. Later it shows the button that stops again. A late undo answers 410. The undo of the page names the moment of its stop. "Undone" says that the emails can still be off, by another stop or by the settings, and sends the reader to the settings: the page does not say whether a group is on.
30. One thing depends on the session. After a stop, the page learns whether the reader is signed in to the account of the link, with a verified address (`ownAccount`), and only then the community of the email. This reader gets the pause and the stop of the community, through the API of points 22 and 26. The page does not name the community. Every other reader gets the page of a visitor: "Undo" and "Email settings", which asks for a sign-in.

### The settings on the screen

31. "Email" on the notification settings page (`EmailSettingsForm`) holds the rhythm, the two groups, the quiet hours, the pause, the stopped communities and a text about the account mail. The settings of the API give what it needs beside the choices: the stopped communities by name (only communities that the member belongs to), and the time zone that applies. A change is saved at once. A refused change shows the old value and an alert next to the control. After an answer that does not arrive, the next choice of the rhythm or of the quiet hours is always sent, because the page does not know which value the server has.
32. The screen turns the email of a community on again and does not stop it: the stop is on the page of a stop link and in the API.
33. With a suppressed address, the choices stay readable and cannot change, and a text says why no email goes. With an address that is not verified, only that text shows, because the API asks for a verified address.

## Consequences

1. A notification email extends `NotificationMail` and gets the choices, the budget, the lock and the key without code of its own. It names its groups in `emailGroups()` and its community in `community()`.
2. No kind of notification has an email yet: `KnowiiNotificationKind::emailGroup()` gives null for each one, and no class of `app/Mail` extends `NotificationMail`. Tests hold both until the pull request that sends the first email.
3. The code that plans the emails uses the same two pure classes to choose a moment, and the check at the send stays the truth.
4. An email that the gate refuses for the quiet hours, the day or the week ends as `skipped`. The code that plans the emails gives its items a new moment.
5. An instance that sends with `smtp` can have a row `unsure` that never changes. The notification stays in the application.
6. A new transport with idempotency keys needs its own header in `NotificationMail::headers()`; without it, it has the rule of point 17.

## Alternatives considered

1. A budget per community: a member of five communities would get five times the emails. The budget is a promise to the person.
2. The choices per community: more screens and more rules for the first emails. The stop of one community (point 26) covers the main need.
3. A counter for the budget: it can differ from the log, and it needs a reset. The log exists and holds the moments.
4. A retry after a lost answer without a key: the member could get the email twice. ADR 0054 chose one email at most, and the key keeps that rule with a retry.
5. The state before in the signed link: a link lives as long as the email, and the choices of the member change. The row holds what is true now.
6. Signed links for the pause and the community stop: an email can be forwarded, so a link of an email does the least that the stop needs.
