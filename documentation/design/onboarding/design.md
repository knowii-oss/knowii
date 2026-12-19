# Onboarding of new members design for the Knowii Platform (2026-12-19)

Status: PROPOSED on 2026-12-19; nothing is built. Tracking issue: #1398. Decision record: a new ADR, written with slice O1 and numbered at the build; it amends consequence 12 of [ADR 0057](../../adr/0057-the-landing-after-the-address-check-travels-in-the-link.md). It shares the dashboard and the community home with #1575 and #1399 (section 3.17).

This design covers the reduced scope of #1398 that the owner decided on 2026-12-19 (the last comment of the issue): the access groups that every new member gets, the landing space, and the "Getting started" card of the UI review (proposal 1 for the look of the whole, findings R-S10 and R-S11). The welcome message, the welcome email, a checklist that the managers write, an own text of the invitation email, required profile fields and a product tour are out of 1.0; section 10 says where each one attaches.

The need is general: a community wants every person who joins to get the same base access (in the first community: the free tier) and to start in one place (a welcome space), and a new member wants to know what to do first. Nothing in this design is made for one community: every value is a setting of a community.

## 1. What exists today

Facts read on `main` at `b955d2d3` (the repository, not a run).

1. Three actions make a person a member: `JoinCommunity`, the open join (`app/Actions/CommunityMembers/JoinCommunity.php:28-62`, the insert of the membership at line 50); `AcceptCommunityInvitation`, an invitation by mail or from a file (`app/Actions/CommunityMembers/AcceptCommunityInvitation.php:37-91`, the insert at lines 76-78, only when the person is not a member yet); `JoinCommunityThroughInviteLink` (`app/Actions/InviteLinks/JoinCommunityThroughInviteLink.php:77-130`, the insert at line 103). One more insert, in `TransferCommunityOwnership` (`app/Actions/Communities/TransferCommunityOwnership.php:89-91`), makes the former owner an admin: it is not a join.
2. The open join gives no access group (`JoinCommunity.php:22-24`). An invitation and an invite link give their own groups and tags through `JoinGrants::apply()` in the transaction of the join (`AcceptCommunityInvitation.php:71-79`, `JoinCommunityThroughInviteLink.php:110-112`, `app/Support/JoinGrants.php:34-65`). An invitation also gives its groups to a person who is already a member, who keeps their role (`AcceptCommunityInvitation.php:79`, ADR 0061 decision 3).
3. `JoinGrants` adds a group through `AccessGroupMemberships::addManual()` (`app/Support/AccessGroupMemberships.php:27-34`): an upsert that sets the flag `manual`, so adding twice changes nothing. A hand removal clears `manual` and deletes the row unless a rule still gives the group (lines 42-60). After the commit, `JoinGrants` sends `AccessGroupsChanged` and `SpaceTreeChanged` once (`JoinGrants.php:58-62`).
4. An invite link refuses a group that an entitlement rule feeds (`app/Actions/InviteLinks/InviteLinkInputRules.php:114`), skips a group that a rule fed after the save (`JoinCommunityThroughInviteLink.php:110`), and its resource marks such a group `fed_by_rule` (`app/Http/Resources/InviteLinkResource.php:12`). An invitation may carry such a group, as a hand add for one person (ADR 0061 decision 4).
5. An entitlement rule makes nobody a member (ADR 0047, alternative 4). After each of the three joins, `EntitlementReads::afterJoin()` queues a read when the community has rules (`app/Support/EntitlementReads.php:39-52`): the groups of a rule (`by_rule`) come with that queued job, after the answer of the join.
6. A leave and a removal go through `Community::removeUser()` (`app/Models/Community.php:398-432`): the membership row, every access group of the community (lines 403-407), the tags, the record of a join through an invite link, and the visits of its spaces (line 427) go. A person who comes back starts with none.
7. After a join: the link of an invitation goes to the community home with the banner "Welcome to <name>" (`app/Http/Controllers/Inertia/CommunityInvitationController.php:30-31`); the page of an invite link goes to the community home (`app/Http/Controllers/Inertia/InviteLinkController.php:109-111`); the open join is an API call (`app/Http/Controllers/API/MemberApiController.php:102-107`), and the "Join" button reloads the page that the person reads (`apps/knowii/src/Components/Communities/JoinCommunity.tsx:72-79`). That button is on the public page of a community (`Pages/Communities/Public.tsx:45`), on a public space page (`Pages/Spaces/Show.tsx:142`), on the page without access (`Pages/Communities/NoAccess.tsx:50`) and in the way in of a comment (`Components/Comments/CommentWayIn.tsx:29`).
8. `App\Support\Landing` chooses the page after the address check and after a sign-in link (`app/Support/Landing.php:164-254`). The session keeps the link of an invitation and the page of an invite link (`KEPT_ROUTES`, line 56). A page in a space is the target only when `SpacePolicy::view` is true, else the community home (lines 244-251). It writes no table. ADR 0057 consequence 12 names `Landing::remember()` as "the place for a first page of new members".
9. A sign-in without an intended address goes to `/dashboard` (`config/fortify.php:76`); the address check to `/dashboard?verified=1` (ADR 0057 point 12). "Return to where I was" is the intended address of the session, which a guarded page writes (`app/Http/Middleware/AuthenticateIfPresent.php:69`).
10. `community_members` holds `id`, `cuid`, `community_id`, `user_id`, `role` and timestamps, unique per community and user (`database/migrations/2024_08_29_081029_create_community_members_table.php:15-24`). The owner has no row.
11. The settings of a community are columns (`join_policy`, `direct_messages_enabled`, `indexing_enabled`, `app/Models/Community.php:97-111`), each with its own route (`routes/api.php:144,146`) and its own policy ability: `manageJoinPolicy` and `manageInviteLinks` are the owner and the admins (`app/Policies/CommunityPolicy.php:79-92`). `CommunityResource` gives them to members (`app/Http/Resources/CommunityResource.php:41-65`). The settings page shows "Who can join" to the people of `canManageJoinPolicy` (`apps/knowii/src/Pages/Communities/Settings.tsx:122-128`).
12. A community has at most 50 access groups (`app/Constants.php:292`). `manageAccessGroups` is the owner and the admins (`CommunityPolicy.php:155-158`); `manageAccessGroupMembers` adds the moderators with `manage_members` (`documentation/architecture/roles-and-permissions.md:56-58`).
13. `space_visits` keeps one row per member and space with `visited_at` (`database/migrations/2026_11_16_150000_add_where_i_am_to_users_and_spaces.php:31-38`, ADR 0048 points 11 and 12). A visit is written when a member opens a page of the space, after the access check (`app/Http/Controllers/Inertia/SpaceController.php:47-52`), or writes in it.
14. The picture of a member is `users.avatar_path` (`app/Models/User.php:60`); the headline is `user_profiles.headline` (`app/Models/UserProfile.php:31`). Both belong to the account, not to a community.
15. `posts`, `comments` and `chat_messages` (the chat spaces and the direct messages share this table) each have `community_id` and a nullable `author_id` (`2026_11_09_140000_create_posts_table.php:17-21`, `2026_11_09_150000_create_comments_table.php:17-21`, `2026_11_10_110000_create_chat_messages_table.php:27-30`, `2026_11_10_140000_create_conversations.php:66`). None has an index on `author_id`. A chat message can be the notice of a leave (`notice = 'left'`, `2026_12_18_100100_add_notice_to_chat_messages.php:31`).
16. The community home shows "Catch up", "Next events" and "Recent Resources" in its main column and the member count in its side column (`apps/knowii/src/Pages/Communities/Show.tsx:79-133`). The dashboard shows "My Communities", a search, a filter and the community cards (`apps/knowii/src/Pages/Dashboard.tsx:77-118`); its only data props are the communities and the limit of shared communities (`app/Http/Controllers/Inertia/DashboardController.php:31-36`).
17. The member export lists each membership with its role and the date of the join (`app/Actions/Users/ExportUser.php:264-274`). The community export writes the settings in its head (`app/Actions/Communities/ExportCommunity.php:134-147`) and each access group (lines 265-273).
18. The privacy policy (template `resources/legal-templates/policy.md`, section 2) lists the memberships and the access groups (item 3) and says that a manager chooses the groups and the tags of an invitation (item 7). Follows and levels live "while you are a member of the community" (section 5, item 12).
19. A new token gets `communities:read` by default, never `communities:write` or `groups:write` (`app/Providers/JetstreamServiceProvider.php:236`).
20. A space has a default notification level that the managers set (ADR 0042 point 33). Nothing is written for a member at a join.
21. Related issues: #1575 (1.0: no next step for a new member or a new owner), #1399 (1.0: the feed of the community home; its point 4 is "the home page is the feed, or a chosen space or page"), #1457 and #213 (Later), #1403 (required profile fields, after the move), #1578 (the texts of a join and a leave, being built now: it changes `JoinCommunity.tsx`).

