# Reports and the moderation queue for the Knowii Platform (2026-12-19)

Status: APPROVED on 2026-12-19 (the five questions of section 14 answered as recommended). The whole design is built: slices R1 to R5, and the reports of events (section 13, point 9). #1480 (section 13, point 10) is not a slice of this design; its first two parts, the messages about a decision on a report (7.2, points 1 to 9) and the message about a new report (7.2, points 10, 11 and 13), are built. Release test of the screens: [release-test.md](release-test.md). Tracking issue: #1394. Decision records: [ADR 0081](../../adr/0081-a-report-opens-a-moderation-case-per-item.md), written with slice R1; it amends [ADR 0028](../../adr/0028-direct-messages.md) (point 3: nobody moderates direct messages; the amendment is written in ADR 0028 with slice R2c) and [ADR 0014](../../adr/0014-explicit-foreign-keys-instead-of-polymorphic-relations.md) for one check and one delete rule (section 4.3).
Reviewed once against the regulation text and the code on 2026-12-19.

This design covers #1394: a member reports a post, a comment, a chat message, a direct message, a resource, an event or a member profile; the team of the community decides in a queue; the reporter and the author learn the result. It touches #1480 (the account messages and the Care list send the result: section 7), #1393 (email), #1395 (deactivation, after the launch), #1446 (word filters and thresholds), #1447 (restrictions of one member), #1696 (clear a profile field) and #1431 (the import). The model of form is the [events design](../events/design.md). The [notification design](../notifications/design.md) ("the notification design" below, with its section numbers) is not changed: this design fills its rows 20 and 21 and the "Reports" part of its Care list (7.3).

Decided before this design (the owner, 2026-12-19), and respected here:

