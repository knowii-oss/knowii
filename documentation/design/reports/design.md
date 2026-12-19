# Reports and the moderation queue for the Knowii Platform (2026-12-19)

Status: PROPOSED on 2026-12-19; nothing is built. Tracking issue: #1394. Decision records: a new ADR with slice R1 (its number is given at the build); it amends [ADR 0028](../../adr/0028-direct-messages.md) (point 3: nobody moderates direct messages) and [ADR 0014](../../adr/0014-explicit-foreign-keys-instead-of-polymorphic-relations.md) for one check (section 4.3).

This design covers #1394: a member reports a post, a comment, a chat message, a direct message, a resource or a member profile; the team of the community decides in a queue; the reporter and the author learn the result. It touches #1480 (the account messages and the Care list send the result: section 7), #1393 (email), #1395 (deactivation, after the launch), #1446 (word filters and thresholds), #1447 (restrictions of one member), #1696 (clear a profile field) and #1431 (the import). The model of form is the [events design](../events/design.md). The [notification design](../notifications/design.md) ("the notification design" below, with its section numbers) is not changed: this design fills its rows 20 and 21 and the "Reports" part of its Care list (7.3).

Decided before this design (the owner, 2026-12-19), and respected here:

1. The milestone 1.0 is the move of one community of about 550 members. The platform is multi-community and self-hostable: everything here is a general mechanism, nothing is made for one community.
2. Out of scope for 1.0: the deactivation of a member (#1395), word filters, restrictions of chat. The queue offers "Remove the member", which exists.
3. A direct message reaches the team only when one of its participants reports it. Several reports of one person on one item count once.
4. API parity: every action of a screen has its API route and its token ability.
5. The result reaches the reporter and the author through the account messages of #1480 (after #1393). The report slices work in the application first.

## Facts about `main` at `4dc69a89` that shape the design

Read in the repository, not run.

1. No report code exists. A search for a report model, a `reports` table or a report route in `app`, `routes` and `database` finds nothing.
2. The content policy tells people to write an email to report content: `resources/legal-templates/content-policy.md`, lines 35 to 46, with the four elements of a notice and the point of contact of articles 11 and 12 of the Digital Services Act. Line 33 promises: "When we remove your content or restrict your account, we tell you why, which rule applies, and how you can contest the decision." No code keeps that promise today.
3. The right "delete content" is `SpacePolicy::moderate` (`app/Policies/SpacePolicy.php`, lines 81 to 85): `CommunityRoles::allows(..., DeleteContent)` and the read of the space. The owner and the admins always have it (ADR 0017, point 4).
4. The ranks exist: `CommunityRoles::rankOf()` and `rankOfUser()` (`app/Support/CommunityRoles.php`, lines 127 to 149: owner 4, admin 3, moderator 2, member 1, 0 for a person who is not a member). `canActOn()` (line 155) needs `manage_members` and a lower rank.
5. A moderator deletes a post or a comment of another person with the marker rule of ADR 0050: `PostPolicy::delete` and `::deleteWithComments` (`app/Policies/PostPolicy.php`, lines 40 to 52), `CommentPolicy::delete` and `::deleteWithReplies` (`app/Policies/CommentPolicy.php`, lines 46 to 59), `DeletePost` (`app/Actions/Posts/DeletePost.php`, lines 27 to 63). A comment can belong to a post, a resource or an event (`CommentPolicy`, `subject()`).
6. A chat message is deleted as a marker (`app/Actions/Chat/DeleteChatMessage.php`, lines 20 to 44). A direct message is deleted by its author only: `ChatMessagePolicy::delete` (`app/Policies/ChatMessagePolicy.php`, lines 52 to 55) says that nobody moderates direct messages, as ADR 0028 point 3 does.
7. A resource is deleted by its curator, a manager of the spaces or a moderator of the space, with its comments by cascade (`app/Policies/CommunityResourcePolicy.php`, lines 41 to 44; `app/Actions/Resources/DeleteCommunityResource.php`, lines 20 to 34).
8. `RemoveCommunityMember` (`app/Actions/CommunityMembers/RemoveCommunityMember.php`, lines 28 to 46) checks `removeCommunityMember` and `canActOn`, calls `Community::removeUser` (`app/Models/Community.php`, lines 398 to 431: groups, tags, progress, answers, notifications, visits, group conversations), writes a join block and ends the live connections. The content of the member stays. API: `DELETE communities/{community}/members/{member}` (`routes/api.php`, line 315, `communities:write`).
9. Only participants read a conversation: `ConversationPolicy::view` (`app/Policies/ConversationPolicy.php`, lines 18 to 21). A group conversation whose last person leaves is deleted with its messages (ADR 0028, point 6).
10. The notification kinds: ten cases, none for reports (`app/Enums/KnowiiNotificationKind.php`, lines 9 to 41). The notification design plans row 20 "Report on content" (level 1, to the managers who can delete content) and row 21 "Result of a report" (level 0, to the reporter and the author), in slice 6, which is #1480 (notification design section 3, and 7.3 for the Care list).
11. A notification row points at its item through one nullable column per kind, with a check "exactly one" (ADR 0042, point 7; the latest check is written in `database/migrations/2026_11_18_100000_create_events_table.php`, lines 128 to 130).
12. The member export (`app/Actions/Users/ExportUser.php`, from line 93) holds what the member wrote and what is about them, never the words of others (lines 59 to 62). The community export (`app/Actions/Communities/ExportCommunity.php`, line 77) holds direct messages only with an option (line 108).
13. Retention periods live in `config/retention.php` (for example `event_answers_days`, line 44), the daily `retention:prune` (`routes/console.php`, line 12) applies them through `PruneExpiredData::prune()` (`app/Actions/Retention/PruneExpiredData.php`, line 53), and the policy shows them through placeholders (ADR 0030).
14. The token abilities are listed in `app/Providers/JetstreamServiceProvider.php`, lines 182 to 236; the default set reads only. Limiters are in `app/Providers/AppServiceProvider.php` (for example `comments`, line 564, `Constants::COMMENTS_PER_MINUTE`).
15. Where "Report" will sit: the member page has "Block" (`apps/knowii/src/Pages/Members/Show.tsx`, line 123); a chat message has inline "Edit" and "Delete" buttons (`apps/knowii/src/Components/Chat/ChatMessageItem.tsx`, lines 113 and 122); a conversation has a `DropdownMenu` (`apps/knowii/src/Components/Messages/ConversationView.tsx`, line 112); a comment has an inline "Edit" (`apps/knowii/src/Components/Comments/CommentSection.tsx`, line 577). `DropdownMenu` is in `apps/knowii/src/Components/ui/DropdownMenu.tsx`.
16. The settings page opens for owners, admins and moderators with `manage_spaces` only (ADR 0017, consequence 1): a moderator with only `delete_content` has no settings page.
17. No role of the platform is above the owner of a community: the operator acts through the contact address (`LEGAL_CONTACT_EMAIL`) and commands on the server, not through a screen.

## 1. The promise and the principles

### 1.1 The promise (what a member can read)

"If something in your community breaks the rules or the law, use Report. Only the team that can act on it sees your report, with your name. The author never learns who reported. A person decides, never a machine. You see the result in your account. If the team removes your content, you learn what, why, and how to contest it."

### 1.2 Principles (each has a yes or no test)

1. One click away, everywhere a member reads content of another person. Test: each of the six kinds shows "Report" to a member who is not its author.
2. The reporter stays hidden from the author. Test: as the author, read every page, API answer, export and message about a decided report: no name, username or cuid of a reporter.
3. Nobody judges a person of the same or a higher rank. Test: as a moderator, a report on the content of another moderator is in no list, count or answer.
4. A private message stays private unless a participant asks. Test: as a reviewer, no route reads a conversation; a case of a direct message shows only the reported message and the earlier messages of its two people.
5. Nothing happens to content before a person decides. Test: a reported post with 10 reports is visible and unmarked to every reader.
6. Every removal is explained. Test: every removal of content of another person (through the queue, or a direct delete after slice R5) gives the author a statement with the rule and the way to contest.
7. Data ends. Test: a case closed 181 days ago is gone, with its reports, by `retention:prune`.
8. API parity. Test: `OpenApiDocumentTest`, `BrunoCollectionTest` and `ApiTokenAbilitiesTest` pass with the new routes.
9. For everyone. Keyboard, screen reader, 360 px, both themes, no signal by colour alone. Test: section 12.

## 2. Scope

### 2.1 First version

1. "Report" on a post, a comment (of a post, a resource or an event), a chat message, a direct message, a resource and a member profile, with a reason from a short list and an optional text (section 3, decisions 2 to 5).
2. A queue per community for the people who may decide, with a count, the open and closed cases, and a page per case (section 6.4).
3. Decisions: keep, remove the content, remove the member from the community, or remove both (decision 9).
4. The reporter's list ("Your reports") and the author's list ("Decisions about your content") in the account, with the statement of reasons (decisions 12 and 13).
5. Limits, retention, exports, deletion rules, the policy words, the register lines (sections 9 to 11).
6. A statement for a direct delete by a moderator of the content of another person (slice R5, decision 15).

### 2.2 Later, and where each attaches

1. Deactivation or suspension of a member (#1395): a new value of the decision (`member_action`), with its duration in the statement (article 17(1)(d) of the Digital Services Act).
2. Word filters, report thresholds and approval of first posts (#1446): a case with the source `filter` instead of `report`, in the same queue; the statement then says that an automated tool found the content (article 17(3)(c)). A threshold reads the number of people on an open case.
3. Restrictions of chat or of direct messages for one member (#1447): a new value of `member_action`, with a duration.
4. Clear a profile field (#1696): a new value of `content_action` for a profile case (question 3).
5. A view for the operator across communities, and an in-app complaint against a decision (question 2).
6. Reports on events, pages and lessons (question 4): one item column each.

### 2.3 Never

1. Content hidden or marked by a count of reports alone.
2. The name of a reporter shown to the author, in any form.
3. A reviewer who reads a conversation of others beyond the window of section 5.3.
4. A switch that turns reports off for a community: the notice mechanism is a duty of the operator (section 11).
5. A second notification system: #1480 uses `Notify` and the levels of ADR 0042.

## 3. Decisions

Each decision has its reason and the option that was refused.

1. One case per reported item, and the reports of people in it. A table `moderation_cases` holds the item, the copy of the content, the state and the decision; a table `reports` holds one row per person who reported. The queue lists cases, not reports. Reason: the team decides once per item; the law sees two things (the notice of each person, article 16, and the decision with its statement, article 17), and two tables keep them apart. Refused: one table of reports with the decision copied on each row (the decision drifts between rows; a statement for the author has no single row); one case per report (the team decides the same item several times).
2. Six kinds: post, comment, chat message, direct message, resource, member profile. A comment of a post, of a resource and of an event is one kind: it is one table. Reason: they are the content that members write and other members read; pages and lessons are written by the team, events by the team by default (question 4). Refused: every kind of item now (more columns, cases that the move does not need).
3. Five reasons: "Spam", "Harassment or hate", "Against the rules of this community", "Against the law", "Something else". The issue comment proposed four (harassment, spam, against the rules, other). Reason: the law asks to separate illegal content (a notice of article 16, and the legal ground of article 17(3)(d)) from a breach of the rules (the contractual ground of article 17(3)(e)); five stays a short list. Refused: the four of the comment (no illegal ground); the eight rules of the content policy as reasons (a reporter does not need to know them; the reviewer picks the rule, decision 19).
4. The text is optional, up to 1 000 characters, and required for "Against the law" and "Something else". For "Against the law" the reporter also ticks "I believe that this report is correct and complete." Reason: article 16(2)(a) and (d) ask for an explanation and a statement of good faith in a notice of illegal content; "Something else" means nothing without a word. Refused: a required text for every reason (it slows the frequent case, spam).
5. One person counts once per case. A second report of the same person on the same open case changes nothing and answers "You reported this already". After a decision "keep", the same person can report the item again only when it changed after the decision. Reason: decided rule 3; a member cannot push a kept item back by clicking. Refused: a count of clicks; a block for good on a kept item (an edit can make it break the rules).
6. A reported item stays visible and unmarked for every reader until a person decides. The issue comment proposed a mark "in review". Reason: a public mark tells everyone, the author included, that someone complained, before anyone judged; it shames on an accusation, invites more reports, and lets a few reports mark any post. The team sees the case in its queue; that is enough. Refused: the mark of the comment; hiding after N reports (that is #1446, with its own rules).
7. The rank rule. A case reaches the people who may decide and who rank above its author: the owner sees cases on the content of admins, moderators, members and former members; an admin on the content of moderators, members and former members; a moderator on the content of members and former members. The rank is read at each read (a role change moves the case). A deleted account and a person who left have rank 0. The content of the owner cannot be decided inside the community: "Report" on it shows the address of the operator (section 6.2, point 7) and stores nothing. The issue comment said that content of admins and moderators cannot be reported. Reason: the brief asked for a simple rule for the team's content, and this one is the rule of member management (#1242) that the team knows already; a moderator who harasses can be reported. Refused: the comment's rule (a member harassed by a moderator has no recourse in the platform); every reviewer sees every case (a moderator judges a fellow moderator or an admin).
8. The people who decide are those with `delete_content` (the owner, the admins, the moderators with the right), and for a case in a space, only those who can read the space (`SpacePolicy::moderate`, rule 3 of the roles document). No new moderator right. Reason: removing content is what they already do (ADR 0017); the queue is that right with a list. Refused: a fifth moderator right "review reports" (a moderator who may review and may not remove, or the reverse, makes no sense).
9. The actions: "Keep it" (the content stays), "Remove the <kind>" (the existing delete with its marker rule of ADR 0050, and the box "Also delete the replies (N)" or "the comments (N)" where it exists), "Also remove <name> from the community" (the existing `RemoveCommunityMember`, only for a person who passes `removeCommunityMember` and `canActOn`), or both. A profile case has "Keep it" and "Remove <name> from the community" only. The removal of the member keeps their other content, as today. Reason: these exist and are tested; decided rule 2 puts deactivation after the launch. Refused: deactivate (#1395), restrict chat (#1447), a warning message (a direct message of the reviewer does it).
10. A direct message. Only a participant can see it, so only a participant can report it (decided rule 3). The case shows the reported message and, read at the time of the review, up to 5 earlier messages of the same conversation written by the author or by the reporter: the two people of the report. Messages of other participants of a group show as "A message of another participant", without text or name. No route lets a reviewer open the conversation. "Remove the message" deletes that one message as a marker, through the decision only: this amends ADR 0028 point 3 ("Nobody moderates direct messages"); the delete route of the conversation does not change. Reason: harassment in private is the case where a report matters most, and a message often needs the few lines before it; the two people of the report are the parties, the others did not ask. Refused: the whole conversation (the privacy of the others); the reported message alone (a threat can make sense only with the line before it); a window after the message (the reporter can report a later message too).
11. A copy of the content at the first report: the text (Markdown source, shown as plain text), the title of a post, the name, description and address of a resource, the profile fields that members could see at that time. Images are not copied. Reason: an author can edit after the report, and the team must judge what the reporters saw; a copy is also the record of what a removal removed, for a complaint. Refused: the live content only (an edit hides the evidence); a copy at each report (more copies of the same text); a copy of the images (files of a person kept longer than their post, for little gain).
12. The author learns a decision only when it acts on them: a removal of their content or of their membership gives a statement of reasons (section 11.3). "Keep" tells the author nothing. The statement never names a reporter or the person who decided ("the team of <community>"). Reason: article 17 asks for a statement on a restriction; telling the author of every report that came to nothing creates conflict and gives them nothing to do; a name of a reviewer invites pressure on one person. Refused: telling the author of each report; naming the reviewer.
13. The reporter learns: at once, that the report arrived (article 16(4)); later, the result for the item: "Removed", "Kept" or "No longer there", and for a profile "Removed from the community" or "Kept", with the way to contest (article 16(5)). The reporter never learns the rule chosen, the note to the author, who decided, or who else reported. Reason: the law asks for the decision on the item; the rest belongs to the author. Refused: no result for "Kept" (the law asks for the decision either way).
14. The people who decide see who reported. Reason: the issue asks it; a team must see when one person reports another again and again, and may need to ask. Refused: anonymous reports for the team (misuse is invisible; nobody can ask for detail).
15. A direct delete by a moderator of the content of another person (outside the queue) also gives the author a statement: the delete dialog asks for the rule, and the delete makes a case with the source `team`, already decided. Slice R5. Reason: article 17(2) says the statement applies "regardless of why or how" the restriction was imposed; the queue alone would leave the most frequent removal (spam) without one. Refused: a statement only through the queue.
16. A visitor and a person who is not a member report by the email address of the content policy (section 4 of it), which already holds the four elements of a notice. A public page shows "Report content" in its footer, linked to that section, for a reader who is not a member. Reason: article 16 is for "any individual or entity", and the email path exists; an in-app form without an account has no one to answer and no daily limit. Refused: an anonymous in-app form.
17. A reporter can withdraw their own report while the case is open. When the last report of an open case goes, the case and its copy are deleted at once. Reason: a click by mistake should not leave a record about a third person. Refused: no withdraw.
18. When the item goes before a decision (the author deleted it, a marker replaced it, the space, the conversation or the account went), the case closes as "No longer there" in the next `retention:prune`, its copy is cleared at once, and the reporters see that result. Reason: nothing is left to decide, and a copy of content that its author deleted should not outlive it without a decision. Refused: a hook in every delete path (many paths, cascades included; one nightly step sees them all, and the queue reads the state live in the meantime).
19. The reviewer picks the rule (the ground) for a removal: one of the rules of the content policy section 2 (illegal content, harassment and hate, sexual content involving minors, personal data of others, impersonation, spam, malware and phishing, content without the right to share it), or "a rule of this community". A note to the author is optional, up to 1 000 characters. The statement is built from these fields when it is read. Reason: article 17(3)(d) and (e) ask for the ground; a choice keeps it precise and comparable, the note makes it specific. Refused: free text only (no ground); a required note (spam needs none).
20. The queue is a page of the community, `/community/{slug}/reports`, in the community menu for the people who may decide, not in the settings. Reason: fact 16: a moderator with `delete_content` only has no settings page. Refused: a tab of the settings.
21. No setting turns reports off. Reason: the notice mechanism is a duty of the operator for every community (section 11). Refused: a switch per community.
22. Who decided is visible to the team only (the case and the closed list show the name). Reason: the team needs to know who did what; the author and the reporter do not (decision 12).

## 4. The data model

### 4.1 Table `moderation_cases`

Rules of `rules.md` "Data": `id`, `cuid`, timestamps, constrained keys.

| Field                                                                                  | Rule                                                                                                                  |
| -------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------- |
| `community_id`                                                                         | cascade                                                                                                               |
| `item_kind`                                                                            | `post`, `comment`, `chat_message`, `direct_message`, `resource`, `profile` (`KnowiiReportItemKind`)                   |
| `post_id`, `comment_id`, `chat_message_id`, `community_resource_id`, `profile_user_id` | nullable, `nullOnDelete`; at most one set (4.3). A direct message uses `chat_message_id`                              |
| `item_cuid`                                                                            | the cuid of the item (the cuid of the user for a profile), kept when the item goes                                    |
| `space_id`                                                                             | nullable, `nullOnDelete`: the space of the item, the scope of the read rule (null for a direct message and a profile) |
| `conversation_id`                                                                      | nullable, `nullOnDelete`: for a direct message, the scope of the context window                                       |
| `author_id`                                                                            | `users`, nullable, `nullOnDelete` ("Deleted member")                                                                  |
| `source`                                                                               | `report`, or `team` for a direct delete (decision 15); later `filter` (#1446)                                         |
| `status`                                                                               | `open`, `decided`, `gone`                                                                                             |
| `content_title`, `content_copy`, `content_copied_at`                                   | the copy of decision 11; cleared when the case closes as `gone`                                                       |
| `content_action`                                                                       | null while open; `kept`, `removed`, `removed_with_replies`                                                            |
| `member_removed`                                                                       | boolean, false by default                                                                                             |
| `ground`                                                                               | `KnowiiModerationGround`, required when something is removed (decision 19)                                            |
| `note`                                                                                 | text up to `Constants::MODERATION_NOTE_MAX_LENGTH` (1 000), nullable, shown to the author                             |
| `decided_by`                                                                           | `users`, nullable, `nullOnDelete`                                                                                     |
| `decided_at`, `closed_at`                                                              | `closed_at` is set for `decided` and `gone`; the retention counts from it                                             |

1. A partial unique index on `(community_id, item_kind, item_cuid)` where `status = 'open'`: one open case per item.
2. Indexes: `(community_id, status, created_at)` for the queue; `(author_id, status)` for "Decisions about your content".
3. A model docblock, `ModerationCaseResource` with `#[UseResource]`; the cut for the author is the alternate view `ModerationDecisionResource` (rules.md rule 6). The copy is a large field (`->withLargeFields()`).

### 4.2 Table `reports`

| Field                | Rule                                                                                                                   |
| -------------------- | ---------------------------------------------------------------------------------------------------------------------- |
| `community_id`       | cascade                                                                                                                |
| `moderation_case_id` | cascade                                                                                                                |
| `reporter_id`        | `users`, nullable, `nullOnDelete` ("Deleted member")                                                                   |
| `reason`             | `spam`, `harassment`, `rules`, `illegal`, `other` (`KnowiiReportReason`)                                               |
| `text`               | up to `Constants::REPORT_TEXT_MAX_LENGTH` (1 000), nullable; several lines of plain text (`PlainText::clean`, rule 13) |
| `good_faith`         | boolean; true is required with `illegal`                                                                               |

1. A unique index on `(moderation_case_id, reporter_id)`: decision 5.
2. An index on `(reporter_id, created_at)` for "Your reports" and the daily limit.
3. `ReportResource` with `#[UseResource]`; the reporter is an `AuthorResource` for the team only.

### 4.3 The item columns and ADR 0014

ADR 0014 asks for "exactly one" item column. Here the item can go while the case must stay (a decided case keeps its record, decision 18), so the check is `num_nonnulls(post_id, comment_id, chat_message_id, community_resource_id, profile_user_id) <= 1`, and `item_kind` with `item_cuid` say what the item was. The ADR of slice R1 records this exception and its reason. A check also ties `item_kind` to its column while the column is set.

### 4.4 Enums and constants

1. `KnowiiReportItemKind`, `KnowiiReportReason`, `KnowiiModerationCaseStatus`, `KnowiiModerationContentAction`, `KnowiiModerationGround` (`policy_illegal`, `policy_harassment`, `policy_minors`, `policy_personal_data`, `policy_impersonation`, `policy_spam`, `policy_malware`, `policy_rights`, `community_rules`), `KnowiiModerationSource`, mirrored in `libs/common` with their labels.
2. `Constants::REPORT_TEXT_MAX_LENGTH` (1 000), `MODERATION_NOTE_MAX_LENGTH` (1 000), `REPORTS_PER_DAY` (10), `REPORTS_PER_MINUTE` (5), `REPORT_MESSAGE_CONTEXT` (5), mirrored in `constants.ts` (rules.md, Data rule 6).
3. Actions behind contracts (ADR 0006): `ReportContent`, `WithdrawReport`, `DecideModerationCase`, and `CloseGoneModerationCases` as a step of `retention:prune`.

## 5. Rules of access

### 5.1 Who can do what

"Decider" means a person with `delete_content` who ranks above the author (decision 7) and, for an item of a space, can read the space.

| Ability                                                     | Policy                                           | Owner       | Admin        | Moderator                      | Member       | Outsider            | Visitor    |
| ----------------------------------------------------------- | ------------------------------------------------ | ----------- | ------------ | ------------------------------ | ------------ | ------------------- | ---------- |
| Report an item that one can read, not one's own             | `ReportPolicy::create`                           | yes         | yes          | yes                            | yes          | email only          | email only |
| Report a direct message                                     | `ReportPolicy::create` (a participant)           | participant | participant  | participant                    | participant  | no                  | no         |
| Report the content of the owner                             | none: the address of the operator                | no          | the operator | the operator                   | the operator | email only          | email only |
| Withdraw one's own open report                              | `ReportPolicy::delete`                           | own         | own          | own                            | own          | no                  | no         |
| Read one's own reports and their results                    | own rows                                         | yes         | yes          | yes                            | yes          | own (former member) | no         |
| Read the decisions about one's own content or membership    | own rows (`author_id`)                           | yes         | yes          | yes                            | yes          | own (former member) | no         |
| See the queue and its count                                 | `ModerationCasePolicy::viewAny`                  | yes         | yes          | `delete_content`               | no           | no                  | no         |
| Read a case: the copy, the author, the reporters, the texts | `ModerationCasePolicy::view`                     | ranks above | ranks above  | `delete_content`, members only | no           | no                  | no         |
| Read the context window of a direct message                 | `ModerationCasePolicy::view`                     | ranks above | ranks above  | `delete_content`, members only | no           | no                  | no         |
| Keep, or remove the content                                 | `ModerationCasePolicy::decide`                   | ranks above | ranks above  | `delete_content`, members only | no           | no                  | no         |
| Remove the member from a case                               | `decide` and `removeCommunityMember`, `canActOn` | yes         | yes          | `manage_members` too           | no           | no                  | no         |
| See who decided                                             | `ModerationCasePolicy::view`                     | yes         | yes          | yes                            | no           | no                  | no         |

1. "Members only" in the moderator column: a moderator decides on cases whose author has rank 1 or 0 (a member, a former member, a deleted account).
2. "Ranks above": the owner decides on every author but themself; an admin on moderators, members and former members.
3. A person who may not read a case gets 404 from every route of the case, the same answer as a case that does not exist (ADR 0011, point 10). The count and the lists never hold it.
4. A person who may not read the item gets 404 on `POST .../reports`, the same answer as an item that does not exist ("What an answer tells" in the roles document).
5. The rank is read at each request. When the author becomes a moderator, a moderator no longer sees the case; when they leave, every decider does.
6. Blocks change nothing: a member who blocked a person can report them, and a blocked person can report. A report tells nobody about a block.

### 5.2 Who learns what

| Person                     | Learns                                                                                                        | Never learns                                                                |
| -------------------------- | ------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------- |
| Reporter                   | the report arrived; the result of the item (decision 13); the way to contest                                  | the rule, the note, who decided, who else reported, how many reported       |
| Author                     | a statement when their content or membership is removed (11.3), with the copy of their content                | that a report exists before a decision; who reported; who decided; a "keep" |
| Decider                    | the copy, the current content, the author, every reporter with reason and text, earlier decisions on the item | the conversation beyond the window of decision 10                           |
| Other members and visitors | nothing; a removed item shows the usual marker of ADR 0043 and 0050                                           | anything about the case                                                     |

### 5.3 The window of a direct message

1. The 5 messages that come right before the reported one in the conversation, by creation order, among those written by the author or by the reporter. A message of another participant in that span shows as "A message of another participant", with no text and no name, and does not count in the 5.
2. Read when the case is read, as the messages are now: a deleted one shows as "This message was deleted".
3. A reporter who left the conversation or the community still counts as one of the two people; the window does not change.
4. No message after the reported one. No reaction, no read marker, no name of the conversation.

## 6. Screens

### 6.1 Where "Report" sits

Shown to a member of the community who is not the author, on an item that is not a marker and not the line "left the conversation". The label names the kind: "Report this post".

1. A post: in a menu "More actions" next to the title of the post page (`DropdownMenu`), and in the menu of a post card in the list.
2. A comment: a menu "More actions for the comment by <name>" at the end of the row of its actions.
3. A chat message: a menu "More actions for the message by <name>" at the end of the actions of the message; also in a thread.
4. A direct message: the same menu in the conversation.
5. A resource: in the menu of the resource page and of its card.
6. A member profile: a button "Report" after "Block" on the member page (`Pages/Members/Show.tsx`).
7. A reader who is not a member of a public space: no button; the footer of the page has "Report content", a link to the section "How to report content" of the content policy.

### 6.2 The dialog

1. A `Dialog` with the title "Report this <kind>". First line: "Only the team of <community> sees your report, with your name. <Author> is not told who reported."
2. A radio group "Why are you reporting this?" with the five reasons, each with one line of help: "Spam" (advertising, repeated messages, links nobody asked for); "Harassment or hate" (it attacks or threatens a person or a group); "Against the rules of this community"; "Against the law"; "Something else".
3. A text field "What should the team know?" with its count of characters. Optional; for "Against the law" and "Something else" its label becomes "What is wrong? (required)".
4. For "Against the law": the box "I believe that this report is correct and complete." (required), and the line "You can also tell <operator>, who runs this platform: <contact>."
5. For a direct message: "The team will see this message and up to 5 earlier messages that you or <author> wrote in this conversation. They will not see the rest."
6. Buttons "Send report" and "Cancel" (a `DialogCloseButton`; with text typed, "Discard your text?", rules.md Front-end rule 11).
7. On the content of the owner the dialog holds no form: "<Name> runs this community, so its team cannot decide on what they write. To report it, write to <operator>, who runs this platform: <contact>." and "Close".
8. After success the dialog closes, the focus returns to the button that opened the menu, and a status says: "Thanks. The team of <community> will look at it. You can follow it in Your reports." with a link.
9. Already reported: the same status with "You reported this already."
10. Errors: next to the field, `role="alert"`, focus stays. The daily limit: "You sent many reports today. You can send more tomorrow, or write to <contact>." An item that is gone: "This <kind> is no longer there."

### 6.3 "Your reports" (account)

1. A page `/user/reports` in the user menu, with two links "Reports you sent" and "Decisions about your content" (`aria-current="page"`).
2. "Reports you sent": a list, newest first: the kind and a link to the item while it exists, the community, the date, the reason, the state ("Open", "Removed", "Kept", "No longer there"; for a profile "Removed from the community"). An open report has "Withdraw" (a question first: "Withdraw your report?"). Empty: "You have not reported anything."
3. "Decisions about your content": the statement of 11.3 for each decision, newest first, with the copy of the content shown as plain text under "What was removed". Empty: "No decision about your content."

### 6.4 The queue (for the people who decide)

1. The community menu shows "Reports" with the count of open cases that the person may decide, as text ("Reports, 3 open"). No count, no entry for others.
2. The page `/community/{slug}/reports` (`moderation-cases.index`): the `h1` "Reports", links "Open" and "Closed" (`aria-current`). Open cases oldest first; closed cases newest first, 20 per page, "Load older".
3. A line: the kind and the place ("Post in <space>", "Direct message", "Profile"), the author, the first 200 characters of the copy as plain text, "3 people reported" (the count of reports of the case), the reasons as words, the age ("2 days ago", with the full date as visually hidden text). A closed line adds the result and who decided.
4. Empty "Open": "No open reports. When a member reports something you can act on, it shows here." Empty "Closed": "No decision yet."
5. The case page `/community/{slug}/reports/{caseCuid}`: the `h1` "Report on a <kind> by <author>"; then "The content" (the copy, labelled "As reported on <date>"; when the item changed since: "Changed since the report" and "Open the current version"; for a direct message the window of 5.3, the reported message labelled "Reported message"); "Reports" (each reporter's name linked to the member page, the reason, the text, the date); "Earlier decisions on this item" when they exist; then the decision form.
6. The decision form: a radio group "What do you do?" with "Keep it" and "Remove the <kind>"; with "Remove", the box "Also delete the replies (N)" or "Also delete the comments (N)" where ADR 0050 offers it, and the required select "Which rule does it break?" (decision 19); the box "Also remove <name> from the community" for a person who may; the field "Note to <author> (they see it)". "Save decision". A removal of the member asks first: "Remove <name> from <community>? They lose access to it and cannot join again by themselves. What they wrote stays."
7. After the save: the state line "Removed by <name> on <date>" gets the focus, and a link "Next open report" when one exists.
8. A case that is gone: "This <kind> is no longer there. The report closes by itself." and no form.
9. Errors: another person decided first (409): "<Name> decided already: <result>." and the page loads the case again. The right is gone (403 or 404): "You can no longer decide on this report." A line under a hint: "A threat to the life or safety of a person: write to <contact> at once." (section 11.1, article 18).
10. The count and the open list follow live updates (8.3).

## 7. Notifications

### 7.1 In the application first (slices R1 to R5)

1. Deciders: the count in the community menu (6.4, point 1), live.
2. Reporter: the status after the send (article 16(4)), and the state in "Your reports".
3. Author: the statement in "Decisions about your content". The marker of a removed post or comment shows to its author only: "Removed by the team of <community>. See why", linked to the statement.
4. No line in the bell before #1480: the notification design gives these kinds to slice 6.

### 7.2 What #1480 adds

1. Kind 20 `report_new` (level 1, "Needs you") to each decider of a case, at once, when a case opens and when a new person reports on it. One open row per decider and case (bundling of ADR 0042, point 15); the line says the reason and the place ("Report: Harassment or hate in <space>", "Report: Spam in a direct message"), never an excerpt and never a name of a reporter. "Why did I get this?": "You moderate <community>."
2. Kind 21 `report_result` (level 0, "Account") to each reporter when the case is decided or gone, and to the author on a removal of content or membership. The line: "Your report was handled: Removed" for a reporter; "Your <kind> in <community> was removed. See why" for an author.
3. The item column `notifications.moderation_case_id` (cascade) and the check of ADR 0042 point 7 with one more column.
4. The read-time access check of ADR 0042 point 19 does not hold for a level 0 row of a former member: a removed member must still read their statement. #1480 gives level 0 rows the rule "the recipient is the reporter or the author of the case", not the membership.
5. The rows are pruned with the case (cascade) and when a decider loses the right (the prune job of ADR 0042 point 23 runs on a role or right change).
6. The Care list (notification design 7.3) shows "Reports" with the same count and links to the queue; the care mail counts open cases.
7. Email with #1393: kind 20 at once for deciders; kind 21 always (level 0, legal duty, no stop link). The check at the last moment of a mail (notification design 6.2, point 5: "under an open report"; 6.8, point 8: "reported content is not sent") reads `ModerationCases::hasOpenCase()` that slice R1 provides.

## 8. The API

Routes under `/api/v1` (`app/ApiRoutes.php`; ADR 0011). Constants in `ApiRoutes.php` and `libs/common/src/lib/constants.ts`.

### 8.1 Routes

| Method and path                                                 | What                                                                                                                                   | Ability                                                           | Limiter   |
| --------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------- | --------- |
| `POST communities/{community}/reports`                          | report: `item_kind`, `item_cuid`, `reason`, `text`, `good_faith`. 201 with the report; 200 with the existing one when already reported | `reports:write`                                                   | `reports` |
| `DELETE communities/{community}/reports/{report}`               | withdraw one's own open report (204)                                                                                                   | `reports:write`                                                   | `api`     |
| `GET user/reports`                                              | the reports of the person, every community, `limit` and `offset`                                                                       | `reports:read`                                                    | `api`     |
| `GET user/moderation-decisions`                                 | the decisions about the person's content or membership (the statement fields and the copy)                                             | `reports:read`                                                    | `api`     |
| `GET communities/{community}/moderation-cases`                  | the queue: `status` `open` or `closed`, `itemKind`, `limit`, `offset`                                                                  | `moderation:read`                                                 | `api`     |
| `GET communities/{community}/moderation-cases/count`            | the open cases that the person may decide                                                                                              | `moderation:read`                                                 | `api`     |
| `GET communities/{community}/moderation-cases/{case}`           | one case: the copy, the current item, the reports, the window of 5.3, earlier decisions                                                | `moderation:read`                                                 | `api`     |
| `POST communities/{community}/moderation-cases/{case}/decision` | `content_action` (`kept`, `removed`), `delete_replies`, `remove_member`, `ground`, `note`. 200 with the case; 409 when decided already | `moderation:write`; with `remove_member` also `communities:write` | `api`     |

1. `communities:write` is the ability of the removal route of a member (fact 8): the decision does not open a second way around it.
2. Slice R5 adds `ground` and `note` to the bodies of the existing `DELETE` routes of posts, comments, chat messages and resources, for a person who deletes the content of another person.
3. The resources cut by reader: a reporter never gets `reporters`, `decided_by`, `ground` or `note`; an author never gets `reporters` or `decided_by`. A test scans every answer for the cuid of a reporter as the author.

### 8.2 Token abilities (ADR 0022)

1. `reports:read` and `reports:write`, not in the default set: a token that reads posts does not send reports in the name of a member.
2. `moderation:read` and `moderation:write`, not in the default set: they read personal data of reporters and authors.
3. Listed in `JetstreamServiceProvider`, `API_TOKEN_PERMISSIONS` and `documentation/api/README.md`. Every route has a Bruno request, OpenAPI text and Pest tests.

### 8.3 Real time

1. `ModerationCasesChanged` on the private channel `user.{cuid}` of each decider of the case, with the cuid of the community only (ADR 0075, point 5), queued on `broadcasts`, when a case opens, gets a report, is decided or closes. The count and the open list load again.
2. Nothing on a community or space channel: members must not learn that a case exists.
3. A builder in `LiveUpdatePayloadsTest`.

## 9. Limits

Product rules, constants in `App\Constants`.

1. A member sends at most 10 reports a day in one community (a day is the last 24 hours, counted from `reports`), and 5 a minute (limiter `reports`).
2. One report per person on an open case (decision 5). After "Keep", a new report of the same person only when the item changed after the decision.
3. The text of a report and the note of a decision hold up to 1 000 characters.
4. Nobody reports their own content, a marker, the line "left the conversation", or the profile of a person who is not a member of the community.
5. The deciders see how many people reported, never a count on the item for others.

## 10. Privacy and data

### 10.1 What is stored, for how long

Each row needs an entry in `config/retention.php`, a step of `retention:prune` with a test, an update of `RetentionTest`, a placeholder in the policy, a line in the register of processing and the exports (rules.md, Data rules 8 and 10).

| Data                                                                  | Why                                                         | Kept                                                                                                                    |
| --------------------------------------------------------------------- | ----------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------- |
| An open case: the item, the author, the copy                          | The team decides on what was reported                       | Until a decision, or until the item goes (decision 18)                                                                  |
| A report: the reporter, the reason, the text, the date                | The notice, the answer to the reporter, misuse              | With its case                                                                                                           |
| A decided case: the action, the rule, the note, who decided, the copy | The statement to the author, a complaint, a duty to the law | `retention.reports_days`: 180 days after the decision (new key `RETENTION_REPORTS_DAYS`), then deleted with its reports |
| A case closed as gone                                                 | The answer to the reporters                                 | The copy is cleared when it closes; the case and its reports are deleted 180 days later (same key)                      |
| A withdrawn report                                                    | none                                                        | Deleted at once; the case too when it was the last one                                                                  |

1. 180 days: the six months of a complaint in article 20(1) of the Digital Services Act. That article does not bind a small operator (section 11), but it is the period that the law gives a person to contest, and the statement promises a way to contest.
2. An open case has no period: it waits for a person. The queue shows its age.
3. Not stored: who opened a case or the queue, a score of a member, a count of reports per author outside the cases.

### 10.2 Deletion

1. The account of a reporter is deleted: `reporter_id` becomes null ("Deleted member"), and `DeleteUser` clears the `text` of their reports in the same transaction; the reason stays, so an open case keeps its ground.
2. The account of an author is deleted: `author_id` becomes null. With "Also delete my posts, comments and messages" (ADR 0043), the items go or become markers, and the open cases close as gone at night (copy cleared). Without it, the items stay and the cases go on. A decided case keeps its copy until its period ends: the copy is the record of a decision and is needed for a complaint or for the authorities (article 18).
3. A member leaves or is removed: their reports and the cases about them stay (the item stays in the community). They keep "Your reports" and "Decisions about your content", which are of the account.
4. The content goes: decision 18. The community goes: its cases and reports go (cascade).
5. A member who becomes a decider does not see cases about themself or about a person of the same or a higher rank (decision 7).

### 10.3 The exports

1. The member export gets `reports.json`: "reports you sent" (the community, the kind and cuid of the item, the reason, your text, the dates, the state) and "decisions about your content and membership" (the community, the kind and cuid, the action, the rule, the note, the date, the copy of your content). It never holds a reporter, a text of a reporter or the person who decided.
2. The README of the export says under "Left out": "Reports about your content that the team has not decided yet, and who reported: they are about the people who reported, and are kept from you to protect them (GDPR article 15(4))."
3. The community export gets `moderation.json`: the cases (kind and cuid of the item, author cuid, state, action, rule, note, who decided, the dates, the copy) and their reports (reporter cuid, reason, text, date). A case of a direct message is in it only with the option of direct messages (fact 12), like the messages themselves.

### 10.4 Third parties

None new. The email of #1393 uses the existing provider.

## 11. The legal part

### 11.1 The Digital Services Act and this platform

The source is the official text of Regulation (EU) 2022/2065, as published by the Publications Office of the European Union (the same text as on EUR-Lex). Each operator of an instance is the provider; the duties below fall on it, and the platform gives it the tools.

What the platform is:

1. A hosting service (article 3(g)(iii)): it stores what members send.
2. An online platform (article 3(i)) where it disseminates to the public (article 3(k)): a public space of a community. Recital 14: information behind an admission with "a human decision or selection" is not disseminated to the public, and private messaging between a finite number of persons is outside the definition of an online platform. A community by invitation and the direct messages are hosting without being an online platform; a public space or an open community is an online platform. This design treats every report the same way.

What applies to every operator (section 2 of chapter III, hosting services):

3. Article 16, notice and action. A mechanism, easy to use and electronic, for anyone (16(1)); it helps a notice hold an explanation, the exact location, a name and address, and a statement of good faith (16(2)); a confirmation of receipt when the notifier gave a contact (16(4)); the decision to the notifier, with the redress (16(5)); a timely, diligent, non-arbitrary and objective processing, and a word on automated means if used (16(6)). Here: the in-app report (decisions 3 and 4) and the email path of the content policy for anyone (decision 16); the confirmation on screen; the result in "Your reports" and with #1480; a person decides, and the result says so.
4. Article 17, statement of reasons. For a removal or a restriction of visibility, a suspension or end of the service or of the account, on the ground of illegality or of the terms (17(1)), when the contact is known (17(2), first subparagraph), "regardless of why or how it was imposed". The content of 17(3): what was done and its scope and duration; the facts, and whether a notice or the provider's own initiative started it; automated means; the legal or the contractual ground with an explanation; the redress. Here: section 11.3, for the queue and, with slice R5, for a direct delete. The identity of the notifier is given "where strictly necessary" (17(3)(b)): this design never gives it.
5. Article 18, suspicion of a criminal offence that threatens the life or safety of a person: the operator informs the police or the judicial authorities at once. Here: the line on the case page (6.4, point 9) sends the team to the operator, and the content policy says it.
6. Article 14, terms and conditions (every intermediary service): the content policy describes the moderation, its procedures, the human review and the complaints, in plain words (11.4). Articles 11 and 12, the points of contact, exist already (fact 2).

What does not apply to a micro or small enterprise (Commission Recommendation 2003/361/EC: fewer than 50 persons and a turnover or balance sheet of 10 million euros at most), unless it is a very large online platform:

7. Article 15(1), the yearly transparency report (15(2) exempts it). The tables of this design hold what such a report counts (notices by reason, actions by ground, median time to decide), so an operator that is not small can produce it.
8. Section 3 of chapter III, articles 20 to 28 (article 19(1)), except article 24(3) (the number of active recipients, on request of the coordinator or the Commission). That removes the duty of an internal complaint-handling system (article 20), out-of-court settlement (21), trusted flaggers (22), the suspension for misuse (23), and the transparency of article 24(1), (2) and (5). The exemption holds 12 more months after a provider stops being small (article 19(1), second subparagraph).
9. The hosted instance of the move is run by a small company: points 7 and 8 hold for it. An operator that is not small has the duties of section 3 for its public spaces; this design does not cover them all (an internal complaint system, misuse suspensions), and `SELF_HOSTING.md` says so in one line.

### 11.2 Proposed words of the content policy

To replace sections 3 and 4 of `resources/legal-templates/content-policy.md` and of `deploy/knowii.net/legal/content-policy.md`. A proposal: the owner reads all legal words once before the first deployment.

"## 3. How moderation works

The team of each community (its owner, its administrators and its moderators) acts first: they can remove content and remove members from their community. The owner decides who is in the team. A person of the team decides on content written by people of a lower role: a moderator on the content of members, an administrator on the content of moderators and members, the owner on everything but their own content. {{operator}} acts on reports of illegal content and on content that breaks this policy, in every community, and on the content of the owner of a community.

A person always decides. We do not use automated tools to remove content.

When the team or {{operator}} removes your content or removes you from a community because it breaks this policy, the rules of the community or the law, you get a statement in your account: what was removed, which rule applies, whether a report or the team itself started it, and how you can contest the decision. We never tell you who reported your content.

If you think a decision is wrong, write to [{{contact}}](mailto:{{contact}}) within six months. You can also go to a court.

When content shows a threat to the life or safety of a person, we tell the police.

## 4. How to report content

If you are a member of the community, use "Report" on a post, a comment, a chat message, a direct message, a resource or a member profile. Choose a reason and, if you want, add a few words. For content that you think is illegal, say why, and confirm that your report is correct and complete. Only the people of the team who can decide on that content see your report, with your name. The author is never told who reported. You see at once that we received it, and later what was decided, in "Your reports". You can send a limited number of reports each day.

A direct message is seen by its participants only. When you report one, the team sees that message and up to five earlier messages that you or its author wrote in the conversation, and nothing else.

Content of the owner of a community, and any content when you are not a member: write to [{{contact}}](mailto:{{contact}}) with: [the four points of today, unchanged].

[the paragraph of today on the confirmation, the decision and the points of contact, unchanged]"

### 11.3 The statement of reasons (the words that the author reads)

Built at read time from the case, in "Decisions about your content" and, with #1480, in the account message and its email:

1. "On <date>, the team of <community> removed your <kind> <"title" or the first words>." Or: "removed you from <community>."
2. "It breaks: <the rule of the content policy, by name> / a rule of this community." Then the note of the team, when there is one.
3. "This started with a report of a member." Or: "The team found it." (slice R5). "A person of the team decided. No automated tool was used."
4. "It is removed everywhere on the platform, for good." For a removal from the community: "You cannot join it again by yourself. The team can let you back."
5. "If you think this is wrong, write to <contact> within six months. You can also go to a court."
6. Below: "What was removed", the copy of the content as plain text.

### 11.4 Proposed words of the privacy policy

For `resources/legal-templates/policy.md` and `deploy/knowii.net/legal/policy.md`. A proposal, as 11.2.

1. Section 2, item 3, add: "the reports that you send (the item, the reason, your text and the date), and the decisions of the team of a community about your content or your membership, with the rule and the note of the team;".
2. Section 2, item 7, add: "When a member reports your content or your profile, we keep the report, with a copy of the reported content as it was then (its text, not its images), until the team decides, and then for the period below."
3. Section 3, add: "To receive reports of content, to let the team of a community decide on them, and to tell you the decision: our legal duty under the Digital Services Act (art. 6(1)(c)), and the legitimate interest of the community and its members in a safe place (art. 6(1)(f))."
4. Section 4, add: "A report is seen by the people of the team of the community who can decide on that content: the owner, the administrators, and the moderators who may delete content, for the content of members; the owner and the administrators for the content of moderators; the owner for the content of administrators. They see who sent it. The author never learns who reported. For a direct message, they see the reported message and up to five earlier messages of the two people of the report, and nothing else of the conversation."
5. Section 5, add: "Reports and decisions: while a report waits for a decision; then {{retention.reports}} after the decision. When the reported content goes before a decision, its copy is deleted at once, and the report {{retention.reports}} later. When you delete your account, the text of your reports is deleted; a decision about your content stays until its period ends, because you or the authorities may need it."
6. Section 8, add: "Your data export holds the reports that you sent and the decisions about your content. It does not hold reports about your content that are not decided yet, nor who reported: that protects the people who reported."

### 11.5 Proposed lines of the register of processing

The register is kept by the operator, outside the repository. Proposed line:

1. Name: "Reports of content and moderation decisions".
2. Controller: the operator, for the notice and the statement of the Digital Services Act; the owner of each community decides on its own rules (data processing agreement).
3. Purposes: receive notices; let the team of the community decide; tell the reporter and the author; answer a complaint or an authority.
4. Legal bases: GDPR article 6(1)(c) (Regulation (EU) 2022/2065, articles 16 to 18) and 6(1)(f).
5. People: reporters, authors of reported content, members of the team who decide.
6. Data: account identifiers of the reporter and the author, the reason, the text of the report, a statement of good faith, a copy of the reported text and of the profile fields that members could see, the decision, the rule, the note, who decided, the dates.
7. Recipients: the people of the team who rank above the author and may delete content; the author (the decision, not the reporter); the reporter (the result); the mail provider for the result emails (#1393); the authorities when the law asks.
8. Transfers: as the list of sub-processors.
9. Periods: open cases until a decision; `retention.reports_days` (180 days) after a decision or after the content went; the copy cleared at once when the content goes before a decision; everything with the community.
10. Security: access by role and rank, checked on the server at each read; no text of content in notifications or live updates; logs with identifiers only.

## 12. Accessibility

1. Each "More actions" menu is a `DropdownMenu` with a label that names the item ("More actions for the comment by Ana"): one tab stop, arrow keys, Escape, focus back on its button.
2. The dialog: a `Dialog`, its title is its name, the reasons are native radios in a `fieldset` with the legend "Why are you reporting this?", each help line tied by `aria-describedby`. A required field says "required" in its label, not by colour or a star alone. Errors are `role="alert"` next to the control; focus stays. "Send report" uses `loading` (rules.md Front-end rule 12).
3. The status after the send is a polite status region, and the link "Your reports" is reachable after it.
4. The queue: a real list; each line is a list item with a heading link; states ("Open", "Removed", "Kept", "No longer there") are words. The count in the menu is text with the number ("Reports, 3 open"). A live change of the count updates the text; it is not announced on every change.
5. The case page: one `h1`, sections with `h2`; the reported message of a direct message is marked by the words "Reported message", not by colour. The decision form uses a `fieldset` per group; the confirm of a removal of the member is a `Dialog`. After the save, focus goes to the state line.
6. 360 px: one column, the decision form under the content; targets of 44 px for links outside text; 400% zoom; both themes; forced colours.
7. Release test of each screen slice: axe in the Vitest tests of the dialog, the queue, the case page and "Your reports"; a written keyboard script (open the menu, report, withdraw, open the queue, decide each way); NVDA with a desktop browser and VoiceOver on a phone (notification design 9.11).

## 13. The slices

Server first, then screens. Each slice is one pull request, with the definition of done of `rules.md`.

1. R1, "A member reports" (server, L). Scope: the ADR (cases and reports, the exception of 4.3, the amendment of ADR 0028 point 3); the two tables, models, enums, constants and their mirrors; `ReportPolicy`; `ReportContent` (the item by kind and cuid, the read check with the 404 rule, own item and marker refused, the owner's content refused with 422 and the operator's address, decision 5, the daily limit, the copy, the open case), `WithdrawReport`; `POST` and `DELETE .../reports`, `GET user/reports`; abilities `reports:read` and `reports:write`; limiter `reports`; `retention.reports_days` with `SELF_HOSTING.md` and `.env.example`; the steps of `retention:prune` (close gone cases and clear their copy, delete closed cases after the period); `DeleteUser` clears the texts; the member export and the community export; `ModerationCases::hasOpenCase()`; the policy words of 11.2 and 11.4 with the placeholder; the roles document. Tests: Pest per kind (a reader who cannot read the item gets 404, a non-participant of a conversation gets 404, own item 422, the owner's content 422, the second report 200 with no change, after "kept" refused unless the item changed, the daily limit, the copy, a withdraw that deletes the case), `RetentionTest`, `PlainTextFieldsTest`, the exports, the deletion, `PolicyTest` rows, OpenAPI, Bruno, `ApiTokenAbilitiesTest`.
2. R2, "The team decides" (server, L). Scope: `ModerationCasePolicy` (`viewAny`, `view`, `decide`) with the rank rule and the space rule; `DecideModerationCase` (locks the case, 409 when not open, keep, remove through `DeletePost`, `DeleteComment`, `DeleteChatMessage` and `DeleteCommunityResource` with their options, the removal of one direct message through the case, `RemoveCommunityMember` for `remove_member`, the ground required for a removal); the window of 5.3; the four routes of the queue and `GET user/moderation-decisions`; abilities `moderation:read` and `moderation:write`; `ModerationCasesChanged`; the resources cut by reader. Tests: the rank matrix (owner, admin, moderator with and without the right, on each rank of author, a former member, a deleted account), a `groups` space that the moderator cannot read, the window (a third participant's message shows no text, nothing after the reported message), two deciders at once (one 409), `remove_member` without `manage_members` (403) and with a token without `communities:write` (403), the author's answer holds no reporter cuid, `LiveUpdatePayloadsTest`.
3. R3, "Report from the screen" (screens, M). Scope: the menus and the button of 6.1 on the six kinds, the footer link for readers who are not members, the dialog of 6.2 with its variants, "Your reports" with both lists and the withdraw, the note on the author's marker (7.1, point 3). Tests: Vitest with axe per component, the keyboard script, the release test of section 12.
4. R4, "The queue" (screens, M). Scope: the menu entry with its live count, the queue page, the case page, the decision form, the confirm of a removal of a member, the states and errors of 6.4. Tests: Vitest with axe, the keyboard script, the release test.
5. R5, "Every removal is explained" (server and screens, S). Scope: `ground` and `note` on the existing delete routes for a person who deletes the content of another person; the delete makes a decided case with the source `team` and the copy; the delete dialogs of a moderator get the rule select and the note; the statement says "The team found it". Tests: Pest for each delete route (the author's own delete makes no case; a moderator's delete without `ground` is a 400), Vitest of the dialogs.
6. Then #1480 (not a slice of this design): kinds 20 and 21, `notifications.moderation_case_id`, the level 0 rule of 7.2 point 4, the Care list part, and with #1393 the emails.

Order: R1, R2, then R3 and R4 in either order, then R5. R1 and R3 alone already give a working report with "Your reports"; R2 and R4 give the queue; #1480 must land before the move so that the statement reaches the author without a visit to the page.

## 14. Questions for the owner

1. Should a report with the reason "Against the law" also reach the operator (one mail to the contact address with the link and the case cuid, no text and no name)? Recommended: not in 1.0; the dialog shows the operator's address, and on the instance of the move the operator is also the owner of the community.
2. Should 1.0 have a button "Contest this decision" on a statement, which opens a case for the owner of the community? Recommended: not in 1.0; the statement gives the contact address, which the law accepts for a small operator, and the button comes later.
3. Should "Clear a profile field" (#1696) join 1.0, so that a profile case can do more than keep or remove the member? Recommended: no; for the move, the team asks the member to change it or removes them.
4. Should events join the reportable kinds now (pages and lessons later)? Recommended: yes, events in R1, because a members events space lets any member write one and it costs one column.
5. Should slice R5 (a statement for a direct delete by a moderator) be done before the move? Recommended: yes, because the law asks a statement for every removal, and spam is mostly removed directly.

## 15. Rejected ideas and ideas for later

Rejected:

1. A public mark "in review" on reported content (decision 6). Hiding content after a number of reports (in #1446 if anywhere).
2. Content of the team that nobody can report (decision 7).
3. A reviewer who opens the conversation of others (decision 10).
4. A fifth moderator right for the queue (decision 8). A queue in the settings (decision 20).
5. Telling the author about a report that came to nothing; naming the reviewer or the reporter to the author (decisions 12 and 22).
6. An anonymous in-app form for visitors (decision 16).
7. A switch that turns reports off (decision 21).
8. Claims, assignment or a rotation of cases in the team: the notification design rejected them for the Care list (7.3, point 4); one team of a few people does not need them.

Later:

1. Deactivation (#1395), word filters and thresholds (#1446), restrictions of one member (#1447), clearing a profile field (#1696): section 2.2.
2. An operator view across communities and an in-app complaint (questions 1 and 2).
3. Reports on events (question 4), pages and lessons.
4. Reports of the import (#1431): no old report is imported; a case starts on the platform.

## 16. Facts to check before the build

1. Whether a menu on the post page and on a comment already exists in a branch of the UI review, so that "More actions" joins it rather than adding a second one (6.1).
2. How the marker of a removed post or comment can show a line to its author only without a second resource (7.1, point 3).
3. The next ADR number at the time of R1.
4. Whether `PlainText::clean` keeps line breaks for the text of a report (rules.md rule 13).
5. Whether the read-time check of notifications already skips level 0 rows (7.2, point 4), when #1480 starts.