## 2. The promise

What a new member can read: "When you join, you get the access that every member of this community gets, and you start in the place that the team prepared. A short card shows three first steps. Each one ticks itself when you do it. Hide the card when you want; it goes away by itself when you are done."

What a manager can read: "Choose the access groups that every new member gets and the space where new members land. It applies to every way in, from now on. It never changes the members who are already here."

## 3. Decisions

Each decision has its reason and the option that was refused. Decisions 3.2 (who sets it), 3.10.3 (the page that a person reads wins over the landing), 3.15.3 (what counts as a first post), 3.16.3 (the card again after a return) and 3.18.2 (the page "About" to find the card again) were taken under the standing rule of the project; the owner can overrule each.

### 3.1 The groups of every new member are a mark on the access group

1. An access group has the mark "Every new member gets this group" (`access_groups.for_new_members`). The managers set the marks of a community in one setting, "New members", with the landing space (3.9).
2. Reason: it is a yes or no per group. A deleted group takes its mark with it, and the export of a group carries it. The limit of 50 groups per community (fact 12) is the limit of the marks.
3. Refused: a link table between communities and groups, one more table for one yes or no per group. Refused: a JSON list of group identifiers on the community, a list without a foreign key (rules.md, Data rule 2).

### 3.2 Who sets it

1. The owner and the admins: a new ability `CommunityPolicy::manageOnboarding` (`CommunityRoles::isOwnerOrAdmin`, like `manageJoinPolicy` and `manageInviteLinks`, fact 11). The same people choose the landing space. No new moderator right (ADR 0017, point 1).
2. A personal API token that changes the list of groups also needs `groups:write`, as for the groups of an invitation or of an invite link (ADR 0061 decision 2, ADR 0062 decision 5).
3. Reason: a mark gives a group to every future member through every way in, the open join and the invite links included. It is a door for everyone, like "Who can join" and the invite links, which ADR 0062 (decision 9) gives to the owner and the admins for this reason.
4. Refused: the moderators with `manage_members`. They give groups to one invitation at a time, for a person they name; a mark gives a paid group to anyone who joins. Refused: the moderators with `manage_spaces` for the landing space alone: one section, one right.

