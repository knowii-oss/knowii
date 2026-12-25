# 0081. A report opens a moderation case per item, and the case keeps a copy of the item

- Status: Accepted
- Date: 2026-12-20
- Issue: #1394 (slice R1 of the [reports design](../design/reports/design.md); R1b, R2a, R2b, R2c, R3, R4 and R5 follow, then the reports of events)
- Pull request: #1797 (the number is written at the merge)
- Amends: [0014](0014-explicit-foreign-keys-instead-of-polymorphic-relations.md) (one check and one delete rule, for `moderation_cases` only), and [0028](0028-direct-messages.md) point 3 (written with slice R2c)

## Context

A member must be able to report a post, a comment, a chat message, a direct message, a resource, an event or a member profile, and the team of the community must decide on it. The approved design (#1394, `documentation/design/reports/design.md`) gives the rules for the people. The Digital Services Act asks for two records: the notice of each person (article 16) and the decision with its statement of reasons (article 17). The team decides once per item, however many people report it.

Three facts of the code shape the data:

1. A removal leaves a marker without an author (`LeaveMarkers`, ADR 0050) or deletes the row (a resource, a whole discussion). After a removal, only the case still knows who wrote the item.
2. An author can edit an item after a report. The team must judge what the reporters saw.
3. [ADR 0014](0014-explicit-foreign-keys-instead-of-polymorphic-relations.md) asks for one foreign key per kind of item, with `cascadeOnDelete` and a check "exactly one". A decided case must outlive its item: it is the record of a decision, which the author can contest.

## Decision

### Cases and reports

1. A table `moderation_cases` holds one case per reported item: the item, a copy of its content, the author, the state and later the decision. A table `reports` holds one row per person who reported the item, with the reason, the text and the statement of good faith. The queue of the team (slice R2a) lists cases, not reports.
2. One open case per item: a partial unique index on `(community_id, item_kind, item_cuid)` where `status = 'open'`. After a decision, a new report opens a new case.
3. One report per person and case: a unique index on `(moderation_case_id, reporter_id)`. A second report of the same person on the same open case answers 200 with the first one and changes nothing, also when two requests of the person arrive at the same moment on an item without an open case: the second one reads the report of the first on the locked case.
4. The kinds are `post`, `comment` (of a post, a resource or an event), `chat_message`, `direct_message`, `resource`, `event` and `profile` (`KnowiiReportItemKind`). R1 takes every kind but `direct_message`, which slice R2c adds: a participant of the conversation who is still a member reports a message of another person, and a token also needs `messages:read` (ADR 0028, point 8). The last slice adds `event`, with its host as the author. `App\Support\ReportableItems` is the only place that finds an item of a kind, reads its author, its space and its copy: a new kind is one case of the enum, one branch there, one column and the two checks below.
5. The states are `open`, `decided`, `gone` and `not_decided` (`KnowiiModerationCaseStatus`). R1 writes `open` and `gone`; the decision (`decided`) and the close of a case that nobody may decide (`not_decided`) come with slice R2b. `held_at` marks a case that the operator keeps while a complaint or a request of an authority is open; the command that sets it comes with R2b.

### The item columns: an exception to ADR 0014

6. The item columns (`post_id`, `comment_id`, `chat_message_id`, `community_resource_id`, `event_id`, `profile_user_id`) are nullable with `nullOnDelete`, not `cascadeOnDelete`: the case stays when its item goes. A direct message uses `chat_message_id`; a profile points at the user.
7. The check is "at most one": `num_nonnulls(...) <= 1`. A second check ties each column to its kind. `item_kind` and `item_cuid` say what the item was after its column became null.
8. The exception holds for `moderation_cases` only. Every other table that attaches to several kinds of items keeps ADR 0014 as it is. A polymorphic target is still refused: the database keeps the link and nulls it.
9. A column that a later slice adds to the existing `moderation_cases` table (as `event_id` did) changes both checks and the check of `item_kind` in its migration, with the checks added `NOT VALID` and then validated outside the transaction of the migration. R1 creates the two tables empty, with their checks inline.

### The copy and the author

10. The first report of a case copies the item: the title of a post, the name of a resource; the Markdown source of a post, a comment or a message; the description of a resource and its address (`resources.url`, through `resource_id`: the address is not a column of `community_resources`); the title, the description, the date in the time zone of the event, the notes and the replay link of an event; the profile fields that the members of the community could see then (the cut of `MemberProfileResource`), one line each. Images are not copied. The meeting link and the place of an event are never copied: a decision does not need them, and [ADR 0053](0053-events-a-space-type-with-its-own-table.md) says who reads them.
11. The case keeps the author of the item when the report arrives: the author of a post, a comment or a message, the user of the curator profile of a resource (none without a curator), the host of an event (none without a host; the person who created it for another host is not its author), the user of a profile. A marker that clears the author of the item does not clear it on the case.
12. The rank of the author decides who may decide on the case (slice R2a). The author of an event is its host at the first report, and stays the author after a change of the host; the person who decides ranks above this author and above the host of today, whom the server reads from the event in a lock. The content of the owner of the community is not stored: the report answers 422 with the address of the operator, and, when `LEGAL_OPERATOR_ACCOUNT` is the address of the owner, the words "The owner of this community also runs this platform. Your email goes to them." A value of `LEGAL_OPERATOR_ACCOUNT` that is not an email address is left out, with a warning in the log.

### The rules of a report

13. The answers of `POST communities/{community}/reports`, in this order: 404 for an item that does not exist in the community or that the person cannot read (also a message of a conversation for a person who is not one of its participants, and the profile of a person who is not a member); 403 for a person who reads the item and is not a member; 422 for the own item, a marker and the content of the owner; 400 for the fields; 200 for a second report on the open case; 422 when the person reported a case of the item that the team kept and the item did not change since; 429 for the daily limit; 201 for a new report. A person who cannot read the item always gets the answer of an item that does not exist.
14. "The item changed since the team kept it": for a post, a comment and a message, its `edited_at` is later than the decision; for a resource, an event and a profile, which have no time of edit, its copy built now differs from the copy of the kept case. A kept case keeps its copy for its whole period, so the comparison holds as long as the case exists.
15. Limits: `throttle:reports` gives 5 requests a minute per account, like every route (ADR 0073). The action counts the new reports: 10 in 24 hours per account and community. A new report takes its place in one step with the check, just before it is stored, so two requests at once never both take the last place. A second report (200) and a refusal do not count; a withdrawn report still counts.
16. A report with the reason "Against the law" queues one mail to the contact address of the operator (`IllegalContentReported`, kind `operator`): the community, the kind, the address of the page of the item, the reason, the text and the cuid of the case. It never holds the name, the username or the cuid of the reporter. One account causes at most 10 mails "Against the law" to the operator in 24 hours, over all its communities; a report over that number is stored and reaches the team of its community, without the mail. The number is `MAIL_ILLEGAL_REPORTS_PER_ACCOUNT_PER_DAY` (10 by default), counted like the other mail caps (`AccountMailCaps`), and the answer to the reporter is the same with or without the mail.
17. A reporter withdraws their own report while the case is open. The last report of an open case takes the case and its copy with it. A case that the operator holds stays whole until its release: the withdrawn report leaves the list of its reporter and stays with the case (`withdrawn_at`), out of every list, count and route, and in the member export of its reporter only (its text is still stored), with the result `withdrawn`; the release deletes it, and the case when it is open and no report is left.

### Data

18. Every night, `retention:prune` closes an open case whose item is gone or became a marker as `gone`, and clears its copy. It deletes a closed case `retention.reports_days` (190 by default) after `closed_at`, with its reports, unless the case is held. An open case that nobody may decide (the owner is its author, or the host of its event today), or that is open for more than 365 days, closes as `not_decided` without its copy. A case that the operator holds stays as it is: neither close nor the delete touches it.
19. The deletion of an account clears the text of the reports that it sent, in the transaction of the deletion. On a case that the operator holds, the text stays until the release, which clears it. `reporter_id`, `author_id` and `decided_by` become null.
20. The operator is the controller of the reports and the decisions: it processes them for its own duties under the Digital Services Act (the data processing agreement says so). The team of a community decides on them in the community.
21. Token abilities `reports:read` and `reports:write`, never in the default set of a new token.

## Consequences

1. `ModerationCases::hasOpenCase()` tells the mail layer (#1480, #1393) that an item is under an open report.
2. The serialization of a case for the team (`ModerationCaseResource`) and for the author (`ModerationDecisionResource`) comes with R2a and R2b: no R1 route returns a case. R1 serializes a report for its reporter only.
3. Slice R2c wrote the amendment of ADR 0028 point 3 in that record: a direct message is removed as a marker through a decision of the team only (`DeletesChatMessages::removeByDecision()`), and the team reads the window of section 5.3 of the design on the case, never the conversation. The window shows while the case is open; a closed case has none. With a token, the text of a direct message on the case routes and in the decisions about a person needs `messages:read` too (ADR 0028, point 8); without it, these fields are null.
4. Nothing marks a reported item for its readers: a report changes nothing on the screens until a person decides.
5. The server is the one source of the words that a reporter and an author read (slice R3): `result_label` of a report, `statement` of a decision (`App\Support\ModerationStatement`), and the answers of the limits. No client keeps a copy. The statement follows what the decision removed: the content, the member, or both.
6. `item_url` of a report follows the right of its reporter to read the item today: `ReportableItems::attachUrls()` asks the policies of the pages at each read.
7. A removal outside the queue is a decision too (slice R5, `App\Actions\Reports\TeamRemovals`): the delete of a post, a comment, a chat message, a resource or an event of another person, and the removal of a member because of what they wrote, name the rule. It decides the open case of the item, or makes a case with the source `team`, decided at once, with the copy. So it needs the right to decide on a case of that author (`ModerationCasePolicy::decide`): the delete policies follow the same rank rule. One's own content, a marker and an item without an author make no case. The note is always required for a member, whose copy does not hold the text that caused the removal. The event of another host follows this rule. The team removes it in one step, by this delete or by a decision: "cancel it first" is for the delete of an own event and of an event without a host (ADR 0053). When the person who deletes the event of another host may not decide on its open case (the case has another author than the host of today), or when the author of that case has a deleted account, the delete makes a decided case for the host of today, and the open case closes as `gone` at night. A person of the team who may decide on the open case of an event about another person names a rule for the delete, also when the event is theirs now or has no host: the delete decides the case (`ModerationCasePolicy::decideByDelete`: the right to decide on the case, where the host of today may be this person).
8. A report, a removal, a decision and the delete of one's own content can meet on one item. The first report of an item locks it (`ReportableItems::lock()`) and reads it again before it opens the case, so no case opens on an item that a delete just took: the answer is 404, or 422 for a marker. Each of these transactions runs again after a deadlock, on the item as it is then, and the second one gets the normal answer (404 or 409).
9. The host, the owner and the admins read a draft of an event (ADR 0053). They report it like another item, never their own. When a reported event goes back to draft, `ModerationCaseResource` gives neither its text of today nor its address to a person who may not read it; that person still decides on the copy. The readers of the item (`App\Support\ItemReaders`) are then the owner and the admins.

## Alternatives considered

1. One table of reports with the decision copied on each row: the decision drifts between rows, and a statement for the author has no single row.
2. One case per report: the team decides on the same item several times.
3. The item columns with `cascadeOnDelete`: a removal would delete the record of the decision that it applied.
4. A polymorphic target (`item_type`, `item_id`): no foreign key, so the database cannot null the link when the item goes (ADR 0014).
5. "Changed" by `updated_at` for every kind: a capture, a featured mark or a change of the visibility of a profile field moves it without a change of what the reporter saw.
6. The daily limit as a `throttle:` middleware: it would count the refused requests and the second reports too.