1. The milestone 1.0 is the move of one community of about 550 members. The platform is multi-community and self-hostable: everything here is a general mechanism, nothing is made for one community.
2. Out of scope for 1.0: the deactivation of a member (#1395), word filters, restrictions of chat. The queue offers "Remove the member", which exists.
3. A direct message reaches the team only when one of its participants reports it. Several reports of one person on one item count once.
4. API parity: every action of a screen has its API route and its token ability.
5. The result reaches the reporter and the author through the account messages of #1480 (after #1393). The report slices work in the application first.

Decided by the main session on 2026-12-19, under the standing rule of the project (no users yet; the owner can overrule each one):

6. A report with the reason "Against the law" also sends one mail to the operator's contact address, without the name of the reporter (decision 23).
7. No "Contest this decision" button in 1.0: a person contests by email, as the terms say; the operator answers a contest, also for a decision of the team of a community (decision 24).
8. "Clear a profile field" (#1696) is not in 1.0.
9. Slice R5, #1480 and the email of #1393 land before the move (section 13).
10. When the owner of a community also runs the platform, the dialog says so plainly (decision 7).
11. Decided cases are kept 190 days; the operator can hold a case while a complaint or a request of an authority is open (section 10.1).
12. An open case that nobody may decide, or that is older than 365 days, closes as "Not decided" (decision 25).
13. The operator is the controller of reports and decisions (section 11.5).

## Facts about `main` at `4dc69a89` that shape the design

Read in the repository, not run.

1. No report code exists. A search for a report model, a `reports` table or a report route in `app`, `routes` and `database` finds nothing.
2. The content policy tells people to write an email to report content: `resources/legal-templates/content-policy.md`, lines 35 to 46, with the four elements of a notice and the point of contact of articles 11 and 12 of the Digital Services Act. Line 31 says that the operator "acts on reports of illegal content and on content that breaks this policy, in every community". Line 33 promises: "When we remove your content or restrict your account, we tell you why, which rule applies, and how you can contest the decision." No code keeps that promise today. The terms (`resources/legal-templates/terms.md`, line 60) say: "You can contest a decision by writing to {{contact}}. We answer within one month."
3. The right "delete content" is `SpacePolicy::moderate` (`app/Policies/SpacePolicy.php`, lines 81 to 85): `CommunityRoles::allows(..., DeleteContent)` and the read of the space. The owner and the admins always have it (ADR 0017, point 4).
4. The ranks exist: `CommunityRoles::rankOf()` and `rankOfUser()` (`app/Support/CommunityRoles.php`, lines 127 to 149: owner 4, admin 3, moderator 2, member 1, 0 for a person who is not a member). `canActOn()` (line 155) needs `manage_members` and a lower rank.
5. A moderator deletes a post or a comment of another person with the marker rule of ADR 0050: `PostPolicy::delete` and `::deleteWithComments` (`app/Policies/PostPolicy.php`, lines 40 to 52), `CommentPolicy::delete` and `::deleteWithReplies` (`app/Policies/CommentPolicy.php`, lines 46 to 59), `DeletePost` (`app/Actions/Posts/DeletePost.php`, lines 27 to 63). A comment can belong to a post, a resource or an event (`CommentPolicy`, `subject()`).
6. A direct delete ignores the rank of the author: `PostPolicy` (line 42), `CommentPolicy` (line 49), `ChatMessagePolicy` (line 58) and `CommunityResourcePolicy` (line 43) let anyone who passes `moderate` delete the content of any author. Today a moderator can delete a post of an admin or of the owner (question 2).
7. A marker clears its author: `LeaveMarkers` sets `author_id` to null (`app/Actions/Content/LeaveMarkers.php`, lines 54 and 73). After a removal, only `moderation_cases.author_id` still knows who wrote the item.
8. A chat message is deleted as a marker (`app/Actions/Chat/DeleteChatMessage.php`, lines 20 to 44). A direct message is deleted by its author only: `ChatMessagePolicy::delete` (`app/Policies/ChatMessagePolicy.php`, lines 52 to 55) says that nobody moderates direct messages, as ADR 0028 point 3 does.
9. A resource is deleted by its curator, a manager of the spaces or a moderator of the space, with its comments by cascade (`app/Policies/CommunityResourcePolicy.php`, lines 41 to 44; `app/Actions/Resources/DeleteCommunityResource.php`, lines 20 to 34). Its curator is a profile (`curator_id`, line 56), and can be null.
10. `RemoveCommunityMember` (`app/Actions/CommunityMembers/RemoveCommunityMember.php`, lines 28 to 46) checks `removeCommunityMember` and `canActOn`, calls `Community::removeUser` (`app/Models/Community.php`, lines 398 to 431: groups, tags, progress, answers, notifications, visits, group conversations), writes a join block and ends the live connections. The content of the member stays. API: `DELETE communities/{community}/members/{member}` (`routes/api.php`, line 315, `communities:write`). It gives the member no reason today.
11. Only participants read a conversation: `ConversationPolicy::view` (`app/Policies/ConversationPolicy.php`, lines 18 to 21). A group conversation whose last person leaves is deleted with its messages (ADR 0028, point 6).
12. The notification kinds: ten cases, none for reports (`app/Enums/KnowiiNotificationKind.php`, lines 9 to 41). The notification design plans row 20 "Report on content" (level 1, to the managers who can delete content) and row 21 "Result of a report" (level 0, to the reporter and the author), in slice 6, which is #1480 (notification design section 3, and 7.3 for the Care list). Its rules 6.2 point 5 and 6.8 point 8 hold the emails about an item "under an open report".
13. A notification row points at its item through one nullable column per kind, with a check "exactly one" (ADR 0042, point 7; the latest check is written in `database/migrations/2026_11_18_100000_create_events_table.php`, lines 128 to 130).
14. The member export (`app/Actions/Users/ExportUser.php`, from line 93) holds what the member wrote and what is about them, never the words of others (lines 59 to 62). The community export (`app/Actions/Communities/ExportCommunity.php`, line 77) holds direct messages only with an option (line 108).
15. Retention periods live in `config/retention.php` (for example `event_answers_days`, line 44), the daily `retention:prune` (`routes/console.php`, line 12) applies them through `PruneExpiredData::prune()` (`app/Actions/Retention/PruneExpiredData.php`, line 53), and the policy shows them through placeholders (ADR 0030).
16. The token abilities are listed in `app/Providers/JetstreamServiceProvider.php`, lines 182 to 236; the default set reads only. Limiters are in `app/Providers/AppServiceProvider.php` (for example `comments`, line 564, `Constants::COMMENTS_PER_MINUTE`).
17. Where "Report" will sit: the member page has "Block" (`apps/knowii/src/Pages/Members/Show.tsx`, line 123); a chat message has inline "Edit" and "Delete" buttons (`apps/knowii/src/Components/Chat/ChatMessageItem.tsx`, lines 113 and 122); a conversation has a `DropdownMenu` (`apps/knowii/src/Components/Messages/ConversationView.tsx`, line 112); a comment has an inline "Edit" (`apps/knowii/src/Components/Comments/CommentSection.tsx`, line 577). `DropdownMenu` is in `apps/knowii/src/Components/ui/DropdownMenu.tsx`.
18. The settings page opens for owners, admins and moderators with `manage_spaces` only (ADR 0017, consequence 1): a moderator with only `delete_content` has no settings page.
19. No role of the platform is above the owner of a community: the operator acts through the contact address (`LEGAL_CONTACT_EMAIL`) and commands on the server, not through a screen.
20. The data processing agreement makes the owner of a community the controller and the operator the processor of the data of the community (`resources/legal-templates/dpa.md`, line 8).

## 1. The promise and the principles

### 1.1 The promise (what a member can read)

"If something in your community breaks the rules or the law, use Report. Only the team that can act on it sees your report, with your name. The author is not told who reported. A person decides, never a machine. You see the result in your account. If the team removes your content, you learn what, why, and how to contest it."

### 1.2 Principles (each has a yes or no test)

1. One click away, everywhere a member reads content of another person. Test: each of the six kinds shows "Report" to a member who is not its author.
2. The reporter stays hidden from the author. Test: as the author, read every page, API answer, export and message about a decided report: no name, username or cuid of a reporter.
3. Nobody judges a person of the same or a higher rank. Test: as a moderator, a report on the content of another moderator is in no list, count or answer.
4. A private message stays private unless a participant asks. Test: as a reviewer, no route reads a conversation; a case of a direct message shows only the reported message and the earlier messages of the people of the report.
5. Nothing changes for readers before a person decides; emails about the item wait while a case is open. Test: a reported post with 10 reports is visible and unmarked to every reader.
6. Every removal is explained. Test: every removal of content or membership of another person because of what they wrote (through the queue, or directly) gives the person a statement with the rule and the way to contest.
7. Data ends. Test: a case closed 191 days ago and not held is gone, with its reports, by `retention:prune`.
8. API parity. Test: `OpenApiDocumentTest`, `BrunoCollectionTest` and `ApiTokenAbilitiesTest` pass with the new routes.
9. For everyone. Keyboard, screen reader, 360 px, both themes, no signal by colour alone. Test: section 12.

## 2. Scope

### 2.1 First version

1. "Report" on a post, a comment (of a post, a resource or an event), a chat message, a direct message, a resource, an event and a member profile, with a reason from a short list and an optional text (section 3, decisions 2 to 5).
2. A queue per community for the people who may decide, with a count, the open and closed cases, and a page per case (section 6.4).
3. Decisions: keep, remove the content, remove the member from the community, or remove both (decision 9).
4. The reporter's list ("Your reports") and the author's list ("Decisions about your content") in the account, with the statement of reasons (decisions 12 and 13).
5. Limits, retention, exports, deletion rules, the policy words, the register lines (sections 9 to 11).
6. A statement for a direct delete by a moderator of the content of another person, and for a direct removal of a member because of what they wrote (slice R5, decision 15).

### 2.2 Later, and where each attaches

1. Deactivation or suspension of a member (#1395): a new value of the decision (`member_action`), with its duration in the statement (article 17(1)(d) of the Digital Services Act).
2. Word filters, report thresholds and approval of first posts (#1446): a case with the source `filter` instead of `report`, in the same queue; the statement then says that an automated tool found the content (article 17(3)(c)). A threshold reads the number of people on an open case.
3. Restrictions of chat or of direct messages for one member (#1447): a new value of `member_action`, with a duration.
4. Clear a profile field (#1696): a new value of `content_action` for a profile case.
5. A view for the operator across communities, and an in-app complaint against a decision.
6. Reports on pages and lessons: one item column each.

### 2.3 Never

1. Content hidden or marked by a count of reports alone.
2. The name of a reporter shown to the author, in any form.
3. A reviewer who reads a conversation of others beyond the window of section 5.3.
4. A switch that turns reports off for a community (decision 21).
5. A second notification system: #1480 uses `Notify` and the levels of ADR 0042.

## 3. Decisions

Each decision has its reason and the option that was refused. Decisions 6, 7 and 10 are also questions for the owner (section 14), because no document decides them.

1. One case per reported item, and the reports of people in it. A table `moderation_cases` holds the item, the copy of the content, the state and the decision; a table `reports` holds one row per person who reported. The queue lists cases, not reports. Reason: the team decides once per item; the law sees two things (the notice of each person, article 16, and the decision with its statement, article 17), and two tables keep them apart. Refused: one table of reports with the decision copied on each row (the decision drifts between rows; a statement for the author has no single row); one case per report (the team decides the same item several times).
2. Seven kinds: post, comment, chat message, direct message, resource, event (question 1), member profile. A comment of a post, of a resource and of an event is one kind: it is one table. Reason: they are the content that members write and other members read; pages and lessons are written by the team. The author of an event is its host (4.4). Refused: every kind of item now (more columns, cases that the move does not need).
3. Five reasons: "Spam", "Harassment or hate", "Against the rules of this community", "Against the law", "Something else". The issue comment proposed four (harassment, spam, against the rules, other). Reason: the law asks to separate illegal content (a notice of article 16, and the legal ground of article 17(3)(d)) from a breach of the rules (the contractual ground of article 17(3)(e)); five stays a short list. Refused: the four of the comment (no illegal ground); the eight rules of the content policy as reasons (a reporter does not need to know them; the reviewer picks the rule, decision 19).
4. The text is optional, up to 1 000 characters, and required for "Against the law" and "Something else". For "Against the law" the reporter also ticks "I believe that this report is correct and complete." Reason: article 16(2)(a) and (d) ask for an explanation and a statement of good faith in a notice of illegal content; "Something else" means nothing without a word. Refused: a required text for every reason (it slows the frequent case, spam).
5. One person counts once per case. A second report of the same person on the same open case changes nothing and answers "You reported this already". After a decision "keep", the same person can report the item again only when it changed after the decision. Reason: decided rule 3; a member cannot push a kept item back by clicking. Refused: a count of clicks; a block for good on a kept item (an edit can make it break the rules).
6. A reported item stays visible and unmarked for every reader until a person decides (question 4). The issue comment proposed a mark "in review". Reason: a public mark tells everyone, the author included, that someone complained, before anyone judged; it shames on an accusation, invites more reports, and lets a few accounts mark any post. The team sees the case in its queue; that is enough. The emails about the item wait while the case is open (fact 12): that changes nothing on the screen. Refused: the mark of the comment; hiding after N reports (that is #1446, with its own rules).
7. The rank rule (question 3). A case reaches the people who may decide and who rank above its author: the owner sees cases on the content of admins, moderators, members and former members; an admin on the content of moderators, members and former members; a moderator on the content of members and former members. The rank is read at each read (a role change moves the case). A deleted account and a person who left have rank 0. The content of the owner cannot be decided inside the community: "Report" on it shows the address of the operator (section 6.2, point 7) and stores nothing. When the owner of the community also runs the platform (the configuration names the account of the operator, 6.2 point 7), the dialog says so plainly: "The owner of this community also runs this platform. Your email goes to them." The issue comment said that content of admins and moderators cannot be reported. Reason: the brief asked for a simple rule for the team's content, and this one is the rule of member management (#1242) that the team knows already; a moderator who harasses can be reported; a reporter must know where their words go. Refused: the comment's rule (a member harassed by a moderator has no recourse in the platform); every reviewer sees every case (a moderator judges a fellow moderator or an admin).
8. The people who decide are those with `delete_content` (the owner, the admins, the moderators with the right), and for a case in a space, only those who can read the space (`SpacePolicy::moderate`, rule 3 of the roles document). No new moderator right. Reason: removing content is what they already do (ADR 0017); the queue is that right with a list. Refused: a fifth moderator right "review reports" (a moderator who may review and may not remove, or the reverse, makes no sense).
9. The actions: "Keep it" (the content stays), "Remove the <kind>" (the existing delete with its marker rule of ADR 0050, and the box "Also delete the replies (N)" or "the comments (N)" where it exists), "Also remove <name> from the community" (the existing `RemoveCommunityMember`, only for a person who passes `removeCommunityMember` and `canActOn`), or both. A profile case has "Keep it" and "Remove <name> from the community" only. The removal of the member keeps their other content, as today. The replies of other people that go with a removed item get no statement: nobody judged them (article 17(1) covers the information "provided by the recipient" that is judged). Reason: these exist and are tested; decided rule 2 puts deactivation after the launch. Refused: deactivate (#1395), restrict chat (#1447), a warning message (a direct message of the reviewer does it).
10. A direct message (question 5). Only a participant can see it, so only a participant can report it (decided rule 3). The case shows the reported message and, read at the time of the review, up to 5 earlier messages of the same conversation written by the author or by a person whose report stands: the people of the report. Messages of other participants of a group show as "A message of another participant", without text or name. No route lets a reviewer open the conversation. "Remove the message" deletes that one message as a marker, through the decision only: this amends ADR 0028 point 3 ("Nobody moderates direct messages"); the delete route of the conversation does not change. Reason: harassment in private is the case where a report matters most, and a message often needs the few lines before it; the two people of the report are the parties, the others did not ask. Refused: the whole conversation (the privacy of the others); the reported message alone (a threat can make sense only with the line before it); a window after the message (the reporter can report a later message too).
11. A copy of the content at the first report: the text (Markdown source, shown as plain text), the title of a post, the name, description and address of a resource, the title, description, date, notes and replay link of an event, the profile fields that members could see at that time. Images are not copied. The meeting link and the place of an event are not copied: a person who decides does not need them, and not every member may read them (ADR 0053). Reason: an author can edit after the report, and the team must judge what the reporters saw; a copy is also the record of what a removal removed, for a complaint, and lets the author post their text again when a decision is reversed. Refused: the live content only (an edit hides the evidence); a copy at each report (more copies of the same text); a copy of the images (files of a person kept longer than their post, for little gain).
12. The author learns a decision only when it acts on them: a removal of their content or of their membership gives a statement of reasons (section 11.3). "Keep" tells the author nothing. The statement never names a reporter or the person who decided ("the team of <community>"). Reason: article 17 asks for a statement on a restriction; telling the author of every report that came to nothing creates conflict and gives them nothing to do; a name of a reviewer invites pressure on one person. Refused: telling the author of each report; naming the reviewer.
13. The reporter learns: at once, that the report arrived (article 16(4)); later, the result for the item: "Removed", "Kept", "No longer there" or "Not decided", and for a profile "Removed from the community" or "Kept", with the way to contest (article 16(5)). When the team keeps the item and removes its author from the community, the reporter reads "Kept, and the author was removed from the community" (decided by the owner on 2026-12-20): "Kept" alone would hide an action that the report started. `ModerationCase::resultForReporter()` is the one source of these words. The reporter never learns the rule chosen, the note to the author, who decided, or who else reported. Reason: the law asks for the decision on the item; the rest belongs to the author. Refused: no result for "Kept" (the law asks for the decision either way).
14. The people who decide see who reported. A decider who reported the item reads "You reported this" on the case page. Reason: the issue asks it; a team must see when one person reports another again and again, and may need to ask. Refused: anonymous reports for the team (misuse is invisible; nobody can ask for detail).
15. A direct delete by a moderator of the content of another person (outside the queue) also gives the author a statement: the delete dialog asks for the rule, and the delete makes a case with the source `team`, already decided. When a manager removes a member because of what they wrote or their profile, the remove dialog asks for the rule and makes a decided case with the source `team`; a removal for another reason makes none. Slice R5. Reason: article 17(1)(a) and (c), and 17(2): the statement applies "regardless of why or how" the restriction was imposed; the queue alone would leave the most frequent removal (spam) without one. Refused: a statement only through the queue. Built with: a direct delete of an item with an open report decides that case (its source stays `report`, and the reporters read "Removed"), and a case with the source `team` is made only when no case is open; the person who removes needs the right to decide on a case of that author, with or without a report; the note is always required for the removal of a member, because the copy holds the profile only and not the text that caused the removal; the delete of one's own content, of a marker, and of an item whose author is gone asks no rule and makes no case (nobody is there to read a statement). The delete of the event of another host follows the same rule (section 13, point 9).
16. A visitor and a person who is not a member report by the email address of the content policy (section 4 of it), which already holds the four elements of a notice. A public page shows "Report content" in its footer, linked to that section, for a reader who is not a member. Reason: article 16 is for "any individual or entity", and the email path exists; an in-app form without an account has no one to answer and no daily limit. Refused: an anonymous in-app form.
17. A reporter can withdraw their own report while the case is open. When the last report of an open case goes, the case and its copy are deleted at once. A held case stays whole until its release (4.1, point 4). A withdrawn report still counts in the daily limit. Reason: a click by mistake should not leave a record about a third person. Refused: no withdraw.
18. When the item goes before a decision (the author deleted it, a marker replaced it, the space, the conversation or the account went), the case closes as "No longer there" in the next `retention:prune`, within a day, its copy is cleared then, and the reporters see that result. Reason: nothing is left to decide, and a copy of content that its author deleted should not outlive it without a decision. Refused: a hook in every delete path (many paths, cascades included; one nightly step sees them all, and the queue reads the state live in the meantime).
19. The reviewer picks the rule (the ground) for a removal: one of the rules of the content policy section 2 (illegal content, harassment and hate, sexual content involving minors, personal data of others, impersonation, spam, malware and phishing, content without the right to share it), or "a rule of this community". The note to the author holds up to 1 000 characters. The note is required when the rule is "Illegal content" (it names the law and says why the content breaks it) or "A rule of this community" (it names or quotes the rule); it is optional for the other rules, which the content policy names. The statement is built from these fields when it is read. Reason: article 17(3)(d) asks for "a reference to the legal ground relied on and explanations", and 17(3)(e) for "a reference to the contractual ground relied on and explanations". Refused: free text only (no ground); a note required for every rule (spam needs none).
20. The queue is a page of the community, `/community/{slug}/reports`, in the community menu for the people who may decide, not in the settings. Reason: fact 18: a moderator with `delete_content` only has no settings page. Refused: a tab of the settings.
21. No setting turns reports off. Reason: the email path of the content policy already meets article 16 for the operator, but a community without the in-app report would leave its members with a weaker path than the others, and its team without the queue that article 17 statements come from. Refused: a switch per community.
22. Who decided is visible to the team only (the case and the closed list show the name). Reason: the team needs to know who did what; the author and the reporter do not (decision 12).
23. A report with the reason "Against the law" also sends one mail to the operator's contact address: the community, the address of the item, the reason and the text of the report, the case cuid, and no name of the reporter. The case stays in the queue of the community. One account causes at most 10 mails "Against the law" to the operator in any 24 hours, over all its communities, and the whole instance sends at most 100; a report over a number is stored and reaches the team of its community, without the mail. Reason: the content policy promises that the operator acts on reports of illegal content in every community (fact 2), and a notice through the provider's mechanism gives the provider actual knowledge (article 16(3)); without the mail, only the volunteer team of a community would know. Refused: the dialog's address alone (the provider would not know of a notice made through its own mechanism); a copy of every report to the operator (it is not the operator's place to judge community rules).
24. No "Contest this decision" button in 1.0. A person contests by email, as the terms say (fact 2): the statement gives the address. The operator answers a contest, also for a decision of the team of a community, and may ask the owner of that community for the facts. If the decision was wrong, the team can let the person back in, and the person can post their text again from the copy in the statement. Reason: the internal complaint system of article 20 does not bind a micro or small operator (article 19(1)), and the email path exists; a button needs a second queue. Refused: a button now (later, section 2.2).
25. At `retention:prune`, an open case that nobody may decide (its author became the owner, the owner became the host of its event, or no person with `delete_content` ranks above the author), or that is older than 365 days, closes as "Not decided"; its reporters see that result and the operator's address. Reason: an open case has no retention period, so a case that no one can reach would be kept for ever. Refused: keep it open (data without an end); send it to the owner (the owner may be its author).

## 4. The data model

### 4.1 Table `moderation_cases`

Rules of `rules.md` "Data": `id`, `cuid`, timestamps, constrained keys.

| Field                                                                                              | Rule                                                                                                                                  |
| -------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------- |
| `community_id`                                                                                     | cascade                                                                                                                               |
| `item_kind`                                                                                        | `post`, `comment`, `chat_message`, `direct_message`, `resource`, `event`, `profile` (`KnowiiReportItemKind`)                          |
| `post_id`, `comment_id`, `chat_message_id`, `community_resource_id`, `event_id`, `profile_user_id` | nullable, `nullOnDelete`; at most one set (4.3). A direct message uses `chat_message_id`                                              |
| `item_cuid`                                                                                        | the cuid of the item (the cuid of the user for a profile), kept when the item goes                                                    |
| `space_id`                                                                                         | nullable, `nullOnDelete`: the space of the item, the scope of the read rule (null for a direct message and a profile)                 |
| `conversation_id`                                                                                  | nullable, `nullOnDelete`: for a direct message, the scope of the context window                                                       |
| `author_id`                                                                                        | `users`, nullable, `nullOnDelete` ("Deleted member"); filled at the first report (4.4)                                                |
| `source`                                                                                           | `report`, or `team` for a direct delete or removal (decision 15); later `filter` (#1446)                                              |
| `status`                                                                                           | `open`, `decided`, `gone`, `not_decided`                                                                                              |
| `content_title`, `content_copy`, `content_copied_at`                                               | the copy of decision 11; cleared when the case closes as `gone` or `not_decided`                                                      |
| `content_action`                                                                                   | null while open; `kept`, `removed`, `removed_with_replies`                                                                            |
| `member_removed`                                                                                   | boolean, false by default                                                                                                             |
| `ground`                                                                                           | `KnowiiModerationGround`, required when something is removed (decision 19)                                                            |
| `note`                                                                                             | text up to `Constants::MODERATION_NOTE_MAX_LENGTH` (1 000), shown to the author; required with `policy_illegal` and `community_rules` |
| `decided_by`                                                                                       | `users`, nullable, `nullOnDelete`                                                                                                     |
| `decided_at`, `closed_at`                                                                          | `closed_at` is set for every closed state; the retention counts from it                                                               |
| `held_at`                                                                                          | nullable: set by the operator while a complaint or a request of an authority is open; the prune skips a held case                     |

1. A partial unique index on `(community_id, item_kind, item_cuid)` where `status = 'open'`: one open case per item.
2. Indexes: `(community_id, status, created_at)` for the queue; `(author_id, status)` for "Decisions about your content".
3. A model docblock, `ModerationCaseResource` with `#[UseResource]`; the cut for the author is the alternate view `ModerationDecisionResource` (rules.md rule 6). The copy is a large field (`->withLargeFields()`).
4. The operator holds and releases a case with a command on the server (`php artisan moderation-cases:hold <cuid>` and `--release`), with a log line of cuids only. No screen. A held case stays whole until its release: the prune neither closes nor deletes it, a withdrawn report leaves the list of its reporter and stays with the case (and in the member export of its reporter, with the state "Withdrawn", because its text is still stored), and the deletion of the account of a reporter keeps the text of their report. The release does what the withdraw and the deletion would have done: it deletes the withdrawn reports, the case when it is open and no report is left, and the texts of the reporters whose account is gone.

### 4.2 Table `reports`

| Field                | Rule                                                                                                                   |
| -------------------- | ---------------------------------------------------------------------------------------------------------------------- |
| `community_id`       | cascade                                                                                                                |
| `moderation_case_id` | cascade                                                                                                                |
| `reporter_id`        | `users`, nullable, `nullOnDelete` ("Deleted member")                                                                   |
| `reason`             | `spam`, `harassment`, `rules`, `illegal`, `other` (`KnowiiReportReason`)                                               |
| `text`               | up to `Constants::REPORT_TEXT_MAX_LENGTH` (1 000), nullable; several lines of plain text (`PlainText::clean`, rule 13) |
| `good_faith`         | boolean; true is required with `illegal`                                                                               |
| `readers_at_report`  | the members other than the author who could read the item when the report arrived (10.3, point 2)                      |

1. A unique index on `(moderation_case_id, reporter_id)`: decision 5.
2. An index on `(reporter_id, created_at)` for "Your reports".
3. `ReportResource` with `#[UseResource]`; the reporter is an `AuthorResource` for the team only.

### 4.3 The item columns and ADR 0014

ADR 0014 asks for "exactly one" item column, deleted with its item (`cascadeOnDelete`). Here the item can go while the case must stay (a decided case keeps its record, decision 18), so the item columns are `nullOnDelete`, the check is `num_nonnulls(post_id, comment_id, chat_message_id, community_resource_id, event_id, profile_user_id) <= 1`, and `item_kind` with `item_cuid` say what the item was. The ADR of slice R1 records this exception and its reason, for both the check and the delete rule. A check also ties `item_kind` to its column while the column is set. Explicit columns stay: a polymorphic target would break ADR 0014.

### 4.4 The author of each kind

1. A post, a comment, a chat message, a direct message: its `author_id` at the first report.
2. A resource: the user of its curator's profile (`curator_id` is a profile, fact 9); a resource without a curator has no author (rank 0).
3. A profile: the user of the profile.
4. An event: its host (`host_id`). The person who created the event for another host is not its author, and can report it. An event without a host has no author (rank 0), like a resource without a curator. A host who left the community stays the author, with rank 0. The author of the case is the host at the first report, and stays the author after a change of the host: this person reads the statement, and the host of today does not. The person who decides ranks above both, the author of the case and the host of today. The host of today who is in the team decides the case with the delete of the event only (section 13, point 9).
5. The case keeps the author when a marker clears the author of the item (fact 7): the note for the author on a marker (7.1, point 3) reads `moderation_cases.author_id`.

### 4.5 Enums, constants and names

1. `KnowiiReportItemKind`, `KnowiiReportReason`, `KnowiiModerationCaseStatus`, `KnowiiModerationContentAction`, `KnowiiModerationGround` (`policy_illegal`, `policy_harassment`, `policy_minors`, `policy_personal_data`, `policy_impersonation`, `policy_spam`, `policy_malware`, `policy_rights`, `community_rules`), `KnowiiModerationSource` (`report`, `team`), mirrored in `libs/common` with their labels.
2. `Constants::REPORT_TEXT_MAX_LENGTH` (1 000), `MODERATION_NOTE_MAX_LENGTH` (1 000), `REPORTS_PER_DAY` (10), `REPORTS_PER_MINUTE` (5), `REPORT_MESSAGE_CONTEXT` (5), `MODERATION_CASE_MAX_OPEN_DAYS` (365), mirrored in `constants.ts` (rules.md, Data rule 6).
3. Actions behind contracts (ADR 0006): `ReportContent`, `WithdrawReport`, `DecideModerationCase`, and `CloseModerationCases` as a step of `retention:prune` (gone and not decided).
4. `naming.md` gets the mapping: "moderation case" in the code and the API is "report" on the screens (the queue "Reports", a case page "Report on a post"); "report" in the code is the notice of one person.

## 5. Rules of access

### 5.1 Who can do what

"Decider" means a person with `delete_content` who ranks above the author (decision 7) and, for an item of a space, can read the space.

| Ability                                                     | Policy                                           | Owner       | Admin        | Moderator                      | Member       | Outsider            | Visitor    |
| ----------------------------------------------------------- | ------------------------------------------------ | ----------- | ------------ | ------------------------------ | ------------ | ------------------- | ---------- |
| Report an item that one can read, not one's own             | `ReportPolicy::create`                           | yes         | yes          | yes                            | yes          | email only          | email only |
| Report a direct message                                     | `ReportPolicy::create` (a participant)           | participant | participant  | participant                    | participant  | no                  | no         |
| Report the content of the owner                             | none: the address of the operator                | no          | the operator | the operator                   | the operator | email only          | email only |
| Withdraw one's own open report                              | `ReportPolicy::delete`                           | own         | own          | own                            | own          | own (former member) | no         |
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
5. The rank is read at each request. For an event, the rank of the host of today counts too (4.4, point 4). When the author becomes a moderator, a moderator no longer sees the case; when they leave, every decider does. A case that nobody can reach closes by decision 25.
6. Blocks change nothing: a member who blocked a person can report them, and a blocked person can report. A report tells nobody about a block.
7. The direct delete button follows the same rank rule (question 2, slice R5). `can_delete` on a comment and on a chat message tells the screen, in the props of a page and in every answer of the API.

### 5.2 Who learns what

| Person                     | Learns                                                                                                        | Never learns                                                                |
| -------------------------- | ------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------- |
| Reporter                   | the report arrived; the result of the item (decision 13); the way to contest                                  | the rule, the note, who decided, who else reported, how many reported       |
| Author                     | a statement when their content or membership is removed (11.3), with the copy of their content                | that a report exists before a decision; who reported; who decided; a "keep" |
| Decider                    | the copy, the current content, the author, every reporter with reason and text, earlier decisions on the item | the conversation beyond the window of decision 10                           |
| Operator                   | a mail for each report "Against the law" (decision 23), without the reporter                                  | the other reports, unless the operator reads the database for a contest     |
| Other members and visitors | nothing; a removed item shows the usual marker of ADR 0043 and 0050                                           | anything about the case                                                     |

### 5.3 The window of a direct message

1. The 5 messages that come right before the reported one in the conversation, by creation order, among those written by the author or by a person whose report stands. A run of messages of other participants in that span shows as one line "A message of another participant", with no text, no name and no date, and does not count in the 5.
2. Read when the case is read, as the messages are now: a deleted one shows as "This message was deleted".
3. A reporter who left the conversation or the community still counts as one of the people of the report; the window does not change.
4. No message after the reported one. No reaction, no read marker, no name of the conversation.
5. The window shows while the case is open; a closed case has none.

## 6. Screens

### 6.1 Where "Report" sits

Shown to a member of the community who is not the author, on an item that is not a marker and not the line "left the conversation". The label names the kind: "Report this post".

1. A post: in a menu "More actions" next to the title of the post page (`DropdownMenu`), and in the menu of a post card in the list.
2. A comment: a menu "More actions for the comment by <name>" at the end of the row of its actions.
3. A chat message: a menu "More actions for the message by <name>" at the end of the actions of the message; also in a thread.
4. A direct message: the same menu in the conversation.
5. A resource: in the menu of the resource page and of its card.
6. An event: last in the menu "Event actions" of the event page. A card of the list has no menu.
7. A member profile: a button "Report" after "Block" on the member page (`Pages/Members/Show.tsx`).
8. A reader who is not a member of a public space: no button; the footer of the page has "Report content", a link to the section "How to report content" of the content policy.

### 6.2 The dialog

1. A `Dialog` with the title "Report this <kind>". First line: "Only the team of <community> sees your report, with your name. <Author> is not told who reported."
2. A radio group "Why are you reporting this?" with the five reasons, each with one line of help: "Spam" (advertising, repeated messages, links nobody asked for); "Harassment or hate" (it attacks or threatens a person or a group); "Against the rules of this community"; "Against the law"; "Something else".
3. A text field "What should the team know?" with its count of characters. Optional; for "Against the law" and "Something else" its label becomes "What is wrong? (required)".
4. For "Against the law": the box "I believe that this report is correct and complete." (required), and the line "<Operator>, who runs this platform, also gets your report, without your name."
5. For a direct message: "The team will see this message and up to 5 earlier messages that <author>, you or another person who reported it wrote in this conversation. A message of another participant in between shows without its text or name. They will not see the rest." In a conversation of two people it adds, before the send: "You and <author> are the only people in this conversation. If the team removes the message, <author> is told that a report started it, so they can tell that you sent it." ("the only people": no participant is left other than the reader and the author. Slice R3; the law asks the statement to say that a report started a decision, 11.3 point 3).
6. Buttons "Send report" and "Cancel" (a `DialogCloseButton`; with text typed, "Discard your text?", rules.md Front-end rule 11).
7. On the content of the owner the dialog holds no form (the page knows it before the send: a member gets `owner`, the public summary of the owner, and `owner_runs_platform`, true or false, with the community of a page. Never the address of the account; a visitor, a person who is not a member and a list of communities get neither field): "<Name> runs this community, so its team cannot decide on what they write. To report it, write to <operator>, who runs this platform: <contact>." and "Close". When the configuration names the account of the operator (a new value, `LEGAL_OPERATOR_ACCOUNT`, the email address of that account, in `SELF_HOSTING.md` and `.env.example`) and it is the owner of this community, the dialog adds: "The owner of this community also runs this platform. Your email goes to them."
8. After success the dialog closes, the focus returns to the button that opened the menu, and a status says: "Thanks. The team of <community> will look at it. You can follow it in Your reports." with a link.
9. Already reported: the same status with "You reported this already."
10. Errors: next to the field, `role="alert"`, and the focus goes to the first field with an error. The words of a limit, of a refusal and of the status after the send come from the server. More than 5 in one minute: "You sent several reports in a short time. Wait a minute, then send again." The daily limit: "You sent many reports today. You can send more tomorrow, or write to <contact>." An item that is gone: "This <kind> is no longer there."; "Send report" goes, and "Close" gets the focus. The message of an earlier report goes when the dialog opens, so that it does not cover the buttons at 360 px.

### 6.3 "Your reports" (account)

1. A page `/user/reports` in the user menu, with two links "Reports you sent" and "Decisions about your content" (`aria-current="page"`).
2. "Reports you sent": a list, newest first: the kind and a link to the item while the reporter can read it (`item_url`: the policies of the pages decide, on the server, at each read; null for a marker, an item that is gone, an item that a person who left can no longer read, and a direct message for a token without `messages:read`; an item in a public space keeps its address for a person who left), the community, the date, the reason, the state ("Open", "Removed", "Kept", "Kept, and the author was removed from the community", "No longer there", "Not decided"; for a profile "Removed from the community"), in the words of the server (`result_label`). An open report has "Withdraw" (a question first: "Withdraw your report?"). "Not decided" adds the operator's address. Empty: "You have not reported anything."
3. "Decisions about your content": the statement of 11.3 for each decision, newest first, with the copy of the content shown as plain text under "What was removed" (or "What the decision was about", 11.3 point 6). Empty: "No decision about your content."

### 6.4 The queue (for the people who decide)

1. The community menu shows "Reports" with the count of open cases that the person may decide, as text ("Reports, 3 open"). No count, no entry for others.
2. The page `/community/{slug}/reports` (`moderation-cases.index`): the `h1` "Reports", links "Open" and "Closed" (`aria-current`). Open cases oldest first; closed cases newest first, 20 per page, "Load older".
3. A line: the kind and the place ("Post in <space>", "Direct message", "Profile"), the author, the first 200 characters of the copy as plain text, "3 people reported" (the count of reports of the case), the reasons as words, the age ("2 days ago", with the full date as visually hidden text). A closed line adds the result, who decided, the rule and the start of the note.
4. Empty "Open": "No open reports", then "When a member reports something you can act on, it shows here." Empty "Closed": "No decisions to show".
5. The case page `/community/{slug}/reports/{moderationCase}`: the `h1` "Report on a <kind> by <author>"; then "The content" (the copy, labelled "As reported on <date>"; when the item changed since: "Changed since the report" and "Open the current version"; for a direct message the window of 5.3, the reported message labelled "Reported message"); "Reports" (each reporter's name linked to the member page, the reason, the text, the date; "You reported this" on the reader's own report); "Earlier decisions on this item" when they exist; then the decision form.
6. The decision form: a radio group "What do you do?" with "Keep it" and "Remove the <kind>"; with "Remove", the box "Also delete the replies (N)" or "Also delete the comments (N)" where ADR 0050 offers it, and the required select "Which rule does it break?" (decision 19); the box "Also remove <name> from the community" for a person who may; the field "Note to <author> (they see it)", required for "Illegal content" and "A rule of this community", with the hint "Name the law or the rule, and say why". "Save decision". A removal of the member asks first: "Remove <name> from <community>? They lose access to it and cannot join again by themselves. What they wrote stays." Under the chosen rule: "What <name> reads: <the fixed sentence of the rule>" (11.3, point 2; `moderation_rules` of the community), so that the person who decides knows what the author reads.
7. After the save: the state line "Decided by <name> on <date>: <result>." gets the focus, with the rule and the note under it, and a link "Next open report" when one exists. The words of the result come from the server (`result` of the case), the same as the reporter reads.
8. A case that is gone: "This <kind> is no longer there. The report closes by itself." and no form.
9. Errors: another person decided first (409): "<Name> decided already: <result>." and the page loads the case again. The right is gone (403 or 404): "You can no longer decide on this report." A line under a hint: "A threat to the life or safety of a person: write to <contact> at once." (section 11.1, article 18).
10. The count and the open list follow live updates (8.3).

## 7. Notifications

### 7.1 In the application first (slices R1 to R4)

1. Deciders: the count in the community menu (6.4, point 1), live.
2. Reporter: the status after the send (article 16(4)), and the state in "Your reports".
3. Author: the statement in "Decisions about your content". The marker of a removed post or comment shows to its author only: "Removed by the team of <community>. See why", linked to the statement; the author is read from the case (4.4, point 5). The server sends the decision (`removal_case_cuid`) with the marker to that person only, with a token only when it has `reports:read`; no other reader gets the key.
4. The bell: #1480 (7.2).

### 7.2 What #1480 adds

#1480 comes in parts. The messages about a decision (points 1 to 9) and the message about a new report (points 10, 11 and 13) are built. The Care list (point 12) is next. Where the build differs from the first version of this section, the point gives the reason.

**The messages about a decision (built, [ADR 0081](../../adr/0081-a-report-opens-a-moderation-case-per-item.md), section "The messages")**

1. Two kinds of level 0 ("Account"): `report_result` to each reporter when the case is decided, gone or not decided, and `moderation_decision` to the author when the decision removes the content, the membership or both. This section had one kind for both people. Reason: the two people read other words, open other rows and have another right to the line, so one kind would need a second field to tell them apart.
2. The line of a reporter: "Your report on a <kind> in <community> was handled: removed", with the reason "You sent a report." The line of an author: "Your <kind> in <community> was removed", with ", and you were removed from the community" when both went, or "You were removed from <community>". "Why did I get this?" of the author: "The team of <community> decided about your content or your membership." This section had "Your content was removed." Reason: that sentence is wrong for a removal of the member only. The subject of the email to the author is the line itself. Reason: the person knows what happened before they open the email.
3. The item column `notifications.moderation_case_id` (cascade) and the check of ADR 0042 point 7 with one more column. One line per person, case and kind.
4. The access to these lines is the role in the case (the author of an acting decision, or a reporter whose report stands), not the membership: a person who left or was removed reads the line, the statement and the email. A mute, a block and a level of a space change nothing. A token also needs `reports:read`.
5. The person who decided gets no line and no email about their own report. Reason: they know the result, because they chose it. The result and the statement stay readable in "Your reports".
6. The email goes at once, seen or not, with no stop link and no choice of the member. An address that is not verified, or that the mail provider reported (a bounce or a complaint), gets no email, also for the statement of the author. Reason: a send to such an address does not reach the person and harms the delivery of every other email; the message waits in the account.
7. The email to the author holds the whole statement of 11.3 and the note of the team, and not the copy of the content. Reason: a removed content does not travel by email, and its copy is in "Your reports" for the author only. The email to a reporter holds the kind of item, the community, the result and the way to contest: never the title or the text, the author, the rule or the note. Neither email names who reported or who decided. Each email goes out at most once, also when its job runs again or the answer of the mail provider does not arrive (ADR 0084).
8. One account gets at most 10 emails of each of the two kinds in 24 hours (`Constants::MODERATION_MAILS_PER_ACCOUNT_PER_DAY`), counted under a lock of the account. The limit counts the emails of the account in the last 24 hours, by the kind on the delivery log. Over the limit, the line in the application is the message, and the log names the case, never the account. Reason: a clean-up can close many cases at once, and one person must not get an email for each. For the same reason these emails use the queue, the rate limit and the hold of the notification mail (ADR 0054): the last part of the monthly quota stays for the sign-in links.
9. The server gives every word: the line (`message`), the statement, the result and the way to contest (`result_text` of a report, one source with the statement: `ModerationStatement::howToContest()`). Every result says how to contest, not only "Not decided". Reason: article 16(5) asks for the way to contest with each decision.

**The message about a new report (points 10, 11 and 13 built, ADR 0081, section "The message about a new report") and the Care list (point 12, next)**

10. Kind 20 `report_new` (level 1, "Needs you") to each decider of a case, at once, when a case opens and when a new person reports on it, except for their own report. One open row per decider and case (bundling of ADR 0042, point 15); the line says the reasons of the reports and the place ("Report: Harassment or hate in <space>", "Report: Spam in a direct message"), never an excerpt and never a name of a reporter. A mute of the space and a block of the reporter do not stop it. Reason: the person gets it because they moderate the community. The page of a case marks its line as seen. "Why did I get this?": "You moderate <community>."
11. The rows are pruned with the case (cascade). When a decider loses the right, their kind 20 rows must go too: the prune job of ADR 0042 point 23 runs on a change of who can view a space, not on `PATCH moderator-permissions`, and it does not check the rank. #1480 adds both triggers (a change of the moderator rights, a change of a role) and the rank check for kind 20. The right is also read at each read of the line and at the send of the email. A closed case and a withdrawn report take the lines away too.
12. The Care list (notification design 7.3) shows "Reports" with the same count and links to the queue; the care mail counts open cases.
13. The email of kind 20, at once for deciders who did not see the line, inside the quiet hours, the pause, the weekly budget and the stop of one community. It has no switch of its own, and its footer says so. A line goes by email once until the person sees it, and at most one of these emails goes in 60 minutes and three in 7 days. Reason: replies and mentions keep their places in the weekly budget. Each email holds every report that waits: the reasons, the kind of item, the space, the community and the time of the last report. The check at the last moment of a mail (notification design 6.2, point 5: "under an open report"; 6.8, point 8: "reported content is not sent") reads `ModerationCases::hasOpenCase()` that slice R1 provides.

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

1. `communities:write` is the ability of the removal route of a member (fact 10): the decision does not open a second way around it.
2. Slice R5 adds `ground` and `note` to the bodies of the existing `DELETE` routes of posts, comments, chat messages, resources and events, for a person who deletes the content of another person, and to `DELETE communities/{community}/members/{member}` for a removal because of what the member wrote. `ground` and `note` follow the rules of the decision (decision 19); for a member, the note is always required with a rule.
3. The resources cut by reader: a reporter never gets `reporters`, `decided_by`, `ground` or `note`; an author never gets `reporters` or `decided_by`. A test scans every answer for the cuid of a reporter as the author.

### 8.2 Token abilities (ADR 0022)

1. `reports:read` and `reports:write`, not in the default set: a token that reads posts does not send reports in the name of a member.
2. `moderation:read` and `moderation:write`, not in the default set: they read personal data of reporters and authors.
3. Listed in `JetstreamServiceProvider`, `API_TOKEN_PERMISSIONS` and `documentation/api/README.md`. Every route has a Bruno request, OpenAPI text and Pest tests.
4. With a token, the text of a direct message on the case routes and in the decisions about a person needs `messages:read` too (ADR 0028, point 8); without it, these fields are null.

### 8.3 Real time

1. `ModerationCasesChanged` on the private channel `user.{cuid}` of each decider of the case, with the cuid of the community only (ADR 0075, point 5), queued on `broadcasts`, when a case opens, gets a report, is decided or closes. The count and the open list load again.
2. Nothing on a community or space channel: members must not learn that a case exists.
3. A builder in `LiveUpdatePayloadsTest`.

## 9. Limits

Product rules, constants in `App\Constants`.

1. A member sends at most 10 reports a day in one community, and 5 a minute (limiter `reports`). The daily count is a limiter of 24 hours on the sends, so a withdrawn report still counts.
2. One report per person on an open case (decision 5). After "Keep", a new report of the same person only when the item changed after the decision.
3. The text of a report and the note of a decision hold up to 1 000 characters.
4. Nobody reports their own content, a marker, the line "left the conversation", or the profile of a person who is not a member of the community.
5. The deciders see how many people reported, never a count on the item for others.
6. One account causes at most 10 mails "Against the law" to the operator in any 24 hours, over all its communities, and the whole instance sends at most 100; a report over a number is stored and reaches the team of its community, without the mail, with one line in the log. The answer to the reporter is the same with or without the mail (`MAIL_ILLEGAL_REPORTS_PER_ACCOUNT_PER_DAY`, `MAIL_ILLEGAL_REPORTS_PER_INSTANCE_PER_DAY`, decision 23).

## 10. Privacy and data

### 10.1 What is stored, for how long

Each row needs an entry in `config/retention.php`, a step of `retention:prune` with a test, an update of `RetentionTest`, a placeholder in the policy, a line in the register of processing and the exports (rules.md, Data rules 8 and 10).

| Data                                                                  | Why                                                     | Kept                                                                                                                                 |
| --------------------------------------------------------------------- | ------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------ |
| An open case: the item, the author, the copy                          | The team decides on what was reported                   | Until a decision, until the item goes (decision 18), or 365 days at most (decision 25)                                               |
| A report: the reporter, the reason, the text, the date                | The notice, the answer to the reporter, misuse          | With its case                                                                                                                        |
| A decided case: the action, the rule, the note, who decided, the copy | The statement to the author, a complaint, a legal claim | `retention.reports_days`: 190 days after the decision (new key `RETENTION_REPORTS_DAYS`), then deleted with its reports, unless held |
| A case closed as gone or not decided                                  | The answer to the reporters                             | The copy is cleared when it closes (within a day of the event); the case and its reports are deleted 190 days later (same key)       |
| A withdrawn report                                                    | none                                                    | Deleted at once; the case too when it was the last one. On a held case: at its release                                               |

1. 190 days: the six months of a contest (up to 184 days) plus a margin. The proposed words of the terms add the six months to the contest of `terms.md` (11.2). Article 20(1) gives the same six months; it does not bind a small operator (section 11), but it is the period that the law gives a person to contest.
2. A held case (`held_at`, 4.1 point 4) is kept until the operator releases it, while a complaint or a request of an authority is open.
3. Not stored: who opened a case or the queue, a score of a member, a count of reports per author outside the cases.

### 10.2 Deletion

1. The account of a reporter is deleted: `reporter_id` becomes null ("Deleted member"), and `DeleteUser` clears the `text` of their reports in the same transaction, except on a held case, until its release; the reason stays, so an open case keeps its ground.
2. The account of an author is deleted: `author_id` becomes null. With "Also delete my posts, comments and messages" (ADR 0043), the items go or become markers, and the open cases close as gone at night (copy cleared). Without it, the items stay and the cases go on. A decided case keeps its copy until its period ends: the copy is the record of a decision, needed to answer a contest or a legal claim. The basis is the legitimate interest of the operator (GDPR article 6(1)(f)), and a request to erase it before the end is refused while it is needed for a legal claim (GDPR article 17(3)(e)).
3. A member leaves or is removed: their reports and the cases about them stay (the item stays in the community). They keep "Your reports" and "Decisions about your content", which are of the account.
4. The content goes: decision 18. The community goes: its cases and reports go (cascade).
5. A member who becomes a decider does not see cases about themself or about a person of the same or a higher rank (decision 7).

### 10.3 The exports and an access request

1. The member export gets `reports.json`: "reports you sent" (the community, the kind and cuid of the item, the reason, your text, the dates, the state; a report that the person withdrew from a held case is there with the state "Withdrawn" and the date of the withdraw, until the release), "reports about your content and your profile" (the community, the kind and cuid of the item, the reason, the date, the result: never the reporter or their text), "decisions about your content and membership" (the community, the kind and cuid, the action, the rule, the note, whether a report or the team started it, the date, the copy of your content), and "decisions you made" as a person of the team (the community, the kind and cuid of the item, the action, the rule, your note, the date: never the author, the content or who reported; for a profile, the item, which is the member, is left out).
2. On an access request, the operator gives the reports about the person in the same way: the item, the reason, the date, the result, without the reporter or their text. An open report is left out. So is a report on an item whose readers other than its author are not more than the reports of its case: a direct message between two people, a post in a space or a profile in a community of two people. The readers are the members who could have reported the item: the participants of a conversation who are still members, the members who read a space, the members of a community for a profile. Each report keeps their count at its arrival (`readers_at_report`), and the export compares the smallest count of the reports that stand, or the count of today when it is smaller, with the reports that stand. A conversation or a space that is gone counts as too few readers. The reason is GDPR article 15(4) (the rights and freedoms of others): an author's list of reports never lets them work out who reported. The README of the export says so under "Left out".
3. A decision about the content of the person keeps its source (`report` or `team`) in the export and in the statement, as article 17(3)(b) asks, also for a direct message: the team sees a direct message only through a report, so a decision on one always comes from a report. The dialog tells the reporter so before the send (6.2, point 5).
4. The community export gets `moderation.json`: the cases (kind and cuid of the item, author cuid, state, action, rule, note, who decided, the dates, the copy) and their reports (reporter cuid, reason, text, date). A case of a direct message is in it only with the option of direct messages (fact 14), like the messages themselves.

### 10.4 Third parties

None new. The mail to the operator (decision 23) and the email of #1393 use the existing mail provider.

## 11. The legal part

### 11.1 The Digital Services Act and this platform

The source is the official text of Regulation (EU) 2022/2065, as published by the Publications Office of the European Union (the same text as on EUR-Lex). Each operator of an instance is the provider; the duties below fall on it, and the platform gives it the tools.

What the platform is:

1. A hosting service (article 3(g)(iii)): it stores what members send.
2. An online platform (article 3(i)) where it disseminates to the public (article 3(k)). Recital 14: information behind an admission is disseminated to the public "only where recipients of the service seeking to access the information are automatically registered or admitted without a human decision or selection", and private messaging between a finite number of persons is outside the definition of an online platform. A public space, an open community, a join through an invite link (ADR 0062) and a join after a purchase (ADR 0047) are probably dissemination to the public; a community where a person decides each admission and the direct messages are hosting without being an online platform. The text gives no firm answer for every case, so this design treats every report the same way.

What applies to every operator (section 2 of chapter III, hosting services):

3. Article 16, notice and action. A mechanism, easy to use and electronic, for anyone (16(1)); it helps a notice hold an explanation, the exact location, a name and address, and a statement of good faith (16(2)); a notice that allows a diligent provider to see the illegality gives the provider actual knowledge (16(3)); a confirmation of receipt when the notifier gave a contact (16(4)); the decision to the notifier, with the redress (16(5)); a timely, diligent, non-arbitrary and objective processing, and a word on automated means if used (16(6)). Here: the email path of the content policy for anyone (decision 16) and the in-app report (decisions 3 and 4); the mail to the operator for "Against the law" (decision 23); the confirmation on screen; the result in "Your reports" and with #1480; a person decides, and the result says so.
4. Article 17, statement of reasons. For a removal or a restriction of visibility, a suspension or end of the service in whole or in part, or of the account, on the ground of illegality or of the terms (17(1)), when the contact is known (17(2), first subparagraph), "regardless of why or how it was imposed". The content of 17(3): what was done and its scope and duration; the facts, and whether a notice or the provider's own initiative started it; automated means; the legal or the contractual ground, each with "a reference to the ... ground relied on and explanations" (17(3)(d) and (e)); the redress. Here: section 11.3, for the queue and, with slice R5, for a direct delete and a direct removal of a member. The identity of the notifier is given "where strictly necessary" (17(3)(b)): this design never gives it.
5. Article 18, suspicion of a criminal offence that threatens the life or safety of a person: the operator informs the police or the judicial authorities at once. It is a duty to inform, not a duty to keep data. Here: the line on the case page (6.4, point 9) sends the team to the operator, and the content policy says it.
6. Article 14, terms and conditions (every intermediary service): the content policy describes the moderation, its procedures, the human review and the complaints, in plain words (11.2). Articles 11 and 12, the points of contact, exist already (fact 2).

What does not apply to a micro or small enterprise (Commission Recommendation 2003/361/EC: fewer than 50 persons and a turnover or balance sheet of 10 million euros at most), unless it is a very large online platform:

7. Article 15(1), the yearly transparency report (15(2) exempts it). The tables of this design hold what such a report counts (notices by reason, actions by ground, median time to decide), so an operator that is not small can produce it.
8. Section 3 of chapter III, articles 20 to 28 (article 19(1)), except article 24(3) (the number of active recipients, on request of the coordinator or the Commission). That removes the duty of an internal complaint-handling system (article 20), out-of-court settlement (21), trusted flaggers (22), the suspension for misuse (23), and the transparency of article 24(1), (2) and (5). The exemption holds 12 more months after a provider stops being small (article 19(1), second subparagraph).
9. An operator that is not small has the duties of section 3 for every community or space that people join without a person deciding on each of them (an open community, an invite link, a join after a purchase). This design does not cover them all (an internal complaint system, misuse suspensions), and `SELF_HOSTING.md` says so in one line.

### 11.2 Proposed words of the content policy and the terms

To replace sections 3 and 4 of `resources/legal-templates/content-policy.md` and of `deploy/knowii.net/legal/content-policy.md`. A proposal: the owner reads all legal words once before the first deployment.

"## 3. How moderation works

The team of each community (its owner, its administrators and its moderators) acts first: they can remove content and remove members from their community. The owner decides who is in the team. A person of the team decides on content written by people of a lower role: a moderator on the content of members, an administrator on the content of moderators and members, the owner on everything but their own content. {{operator}} acts on reports of illegal content and on content that breaks this policy, in every community, and on the content of the owner of a community.

A person always decides. We do not use automated tools to remove content.

When the team of a community removes your content or removes you from a community because it breaks this policy, the rules of the community or the law, you get a statement in your account: what was removed, which rule applies, whether a report or the team itself started it, and how you can contest the decision. When {{operator}} does it, {{operator}} sends you the statement by email. We never tell you who reported your content.

If you think a decision is wrong, write to [{{contact}}](mailto:{{contact}}) within six months. We answer, also for a decision of the team of a community, and we may ask its owner for the facts. You can also go to a court.

When content shows a threat to the life or safety of a person, we tell the police.

## 4. How to report content

If you are a member of the community, use "Report" on a post, a comment, a chat message, a direct message, a resource, an event or a member profile. Choose a reason and, if you want, add a few words. For content that you think is illegal, say why, and confirm that your report is correct and complete; {{operator}} also receives such a report, without your name. Only the people of the team who can decide on that content see your report, with your name. The author is not told who reported. You see at once that we received it, and later what was decided, in "Your reports". You can send a limited number of reports each day.

A direct message is seen by its participants only. When you report one, the team sees that message and up to five earlier messages that its author, you or another person who reported it wrote in the conversation. A message of another participant in between shows without its text or name. The team sees nothing else. In a conversation of two people, if the message is removed, its author can guess who reported it.

Anyone can also report content by email, members and people who are not members alike: for the content of the owner of a community, when you are not a member, or if you prefer email, write to [{{contact}}](mailto:{{contact}}) with: [the four points of today, unchanged].

[the paragraph of today on the confirmation, the decision and the points of contact, unchanged]"

For `resources/legal-templates/terms.md`, section 8, point 2: "You can contest a decision within six months by writing to [{{contact}}](mailto:{{contact}}). We answer within one month."

### 11.3 The statement of reasons (the words that the author reads)

Built at read time from the case by the server (`App\Support\ModerationStatement`, the field `statement` of a decision), in "Decisions about your content" and, with #1480, in the account message and its email. **The rule: the statement never says that something was removed when it was kept.** A decision removes the content, or the member, or both, and each sentence follows what this decision removed:

1. "On <date>, the team of <community> removed your <kind> <"title" or the first words>." Or: "removed you from <community>." Both: "removed your <kind> <...> and removed you from <community>." The quote is the title, else the first words of the content, else "Picture: <alternative text>" for a content that is a picture alone. The first words are the text of the author, so only the author reads them. A removal of the member only quotes nothing. A second sentence then says which content the decision was about (`about`): "The decision is about your <kind>. You find its copy in "Your reports"." For a member that the team removed outside the queue: "The decision is about your profile or about what you wrote in the community. The note of the team says more." Reason: article 17(3)(b) asks for the facts, and the first sentence names the content only when it was removed.
2. "It breaks: <the rule of the content policy, by name> / a rule of this community." Then one fixed sentence that says what the rule forbids, for example "The content policy forbids malware, phishing, and links to them." (decided by the owner on 2026-12-25). Reason: article 17(3)(e) asks why the content breaks the rule, and the name of the rule alone does not say it. Each rule has its sentence, in the words of section 2 of the content policy, from one source on the server (`KnowiiModerationGround::explanation()`); a test compares them with the policy. For a rule of the community: "Each community can add its own rules. The note of the team says which rule it is, and why." Then the note of the team, which is required for "Illegal content" and "A rule of this community" (decision 19), and stays optional for the other rules of a removal of content.
3. "This started with a report of a member." Or: "The team found it." (slice R5). "A person of the team decided. No automated tool was used." The source is given for every kind, a direct message too (article 17(3)(b)); the reporter is never named.
4. For a removed content: "Your <kind> is removed everywhere on the platform, for good." For a removal from the community: "The removal stops you from joining the community again by yourself, until the team lets you back." Both sentences when both were removed.
5. "If you think this is wrong, write to <contact> within six months. If the team was wrong, it can let you back in, and you can post your text again from its copy in "Your reports". You can also go to a court." "It can let you back in" goes with the removal of the member only, and "you can post your text again" with a removed content whose copy the reader gets. The words name the page and not "the copy below", because the email has no copy (7.2, point 7). A content that is a picture alone has no text to post again, so the sentence is left out.
6. Below, the copy of the content as plain text, under "What was removed" when the decision removed the content, else under "What the decision was about". On the page only: the email has the points 1 to 5 and the note.

### 11.4 Proposed words of the privacy policy

For `resources/legal-templates/policy.md` and `deploy/knowii.net/legal/policy.md`. A proposal, as 11.2.

1. Section 2, item 3, add: "the reports that you send (the item, the reason, your text and the date), and the decisions of the team of a community about your content or your membership, with the rule and the note of the team;".
2. Section 2, item 7, add: "When a member reports your content or your profile, we keep the report, with a copy of the reported content as it was then (its text, not its images), until the team decides, and then for the period below."
3. Section 3, add: "To receive reports of content, to let the team of a community decide on them, and to tell you the decision: a legal obligation (GDPR art. 6(1)(c)), the duties of articles 16 and 17 of the Digital Services Act, and the legitimate interest of the community and its members in a safe place (art. 6(1)(f)). To keep a decision and its copy after it, to answer a contest or a legal claim: our legitimate interest (art. 6(1)(f))."
4. Section 4, add: "A report is seen by the people of the team of the community who can decide on that content: the owner, the administrators, and the moderators who may delete content, for the content of members; the owner and the administrators for the content of moderators; the owner for the content of administrators. They see who sent it. The author is not told who reported. For a direct message, they see the reported message and up to five earlier messages of its author and of the people who reported it. A message of another participant in between shows without its text or the name of its author. They see nothing else of the conversation. A report of illegal content also goes to {{operator}}, without your name."
5. Section 5, add: "Reports and decisions: while a report waits for a decision, and 365 days at most; then {{retention.reports}} after the decision, or longer while a contest or a request of an authority about it is open. When the reported content goes before a decision, its copy is deleted within a day, and the report {{retention.reports}} later. When you delete your account, the text of your reports is deleted, or, while a contest or a request of an authority about a report is open, when it ends; a decision about your content stays until its period ends, because you may contest it and it may be needed for a legal claim."
6. Section 8, add: "Your data export holds the reports that you sent (also a report that you withdrew while we keep its case for a contest or a request of an authority), the reports about your content with their result, the decisions about your content, and, when you are in the team of a community, the decisions that you made there (the kind of item, the item except when it is a member profile, what was done, the rule, your note and the date). It never says who reported. A report whose case is still open is left out. So is a report on an item that few members could read: when the members other than you who could read it, at the time of the report or today, are not more than the people who reported it, as in a direct message between two people. A report on an item whose conversation or space is gone is left out too."

### 11.5 The controller, and proposed lines of the register of processing

1. The operator is the controller of reports and decisions: it processes them for its own duty under the Digital Services Act, not on the instructions of the owner of a community (fact 20). Proposed sentence for the data processing agreement (`resources/legal-templates/dpa.md`, section 4): "The Processor keeps the reports of content and the moderation decisions of the community, and a copy of the reported content, as the controller, for its duties under Regulation (EU) 2022/2065 and for the periods of the privacy policy; the Controller's team decides on them in the community."

The register is kept by the operator, outside the repository. Proposed line:

2. Name: "Reports of content and moderation decisions".
3. Controller: the operator.
4. Purposes: receive notices; let the team of the community decide; tell the reporter and the author; answer a contest, a legal claim or an authority.
5. Legal bases: GDPR article 6(1)(c) (Regulation (EU) 2022/2065, articles 16 and 17) for the notices and the statements; 6(1)(f) for the keeping after a decision.
6. People: reporters, authors of reported content, members of the team who decide.
7. Data: account identifiers of the reporter and the author, the reason, the text of the report, a statement of good faith, a copy of the reported text and of the profile fields that members could see, the decision, the rule, the note, who decided, the dates.
8. Recipients: the people of the team who rank above the author and may delete content; the operator (the mail for a report of illegal content, without the reporter); the author (the decision, not the reporter); the reporter (the result); the mail provider for these mails and the result emails (#1393); the authorities when the law asks.
9. Transfers: as the list of sub-processors.
10. Periods: open cases until a decision, 365 days at most; `retention.reports_days` (190 days) after a decision or after the content went, longer while held for a contest or an authority; the copy cleared within a day when the content goes before a decision; everything with the community.
11. Security: access by role and rank, checked on the server at each read; no text of content in notifications or live updates; logs with identifiers only.

## 12. Accessibility

1. Each "More actions" menu is a `DropdownMenu` with a label that names the item ("More actions for the comment by Ana"): one tab stop, arrow keys, Escape, focus back on its button.
2. The dialog: a `Dialog`, its title is its name, the reasons are native radios in a `fieldset` with the legend "Why are you reporting this?", each help line tied by `aria-describedby`. A required field says "required" in its label, not by colour or a star alone. Errors are `role="alert"` next to the control; the focus goes to the first one. "Send report" uses `loading` (rules.md Front-end rule 12).
3. The status after the send is a polite status region, and the link "Your reports" is reachable after it.
4. The queue: a real list; each line is a list item with a heading link; states ("Open", "Removed", "Kept", "Kept, and the author was removed from the community", "No longer there", "Not decided", "Removed from the community") are words. The count in the menu is text with the number ("Reports, 3 open"). A live change of the count updates the text; it is not announced on every change.
5. The case page: one `h1`, sections with `h2`; the reported message of a direct message is marked by the words "Reported message", not by colour. The decision form uses a `fieldset` per group; the confirm of a removal of the member is a `Dialog`. After the save, focus goes to the state line.
6. 360 px: one column, the decision form under the content; targets of 44 px for links outside text; 400% zoom; both themes; forced colours.
7. Release test of each screen slice: axe in the Vitest tests of the dialog, the queue, the case page and "Your reports"; a written keyboard script (open the menu, report, withdraw, open the queue, decide each way); NVDA with a desktop browser and VoiceOver on a phone (notification design 9.11).

## 13. The slices

Server first, then screens. Each slice is one pull request, with the definition of done of `rules.md`. Data rules 8 and 10 put the retention and the policy lines in the pull request that makes the tables.

1. R1, "A member reports" (server, L). Scope: the ADR (cases and reports, the exception of 4.3, the amendment of ADR 0028 point 3 announced for R2c); the two tables, models, enums, constants and their mirrors; the `naming.md` mapping (4.5, point 4); `ReportPolicy`; `ReportContent` for the five kinds other than direct messages (the item by kind and cuid, the read check with the 404 rule, own item and marker refused, the owner's content refused with 422 and the operator's address, decision 5, the daily limit, the copy, the author of 4.4, the open case), the mail to the operator for "Against the law" (a queued, encrypted mail, rules.md rule 12, without the reporter), `WithdrawReport`; `POST` and `DELETE .../reports`, `GET user/reports`; abilities `reports:read` and `reports:write`; limiter `reports`; `retention.reports_days` and `LEGAL_OPERATOR_ACCOUNT` with `SELF_HOSTING.md` and `.env.example`; the steps of `retention:prune` (close gone cases and clear their copy, delete closed cases after the period, skip held cases); `DeleteUser` clears the texts; `ModerationCases::hasOpenCase()`; the policy words of 11.2 and 11.4 with the placeholder; the roles document. Tests: Pest per kind (a reader who cannot read the item gets 404, own item 422, the owner's content 422, the second report 200 with no change, after "kept" refused unless the item changed, the daily limit with a withdrawn report, the copy, a withdraw that deletes the case, the mail to the operator without the reporter's name in `MailPlainTextTest` and `MailQueuedEncryptedTest`), `RetentionTest`, `PlainTextFieldsTest`, the deletion, `PolicyTest` rows, OpenAPI, Bruno, `ApiTokenAbilitiesTest`.
2. R1b, "Exports" (server, S). Scope: `reports.json` of the member export with the three lists and the rule of 10.3 point 2, `moderation.json` of the community export with the option of direct messages, the README lines. Tests: an author's export holds no reporter cuid or text; an open report and a report in a conversation of two people are left out; the community export without the option holds no case of a direct message.
3. R2a, "The team reads the queue" (server, M). Scope: `ModerationCasePolicy` (`viewAny`, `view`) with the rank rule and the space rule; `GET .../moderation-cases`, `.../count`, `.../{case}`; abilities `moderation:read` and `moderation:write`; `ModerationCasesChanged`; the resources cut by reader. Tests: the rank matrix (owner, admin, moderator with and without the right, on each rank of author, a former member, a deleted account), a `groups` space that the moderator cannot read, `LiveUpdatePayloadsTest`.
4. R2b, "The team decides" (server, M). Scope: `ModerationCasePolicy::decide`; `DecideModerationCase` (locks the case, 409 when not open, keep, remove through `DeletePost`, `DeleteComment`, `DeleteChatMessage` and `DeleteCommunityResource` with their options, `RemoveCommunityMember` for `remove_member`, the ground required for a removal, the note required for two rules); `POST .../decision`; `GET user/moderation-decisions`; the close of cases that nobody may decide or older than 365 days (decision 25); the hold command (4.1, point 4). Tests: two deciders at once (one 409), `remove_member` without `manage_members` (403) and with a token without `communities:write` (403), a missing note for "Illegal content" (400), the author's answer holds no reporter cuid, a case whose author became the owner closes as not decided, a held case is not pruned.
5. R2c, "Direct messages" (server, M). Scope: the kind `direct_message` in `ReportContent` (participants only), the window of 5.3, the removal of one direct message through the decision, the amendment of ADR 0028 point 3 written in that ADR. Tests: a person who is not a participant gets 404; the window holds no text or name of a third participant and nothing after the reported message; the delete route of the conversation still refuses a moderator. Built with: the result "Kept, and the author was removed from the community" (decision 13), the count of readers on a report and the rule of 10.3 point 2, a withdrawn report of a held case in the export of its reporter, and the live update of the nightly close in a fixed number of queries.
6. R3, "Report from the screen" (screens, M). Needs R1 and R2 (R2c for the menu of direct messages). Scope: the menus and the button of 6.1 on the six kinds, the footer link for readers who are not members, the dialog of 6.2 with its variants, "Your reports" with both lists and the withdraw, the note on the author's marker (7.1, point 3). Tests: Vitest with axe per component, the keyboard script, the release test of section 12.
7. R4, "The queue" (screens, M). Needs R2a and R2b. Scope: the menu entry with its live count, the queue page, the case page, the decision form, the confirm of a removal of a member, the states and errors of 6.4. Tests: Vitest with axe, the keyboard script, the release test.
8. R5, "Every removal is explained" (server and screens, M). Scope: `ground` and `note` on the existing delete routes for a person who deletes the content of another person, and on the removal route of a member for a removal because of what they wrote; each makes a decided case with the source `team` and the copy; the delete and remove dialogs get the rule select and the note; the statement says "The team found it"; if question 2 says yes, the direct delete policies follow the rank rule of decision 7. Tests: Pest for each route (the author's own delete makes no case; a moderator's delete without `ground` is a 400; a removal for another reason makes no case; with question 2, a moderator's delete of an admin's post is a 403), Vitest of the dialogs. Built with decision 15 as amended, and `can_delete` on comments and chat messages. The delete of an event by the team came with point 9.
9. Events (server and screens, S; question 1 says yes). Scope: the kind `event`, `event_id`, the host as the author, the entry "Report this event" in the menu of the event page, the removal through `DeleteEvent`, and the delete of an event by the team as in R5 (`ground` and `note`, and the rank rule of decision 7). Built with these rules:
   - The team removes an event in one step, by a decision "Remove the event" or by a delete that names a rule. "Cancel it first" (ADR 0053) is for a delete that names no rule: of an own event, or of an event without a host. What the members who answered read about a removal is part of #1482.
   - The person who decides ranks above the author of the case and above the host of today (4.4, point 4). The server reads the host of today from the event in a lock, for a decision and for a delete.
   - A person of the team who may decide on the open case of an event about another person names a rule for the delete, also when the event is theirs now or has no host: the delete decides the case. The person ranks above the author of the case, who reads the rule and the note.
   - A delete by the team decides the open case of the event when the person may decide on it and its author still has an account. Otherwise the delete of the event of another host makes a decided case for the host of today, and the open case closes as "No longer there" at night. So the person whom the dialog names always reads the statement.
   - The owner and the admins give an event to another host: an own event, an event without a host, or the event of a host with a lower rank (ADR 0053 point 5).
   - A draft is read by its host, the owner and the admins only. An admin can report the draft of another host. When a reported event goes back to draft, a moderator still decides on the copy, and gets neither the text of today nor the address of the event. The members who could read the item (10.3, point 2) are then the owner and the admins.
   - A moderator cancels the event of any host that they can see, and deletes only the event of a host with a lower rank.
   - The copy has the date in the time zone of the event, so a new date after a "Keep it" is a change of the item; a new meeting link or place is not.
10. Then #1480 (not a slice of this design): first the messages about a decision with their emails (7.2, points 1 to 9: built), then kind 20 with its prune triggers and its email (points 10, 11 and 13: built), then the Care list part.

Order: R1, R1b, R2a, R2b, R2c, then R3 and R4, then R5. R3 needs R1 and R2. R5, #1480 and the email of #1393 land before the move: a statement must reach a removed member without a visit to the page (article 16(5) "without undue delay", article 17 "provide").

## 14. Questions for the owner

Only product choices that no document decides. Each has a recommended answer and what it changes for a member.

1. Can members report an event, with its host as the author? Recommended: yes, because in an events space where members post, any member can write one. For a member: "Report" also shows on an event page. Answered: yes (the owner, 2026-12-19).
2. Should the direct delete button of a moderator follow the same rank rule as the queue, so that a moderator can no longer delete the content of an admin or of the owner directly? Recommended: yes, so that the button and the queue never disagree. For a member: nothing changes; for a moderator, the delete button no longer shows on the content of the people above them.
3. Can the team be reported, with a case about the content of a moderator or an admin seen only by the people who rank above them, and content of the owner sent to the operator by email? Recommended: yes. For a member: a member who is harassed by a moderator has a way to report it inside the community.
4. Should reported content stay visible and unmarked until a person decides, instead of the "in review" mark that the issue comment proposed? Recommended: no mark. For a member: nobody sees that a post was reported, the author included, until the team acts.
5. For a reported direct message, should the team see that message and up to five earlier messages of the reporter or of the author, the others without text or name? Recommended: yes; with the one message alone, the team often cannot judge a message that only makes sense with the line before it, and would have to ask the reporter to copy the conversation. For a member: the dialog tells the reporter exactly which messages the team will see.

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
2. An operator view across communities and an in-app complaint (decision 24).
3. Reports on pages and lessons.
4. Reports of the import (#1431): no old report is imported; a case starts on the platform.

## 16. Facts to check before the build

1. Whether a menu on the post page and on a comment already exists in a branch of the UI review, so that "More actions" joins it rather than adding a second one (6.1).
2. The next ADR number at the time of R1.
3. Whether `PlainText::clean` keeps line breaks for the text of a report (rules.md rule 13).
4. Whether the read-time check of notifications already skips level 0 rows (7.2, point 4). Checked with #1480: it did not; these rows now follow the role in the case.