### 3.3 A group that a rule feeds is never given by the mark

1. The setting refuses a group that an entitlement rule feeds (400: "A group that an entitlement rule feeds cannot go to every new member"), whether the feature of ADR 0047 is on or not.
2. A rule that a manager adds later to a marked group is not refused. The mark stays, the settings show the group with the text "An entitlement rule feeds this group: new members do not get it from here", and the join skips it. This is the rule of the invite links (fact 4).
3. Reason: a paid group follows what a person owns (ADR 0047). A group that every new member gets is free by definition. A refusal in the rule editor would tie two screens of two different people; the skip at the join is the one guard that holds in every order of events.
4. Refused: give the group by the mark and let the rule take it back at the next sync. The rule never touches `manual` (ADR 0047 decision 14), so the paid group would stay.

### 3.4 The groups are given at the join, by hand, with the groups of the way in

1. In each of the three joins (fact 1), in the transaction, right after the insert of the membership, `App\Support\NewMemberGrants::lockDefaults($community)` reads the marked groups without a rule, with a shared lock. The join passes them to `JoinGrants::apply()` together with the groups of the invitation or of the link. `JoinCommunity` calls `JoinGrants::apply()` for the first time.
2. The membership is `manual` (`addManual`, fact 3). A group that the way in also gives counts once.
3. A role does not change anything: a person invited as an admin or a moderator gets the marked groups too.
4. Reason: one place for the grants of a join, one transaction, the existing events after the commit (fact 3). A group deleted during the join is skipped, as today.
5. Refused: the groups of an invitation or a link replace the marked groups. A manager who invites a buyer of a paid group would then have to add the free group by hand to every invitation.

### 3.5 Only a join gives them

1. The marked groups are given when the person becomes a member, and only then: in the three joins, after the insert of the row.
2. Not given: to a member who accepts an invitation (they get the groups of the invitation, fact 2), to the former owner who becomes an admin in a transfer (fact 1), on a change of role, by an entitlement rule, or to the owner.
3. Reason: "new member" means a new membership row. A rule is not a join (fact 5).

### 3.6 A hand removal holds; a return gives them again

1. A manager who removes a marked group from one member removes it for good for that membership: the mark is read only at the join, and nothing gives the group again later.
2. A person who leaves, or whom a manager removes, loses every group (fact 6). When they come back by any way in, it is a new join: they get the groups marked at that moment.
3. Reason: the managers decide per member after the join, and a group that comes back by itself would undo their decision. A return starts from zero, so the base access must come with it.
4. Refused: a "default" source flag beside `manual` and `by_rule`, so that the mark could add and remove the group like a rule. It changes the reading rule of the memberships of ADR 0047 for a case that the managers already handle by hand.

### 3.7 The members who joined before do not change

1. A mark added to a group gives it to nobody who is already a member. A mark removed takes it from nobody.
2. Reason: a mark that gives a group at once to hundreds of members changes who reads which spaces with no undo, and the rows would look like hand adds. The need is the first community, whose members all join through the import (#1396), so they all get the marks at their join. A manager who wants every current member in a group uses the access group screen or the API today, and a "Give this group to every member" action comes later (section 10).
3. Refused: apply a new mark to every member at the save, with a confirmation. A bulk change of access hidden in a setting.

### 3.8 With the locked spaces and the notification levels

1. A marked group opens its spaces like any group: the new member reads them, with no lock. A space that opens only to other groups shows to the new member as its switch says (the locked spaces design, `documentation/design/locked-spaces/design.md`, 3.14): locked or hidden.
2. A locked space is never a landing: the landing needs `view` (3.11), and `viewLocked` does not count.
3. The new member gets the default level of each space that they read (fact 20), as every member does. No level is written at the join. Reason: the levels of the spaces already carry what the team wants new members to hear (a space where only moderators post is at "Everything" by default).

### 3.9 The landing space is one setting of the community

1. `communities.landing_space_id`: a space of the community, or empty for the community home. The default is empty: nothing changes until a manager chooses.
2. Any type of space but a link space (a link space leads to another address). Any visibility: a member who cannot read it lands on the community home (3.11).
3. Deleting the space empties the setting (`nullOnDelete`). A personal community has no setting (400 on the whole request): it has no new members.
4. Reason: a community has one welcome place. A space is the unit that members know, read and that `space_visits` already records (fact 13).
5. Refused: a page of a pages space, or a post, as the landing. It needs a second kind of target and its own visit record; it can come with #1399 point 4 (section 10).

### 3.10 Where the landing applies

1. After an invitation by mail or from a file: the link of the invitation answers with a redirect to the landing (fact 7), with the banner "Welcome to <name>" of today. The link of the invitation holds no page of its own.
2. After a join through an invite link: the same.
3. After an open join: the page that the person was reading wins when it is a page that every visitor reads (a public space, a post, a page or lesson, a resource or an event of a public space, and the way in of a comment): the button reloads it, as today. From the public page of the community and from the page without access, the person goes to the landing. The page without access names nothing that the person can read (`documentation/architecture/roles-and-permissions.md`, "The page without access"), so it holds no destination.
4. The open join through the API answers with the community, which now holds `landing_space` (section 7): an API client decides where to go.
5. Reason: ADR 0057 makes the page that a person was reading their destination. A join keeps that rule: the page wins when it is a page they read; the landing fills the gap when there is none. This is how an address check link that carries its own landing composes with the landing of the community: that link brings the person back to the public page, the person joins there, and the page wins.
6. Refused: the landing after every join, also from a public post. The person who pressed "Join to comment" under a post would lose the post.

### 3.11 The landing is always a page that the member reads

1. `Landing::afterJoin(User $member, Community $community): string`, in `App\Support\Landing`, gives the address of the landing space when the setting holds a space that is not a link space and `SpacePolicy::view` is true for the member; else the address of the community home. It runs after the commit of the join, so the marked groups and the groups of the way in count. Like the rest of the class, it chooses an address and writes nothing.
2. A member never lands on the page without access, on a 403 page or on a lock page.
3. A space that only an entitlement rule opens is not readable yet at that moment (fact 5): the member lands on the community home. The settings warn about it (6.1.4).
4. Visitors and the public pages are not concerned: a visitor is never a new member, and the public page of a community does not read the setting.
5. Reason: the promise is a welcome, and a refusal is the opposite. The check is the same as the one of the address check (fact 8).

### 3.12 The landing does not change the sign-in

1. The address check, the sign-in link (ADR 0057), the sign-in with a password or a provider, and "return to where I was" (fact 9) do not change.
2. ADR 0057 consequence 12 named `Landing::remember()` as the place of the first page of new members. A person who signs up is never a member at the address check (ADR 0057 consequence 5), so `remember()` never sees a new member. The first page belongs to the join: `Landing::afterJoin()` sits beside `remember()`, and the new ADR amends consequence 12.

### 3.13 A member who comes back

1. Until the owner answers question 1, a member who opens a community from the dashboard arrives on the community home, as today. The landing space is the first page only.
2. If the owner chooses the other answer, the community cards of the dashboard link to the landing that `Landing::afterJoin()` gives for that member (the dashboard reads it with the communities). A sign-in still goes to the intended address, else the dashboard. The address of the community home never redirects, so the card and "Catch up" stay reachable through the name of the community in the breadcrumb. Slice O3 then holds it.
3. #1399 point 4 ("the home page is the feed, or a chosen space or page") overlaps this choice. With the recommended answer, #1399 keeps point 4. With the other answer, this design does point 4 for spaces, and #1399 keeps a page as the target.

### 3.14 The card has one stored state per membership

1. `community_members.getting_started`: `open`, `hidden` or `done`, or null. Null means "no card": the members who joined before this feature, the former owner after a transfer, and any row that a join did not write.
2. The three joins write `open` when they insert the row. A member who accepts an invitation keeps their state.
3. Nothing about the steps is stored: they tick from data that exists (3.15).
4. Reason: the steps are per community (the landing space and the first post are in one community), so the state belongs to the membership. A leave and a removal delete the row (fact 6), so the state goes with them, with no new code. A null for the older members means that nothing changes for them, with no change of data in the migration.
5. Refused: a column on the account. One card for all communities would tick "first post" in one community for another. Refused: a row per step. It stores what the data already says. Refused: `open` written for every current member by the migration: every member of a running community would see a card made for newcomers.

### 3.15 The three steps and where each tick comes from

1. "Complete your profile": done when the account has a picture (`users.avatar_path` is not null) or a headline that is not empty after trimming (`user_profiles.headline`). It belongs to the account, so a member with a complete profile finds it done at once.
2. "Read <name of the landing space>": shown only when the community has a landing space that the member reads (3.11). Done when a row of `space_visits` exists for the member and that space. A visit of the community home does not count. Without a landing space, or when the member cannot read it, the card has two steps.
3. "Write your first post or message": done when the member is the author of a post, a comment or a chat message of the community (a chat message of a chat space, or a direct message), at any time. A notice of a leave does not count (`notice` is null). A page, a lesson, a resource, an event and a reaction do not count.
4. Reason: three questions to the database that need no new data. A row that the member deleted still counts: the member did write, and the card is not a judge.
5. The first post needs an index: `(author_id, community_id)` on `posts`, `comments` and `chat_messages` (fact 15). The same index serves the `nullOnDelete` of an account deletion on these tables.
6. Refused: count the resources, as a "contribution". The step is about speaking to people, as the UI review wrote it.

### 3.16 Who sees the card

1. A member whose state is `open`, in a shared community. The owner has no membership row (fact 10): an owner never sees this card. The next step of a new owner is #1575 point 2.
2. An admin or a moderator who joined by an invitation sees it, like any new member.
3. A person who comes back after a leave or a removal sees it again (a new row, `open`), with the steps that their data already ticks. Their visits went with the leave (fact 6), so "Read" starts again.

### 3.17 Where the card shows, beside #1575 and #1399

1. The community home: the first card of the main column, above "Catch up" (fact 16). Its prop `gettingStarted` is null for anyone else.
2. The dashboard: one card, for the newest membership (by the date of the join) whose state is `open`, with the name of its community and a link to it. The other open cards show on the home of their community.
3. Not on the landing space and not on the other pages of a space. The first page of a new member is the landing space; the step "Read" ticks there, so the card shows one step done on the next visit of the home or of the dashboard.
4. #1575 point 1 (a welcome card for a person who has only the personal community) and this card never show together: this card needs a membership of a shared community, that one needs none. #1575 point 2 (an owner with no spaces) concerns an owner, who never gets this card. #1575 owns the empty states and the search and filter of the dashboard.
5. #1399 builds the feed of the community home. It keeps this card first in the main column, then "Catch up", "Next events" and the feed. Its "welcome banner by the managers" is a welcome message, out of 1.0 (section 10).
6. Reason: the UI review placed the card on these two pages, and the two issues share them; one order of the cards and one border per issue avoid two first-run messages.

### 3.18 Hide, show again, done

1. "Hide" sets `hidden`, on both pages at once. The card leaves the page, and a status line says where to find it.
2. The page "About" of the community shows, for a member whose state is `hidden`, a section "Getting started" with the count of the steps done and the button "Show on the community home", which sets `open`.
3. When the server reads the three steps (or two) as done for an `open` card, it writes `done` through the action of 3.20, once. The page that read it still shows the card one last time, with every step ticked and "You are all set". Then the card never comes back for that membership, also when a step later reads as not done (a deleted picture).
4. A `hidden` card stays `hidden`: the page "About" reads its steps for the count, and nothing writes `done` while it is hidden.
5. Reason: the review asked for a card that goes away once done, and comparable tools keep a dismissed checklist reachable. The page "About" is the page of the community that every member reads (`CommunityPolicy::view`), and its place does not depend on the account menu, which has no community.
6. Refused: the account menu. It is shared by all communities, and the card belongs to one.

### 3.19 No live update

1. The card reads its steps when the page loads. A step that a member does in another tab ticks at the next load.
2. Reason: rules.md, Architecture rule 8 (no polling), and a broadcast per step for a hint that a page load shows.

### 3.20 API parity

1. Every setting and every read has its route (section 7): the setting (`GET`, `PUT .../onboarding`), the landing for a member (`landing_space` in the community), the mark on a group (`for_new_members`), the card of a community (`GET`, `PATCH .../getting-started`) and the open cards of the account for the dashboard (`GET user/getting-started`).
2. The abilities that exist cover them: `communities:read` and `communities:write`, plus `groups:write` for a change of the marked groups (3.2.2). Reason: the setting is a setting of the community, and the card is the state of a membership, which the join and the leave already write with `communities:write`.
3. Refused: new abilities `onboarding:*`: a token for the settings of a community would need two choices for one screen.

## 4. The data model

1. `access_groups.for_new_members`: boolean, not null, default false.
2. `communities.landing_space_id`: `spaces`, nullable, `nullOnDelete`. The action checks that the space is of the same community and not a link space; `Landing::afterJoin()` checks the type and the access again, so a value that is no longer valid gives the community home.
3. `community_members.getting_started`: text, nullable, with a check constraint (`getting_started IN ('open', 'hidden', 'done')`), and the enum `KnowiiGettingStartedState`. No new table, no `cuid`: it is a field of a row that has one.
4. Indexes `(author_id, community_id)` on `posts`, `comments` and `chat_messages`. An index takes a lock on its table while it is built: acceptable at the size of today; the other way is `CREATE INDEX CONCURRENTLY` in a migration outside a transaction.
5. No new constant: the marks are bounded by `MAX_ACCESS_GROUPS_PER_COMMUNITY`.
6. New code: the ability `CommunityPolicy::manageOnboarding`; the action `UpdateOnboarding` behind `UpdatesOnboarding` (one transaction: the marks of the community and the landing space, the refusals of 3.2, 3.3 and 3.9); `OnboardingResource`; `NewMemberGrants::lockDefaults()`; `Landing::afterJoin()`; `App\Support\GettingStarted` (reads the state and the steps of one membership, with a fixed number of queries: the membership, the profile, one visit, three `exists` questions); the action `UpdateGettingStarted` behind `UpdatesGettingStarted` (hide, show, and the write of `done`); `GettingStartedResource`.
7. The marks and the landing space are in the community export (the landing space by its `cuid` in the head, `for_new_members` on each access group). The state of the card is in the member export (section 8), not in the community export: it is a state of the member, as the choice of ADR 0063 decision 19.

## 5. What each way to join gives

"The marks" means the marked groups without a rule, read in the transaction of the join. "Landing" means `Landing::afterJoin()` (3.11).

| #   | Way in                                                                          | Access groups                                                                         | First page                                                           | Card                     |
| --- | ------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------- | -------------------------------------------------------------------- | ------------------------ |
| 1   | Invitation by mail, accepted by a person who is not a member                    | the marks and the groups of the invitation (also a group that a rule feeds, ADR 0061) | landing                                                              | `open`                   |
| 2   | Invitation from a file, and the import of #1396 (it creates invitations)        | the marks and the groups of the row                                                   | landing                                                              | `open`                   |
| 3   | Invitation accepted by a person who is already a member                         | the groups of the invitation only (fact 2)                                            | the community home, as today                                         | unchanged                |
| 4   | Invite link                                                                     | the marks and the groups of the link (never one that a rule feeds)                    | landing                                                              | `open`                   |
| 5   | Open join from the public page of the community or from the page without access | the marks                                                                             | landing                                                              | `open`                   |
| 6   | Open join from a public page in a space, or "Join to comment"                   | the marks                                                                             | the same page, reloaded                                              | `open`                   |
| 7   | Open join or invite link through the API                                        | as rows 4 and 5                                                                       | the answer holds `landing_space`; the client goes                    | `open`                   |
| 8   | An entitlement rule                                                             | not a way in (fact 5); after any join its groups come by rule, within seconds         | not concerned; a space that only a rule opens is not the landing yet | not concerned            |
| 9   | Return after a leave, by any way in                                             | the marks again, and the groups of that way in                                        | as that way in                                                       | `open` again             |
| 10  | Return after a removal (an invitation, or "May join again" then a way in)       | the marks again, and the groups of that way in                                        | as that way in                                                       | `open` again             |
| 11  | The owner who creates a community                                               | none (the owner reads every space)                                                    | as today (#1575 point 2)                                             | none (no membership row) |
| 12  | The former owner after a transfer of the ownership                              | none: not a join                                                                      | as today                                                             | none (null)              |
| 13  | A member who joined before the feature, or before a group got its mark          | unchanged                                                                             | unchanged                                                            | none (null)              |

Cases where the answer rests on a judgment, for the critic: row 3 (an invitation to a member is not a join, so no marks and no landing); row 6 (the page that the person reads wins over the landing); row 8 (the landing is checked before the queued read of the rules, so a paid welcome space that only a rule opens gives the community home); row 12 (a transfer writes a membership row but is not a join).

## 6. Screens

### 6.1 The setting "New members"

1. A section of the community settings, after "Who can join" (fact 11), for the people of `manageOnboarding`, in a shared community. Title "New members". Text under it: "What every person who joins gets, from now on. It never changes the members who are already here."
2. "Access groups for every new member": a `fieldset` with this legend and one checkbox per access group, by name. A group that a rule feeds is a disabled checkbox with the text "An entitlement rule feeds this group: new members do not get it from here." Under the list: "Whatever the way in: an invitation, an invite link or a join by themselves." With no group: "No access group yet." and a link to the section "Access groups".
3. "Landing space": a select, "The community home" first, then the spaces by space group, without the link spaces. Under it: "Where a new member lands after joining. A member who cannot read this space lands on the community home."
4. A warning (`Callout`, warning) when the chosen space has the visibility `groups` and no checked group opens it: "Some new members cannot read this space. They land on the community home." When an entitlement rule opens it: the same text, plus "A group that a rule gives comes a few seconds after the join."
5. "Save" sends one `PUT` (section 7). Errors show next to their field with `role="alert"`, and the focus stays. After the save, a status line says "Saved". A changed form asks before the manager leaves the page ("Discard your changes?").
6. The access group manager shows the text "Every new member" next to the name of a marked group, for the readers of the groups (`viewAccessGroups`). It is text, not a color or an icon alone.

### 6.2 The card on the community home

1. A `section` named by its heading, "Getting started" (`h2`), first in the main column.
2. Under the heading: "A few steps to find your way around. Each one ticks itself when you do it." Then the progress as text: "1 of 3 done" (or "of 2").
3. An ordered list of the steps. Each item: an icon (a check, or an empty circle) with `aria-hidden`, the visually hidden word "Done:" or "To do:", the step name, and a line of help:
   1. "Complete your profile", a link to the profile settings. Help: "Add a picture or a headline so members know who you are."
   2. "Read <name of the landing space>", a link to the space. Help: "The team put the essentials there."
   3. "Write your first post or message". Help: "Say hello, ask a question or answer someone." It is a link to the landing space when the member may write there (`SpacePolicy::contribute`); else no link.
4. A button "Hide", with the help "You can show it again from the About page." tied by `aria-describedby`.
5. After "Hide": the card is replaced by a status line (`role="status"`, focusable with `tabIndex -1`, and it gets the focus): "Getting started is hidden. You can show it again from the About page of <community>." with "About" as a link. The line is gone at the next load. If the request fails, the card stays and an error shows under the button with `role="alert"`; the focus stays on the button.
6. The last time (3.18.3): the heading "You are all set", the text "You finished getting started in <community>.", the three ticked steps, and a button "Close", which removes the card on this page only and moves the focus to the page title. The server already stored `done`.

### 6.3 The card on the dashboard

1. Above "My Communities", the same card with the heading "Getting started in <community>" and one more link, "Open <community>", to the community home.
2. "Hide" acts on that membership; the next load shows the next open card, if there is one.

### 6.4 The section on the page "About"

1. For a member whose state is `hidden`: a section "Getting started", the text "2 of 3 steps done.", and the button "Show on the community home". After the click, the status line "Shown on the community home." (`role="status"`), with a link to it.
2. For any other state, or another reader: nothing.

### 6.5 Texts

All in sentence case and American spelling. The words of 6.1 to 6.4 live in one module `onboarding-texts.ts`, next to the texts of a join (#1578 builds that module for the join and the leave).

### 6.6 Keyboard, screen reader, themes, small screens

1. Every action works with the keyboard alone, with a visible focus (rules.md, Front-end rule 3). A busy "Save", "Hide" or "Show" uses `aria-busy` and keeps the focus (Front-end rule 12).
2. A screen reader hears the heading, the progress, "list, 3 items" and, per item, "Done: Complete your profile, link". No step is announced when it ticks: it ticks at a load.
3. Both themes and forced colors: brand tokens only; the state of a step is a word (visually hidden) and an icon, never a color alone.
4. At 360 px: one column, the card at the full width, the steps stacked, links of 44 px on small screens (Front-end rule 9), no horizontal scroll, usable at 400% zoom.
5. Release test of each screen slice, as the events design (11.6): axe in the Vitest tests of the setting, the card and the section of "About"; a written keyboard script (choose the marks and the landing space, save; hide the card, find it on "About", show it again); NVDA with a desktop browser and VoiceOver on a phone; 360 and 1920 px, both themes, forced colors, 400% zoom.

## 7. The API

Routes under `/api/v1` (`app/ApiRoutes.php`, ADR 0011). Each has a Bruno request, its OpenAPI text and Pest tests (`BrunoCollectionTest`, `OpenApiDocumentTest`, `ApiTokenAbilitiesTest`), and the limit of requests of ADR 0073 (the default API limiter).

| Method and path                                                                   | What                                                                             | Ability                                                        | Who                  |
| --------------------------------------------------------------------------------- | -------------------------------------------------------------------------------- | -------------------------------------------------------------- | -------------------- |
| `GET communities/{community}/onboarding`                                          | the marked groups and the landing space                                          | `communities:read`                                             | `manageOnboarding`   |
| `PUT communities/{community}/onboarding`                                          | replaces both                                                                    | `communities:write`, and `groups:write` when the groups change | `manageOnboarding`   |
| `GET communities/{community}`                                                     | adds `landing_space` for a member                                                | `communities:read`                                             | as today             |
| `POST communities/{community}/membership`, `POST invite-links/{token}/membership` | the community of the answer holds `landing_space`                                | as today                                                       | as today             |
| `GET communities/{community}/access-groups`, `.../access-groups/{accessGroup}`    | adds `for_new_members`                                                           | `groups:read`                                                  | as today             |
| `GET communities/{community}/getting-started`                                     | the card of the member in this community                                         | `communities:read`                                             | a member with a card |
| `PATCH communities/{community}/getting-started`                                   | `state`: `hidden` or `open`                                                      | `communities:write`                                            | a member with a card |
| `GET user/getting-started`                                                        | the open cards of the account, newest join first (the dashboard takes the first) | `communities:read`                                             | the account          |

1. The answer of `GET .../onboarding`: `access_groups` (a list of `cuid`, `name`, `fed_by_rule`) and `landing_space` (`cuid`, `name`, `slug`, `type`, `visibility`, or null).
2. The body of `PUT .../onboarding`: `access_groups` (a list of cuids of the community, a duplicate counts once) and `landing_space` (a cuid, or null). Both are required: the request replaces the setting. Refusals, in order: 404 for a community that the reader cannot see; 403 without `manageOnboarding`, or for a token without `groups:write` when the list of groups differs from the stored one; 400 for a personal community (on `community`), an unknown group or a group of another community (`access_groups.2`), a group that a rule feeds (3.3.1), an unknown space, a space of another community or a link space (`landing_space`). It answers 200 with the setting.
3. `landing_space` in the community: `cuid`, `name`, `slug`, for a member who reads that space, else null. It is never in the public shape of a community (`CommunityResource`, the branch of a person who is not a member).
4. The answer of `GET .../getting-started`: `state` (`open`, `hidden` or `done`), `steps` (a list of `key`: `profile`, `landing_space`, `first_post`; `done`; and for `landing_space`, the `space` with `cuid`, `name` and `slug`), `done_count` and `total`. A read that finds every step done for an `open` card writes `done` (3.18.3) and answers it.
5. Other answers of `GET` and `PATCH .../getting-started`: 404 for a member without a card (the owner, a membership from before); 403 for a person who is not a member, as `catch-up` (members only, ADR 0048 point 8). `PATCH` with `state: done` or another value: 400; on a card that is `done`: 422 "Getting started is done".
6. Constants in `ApiRoutes.php` and `constants.ts`: `COMMUNITY_ONBOARDING`, `COMMUNITY_GETTING_STARTED`, `USER_GETTING_STARTED`.
7. `PATCH .../access-groups/{accessGroup}` does not take `for_new_members`: one writer for one setting, as `show_locked` in the locked spaces design.
8. `documentation/api/README.md` lists the routes; the docblock of the open join ("Joining gives no access group", fact 2) says that it gives the marked groups.

## 8. Personal data and the legal part

The words below are proposals. The owner reads all legal words once before the first deployment.

1. What is new: one state per membership, `getting_started` (open, hidden or done). It is personal data of the member (rules.md, Data rule 10).
2. What is not new: the ticks are computed from data that the policy already lists (the picture, the headline, the visits of spaces, the content). The marks and the landing space are settings of a community. A group that a mark gives is a membership of an access group, which the policy lists, and its row is `manual` like a hand add: nothing records that it came from a mark.
3. Who reads the state: the member only (the pages, the API). No manager, no list, no count.
4. Life: while the membership exists. A leave and a removal delete the row (fact 6); an account deletion deletes it by the cascade of `community_members.user_id`. No retention period and no prune step: it lives with the membership, like the follows and the levels (`config/retention.php` says so in a comment).
5. Exports: the member export adds `getting_started` to each membership (`memberships`, fact 17), and its read-me names it. The community export holds the settings (4.7), not the state.
6. Proposed words for `resources/legal-templates/policy.md` and `deploy/knowii.net/legal/policy.md`, section 2, item 3 (Communities), after "the level that you chose for each space (...)": "the state of the "Getting started" card of each community that you joined (shown, hidden by you, or done),".
7. Section 2, item 7 (Data that we get from other people), after the sentence about the invitations: "The managers of a community can also choose access groups that every new member gets when they join."
8. Section 5, item 12, becomes: "Follows, mutes, space levels and the state of the "Getting started" card: while you are a member of the community."
9. Proposed change of the register of processing, which the operator keeps outside the repository: the line of the memberships of communities adds "the state of the Getting started card" to its data. Purposes, legal bases, recipients and periods do not change. The data processing agreement does not change: it is community data, processed for the community, like the follows and the levels.

## 9. Slices

Each slice fits one pull request. Server first, then screens. After each slice, every state of `main` is correct; it is only incomplete. Slices O1 to O3 change the joins: they go after #1578 is merged, or rebase on it.

1. Slice O1, "The setting of new members" (server, M). Scope: the new ADR with its number and the "amended by" line of ADR 0057; the migration of 4.1 and 4.2; `manageOnboarding` and its rows in `PolicyTest` and in `roles-and-permissions.md` ("Choose the access groups of every new member and the landing space": owner and admins); `UpdateOnboarding` with its contract; `OnboardingResource`; `GET` and `PUT .../onboarding`; `for_new_members` in the resource of an access group; the community export; the word "onboarding" in `naming.md`; Bruno, OpenAPI, `documentation/api/README.md`. Tests: each refusal of 7.2 in its order; a token with and without `groups:write` (a change of the groups, and a save of the same groups); the empty setting after a delete of the space (`nullOnDelete`) and of a group; a rule added after the save leaves the mark and gives `fed_by_rule`; the export; `ApiTokenAbilitiesTest`. Nothing changes at a join yet.
2. Slice O2, "New members get the marked groups" (server, S). Scope: `NewMemberGrants::lockDefaults()`, its call in the three joins (3.4), `JoinGrants::apply()` in `JoinCommunity`, the docblocks of the open join and of `MemberApiController::join`, `backend.md` "Access groups". Tests, in `CommunityJoinTest`, `InviteLinkTest` and the tests of the invitations: each row of section 5 for the groups; the union with the groups of the way in, counted once; a member who accepts an invitation gets no mark; a group that a rule feeds is skipped; a return after a leave gets the marks again; a hand removal after the join, and no group back at the next request; a transfer of the ownership gives none; a mark added later gives nothing to current members; `AccessGroupsChanged` and `SpaceTreeChanged` once per join.
3. Slice O3, "The landing after a join" (server and the join button, S). Scope: `Landing::afterJoin()`; the redirects of the link of an invitation and of the invite link page; `landing_space` in `CommunityResource` and in its schema; the prop of `JoinCommunity` that says whether the page stays or the landing comes (3.10.3), set on the public page of the community and on the page without access; the answer to question 1 if it is the other one (3.13.2). Tests: `LandingTest` and the join tests: a landing space that the member reads; one that they cannot read, a link space stored by hand, a deleted space, a space that only a rule opens (each gives the community home); the banner after an invitation; the open join from a public post stays on the post; Vitest for the button (both cases).
4. Slice O4, "The state of the card" (server, M). Scope: the migration of 4.3 and 4.4; the joins write `open`; `GettingStarted`, `UpdateGettingStarted` with its contract, `GettingStartedResource`; the three routes; the props `gettingStarted` of the community home and of the dashboard and the prop of the page "About"; the member export and its read-me; the proposed policy words of section 8 in both policy files (rules.md, Data rule 10), for the reading of the owner before the first deployment; the comment in `config/retention.php`; the row "Hide or show one's own Getting started card" in `roles-and-permissions.md`. Tests: each step from its data (a picture, a headline, a blank headline does not count; a visit of the landing space, a visit of another space does not count; a post, a comment, a chat message, a direct message; a notice of a leave and content of another community do not count); two steps without a landing space or when the member cannot read it; `done` written once and kept when a step later fails; hide and show; the answers of 7.5; a leave deletes the state and a return gives `open`; the owner and an older membership get 404; the same number of queries with 3 spaces and with 30; the export.
5. Slice O5, "The setting on the screen" (screens, M). Scope: the section of 6.1 with its warning, and the marker of 6.1.6 in the access group manager. Tests: Vitest and axe; the release test of 6.6.5. Until it lands, a manager uses the API.
6. Slice O6, "The card" (screens, M). Scope: `GettingStartedCard` on the community home (6.2) and on the dashboard (6.3), the section of "About" (6.4), the texts module, the focus and the status lines. Tests: Vitest and axe for the card in each state (open with 2 and 3 steps, done, after "Hide", a failed request) and for the section; the release test of 6.6.5.

## 10. Later

1. A welcome message (a popup after the join): a text of the setting "New members", shown once on the first page that `Landing::afterJoin()` gives, as a flash prop like the banner of today.
2. A welcome email: a mail queued after the commit of the join, at the place of `EntitlementReads::afterJoin()`, on the mail queue of ADR 0054, with a text of the setting; it needs the groundwork of the email design (#1477, #1478).
3. A checklist that the managers write: steps of the managers stored with the setting, ticked by hand by the member (a stored state per step), shown on the same card after the three steps.
4. An own text of the invitation email, and a second version for a person who has an account: a field of the setting, read by the mail of the invitations (ADR 0019, ADR 0061).
5. Required profile fields: #1403; the step "Complete your profile" then reads the required fields of the community.
6. A product tour: #213; it starts from the card ("Take the tour").
7. "Give this group to every member": an action of the access group manager and of the API, separate from the mark (3.7).
8. Default notification levels for new members: the default levels of the spaces serve today (3.8.3); an override per community comes if a community asks for it.
9. An invite link with its own landing space: a field of the link that wins over the setting.
10. A page or a lesson as the landing, and a chosen home page: #1399 point 4.
11. The next steps of a new owner, and the owner home: #1575 point 2 and #1457.

## 11. Questions for the owner

1. When a member who already joined opens the community from the dashboard, where do they arrive: the community home, or the landing space? Recommended: the community home, because the "Getting started" and "Catch up" cards live there and #1399 makes it the feed of the community. For a member: with the other answer, every visit from the dashboard opens the welcome space, and the home is one click away through the name of the community.
2. Does the card go away by itself after some time when its steps are not done, for example 30 days after the join? Recommended: no in 1.0; the member hides it, and a member who stays quiet is the one who needs it most. For a member: with a time limit, a member who comes back after a month no longer sees the first steps on the home.
