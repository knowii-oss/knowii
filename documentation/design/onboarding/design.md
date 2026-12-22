# Onboarding of new members design for the Knowii Platform (2026-12-19)

Status: Approved (2026-12-20), with the question of section 11 answered as recommended; all six slices built. The release test of the screens (6.6.5) is [release-test.md](release-test.md). Tracking issue: #1398. Decision record: [ADR 0083](../../adr/0083-new-members-get-marked-access-groups-and-a-landing-space.md). It amends point 6 of [ADR 0044](../../adr/0044-public-spaces-for-visitors.md) (3.4.6) and consequence 12 of [ADR 0057](../../adr/0057-the-landing-after-the-address-check-travels-in-the-link.md) (3.12.2). It shares the dashboard and the community home with #1575 and #1399 (section 3.17), and the three joins with the audience import of #1396 (ADR 0079, section 9).

This design covers the reduced scope of #1398 that the owner decided on 2026-12-19 (the last comment of the issue): the access groups that every new member gets, the landing space, and the "Getting started" card of the UI review (proposal 1 for the look of the whole, findings R-S10 and R-S11). The welcome message, the welcome email, a checklist that the managers write, an own text of the invitation email, required profile fields and a product tour are out of 1.0; section 10 says where each one attaches.

The need is general: a community wants every person who joins to get the same base access (in the first community: the free tier) and to start in one place (a welcome space), and a new member wants to know what to do first. Nothing in this design is made for one community: every value is a setting of a community.

## 1. Facts about `main` at `dbc21817`

Facts read on `main` at `dbc21817` (the repository, not a run). Fact 22 reads the branch of the audience import (#1396, `feat/1396-import-audience` at `cfa36b02`), which is merged before any slice of this design.

1. Three actions make a person a member: `JoinCommunity`, the open join (`app/Actions/CommunityMembers/JoinCommunity.php:28-62`, the insert of the membership at line 50); `AcceptCommunityInvitation`, an invitation by mail or from a file (`app/Actions/CommunityMembers/AcceptCommunityInvitation.php:37-91`, the insert at lines 76-78, only when the person is not a member yet); `JoinCommunityThroughInviteLink` (`app/Actions/InviteLinks/JoinCommunityThroughInviteLink.php:77-130`, the insert at line 103). One more insert, in `TransferCommunityOwnership` (`app/Actions/Communities/TransferCommunityOwnership.php:89-91`), makes the former owner an admin: it is not a join.
2. The open join gives no access group (`JoinCommunity.php:22-24`; ADR 0044 point 6, `documentation/adr/0044-public-spaces-for-visitors.md:92`; `documentation/architecture/roles-and-permissions.md:175`; `documentation/api/Members - Join.bru:18`; the docblock of `MemberApiController::join`). An invitation and an invite link give their own groups and tags through `JoinGrants::apply()` in the transaction of the join (`AcceptCommunityInvitation.php:71-79`, `JoinCommunityThroughInviteLink.php:110-112`, `app/Support/JoinGrants.php:34-65`). An invitation also gives its groups to a person who is already a member, who keeps their role (`AcceptCommunityInvitation.php:79`, ADR 0061 decision 3).
3. `JoinGrants` adds a group through `AccessGroupMemberships::addManual()` (`app/Support/AccessGroupMemberships.php:27-34`): an upsert that sets the flag `manual`, so adding twice changes nothing. A hand removal clears `manual` and deletes the row unless a rule still gives the group (lines 42-60). After the commit, `JoinGrants` sends `AccessGroupsChanged` and `SpaceTreeChanged` once (`JoinGrants.php:58-62`).
4. An invite link refuses a group that an entitlement rule feeds (`app/Actions/InviteLinks/InviteLinkInputRules.php:114`), skips a group that a rule fed after the save (`JoinCommunityThroughInviteLink.php:110`), and its resource marks such a group `fed_by_rule` (`app/Http/Resources/InviteLinkResource.php:12`). An invitation may carry such a group, as a hand add for one person (ADR 0061 decision 4).
5. An entitlement rule makes nobody a member (ADR 0047, alternative 4). After each of the three joins, `EntitlementReads::afterJoin()` queues a read when the community has rules and the account is linked to the sign-in provider (`app/Support/EntitlementReads.php:39-52`): the groups of a rule (`by_rule`) come with that queued job, after the answer of the join. Every linked account is also read once a night (`entitlements:sync` at 02:30, `routes/console.php:24`).
6. A leave and a removal go through `Community::removeUser()` (`app/Models/Community.php:398-432`): the membership row, every access group of the community (lines 403-407), the tags, the record of a join through an invite link, and the visits of its spaces (line 427) go. A person who comes back starts with none.
7. After a join: the link of an invitation goes to the community home with the banner "Welcome to <name>" (`app/Http/Controllers/Inertia/CommunityInvitationController.php:30-31`); the page of an invite link goes to the community home (`app/Http/Controllers/Inertia/InviteLinkController.php:109-111`); the open join is an API call (`app/Http/Controllers/API/MemberApiController.php:102-107`), and the "Join" button reloads the page that the person reads (`apps/knowii/src/Components/Communities/JoinCommunity.tsx:72-79`). That button is on the public page of a community (`Pages/Communities/Public.tsx:45`), on a public space page (`Pages/Spaces/Show.tsx:142`), on the page without access (`Pages/Communities/NoAccess.tsx:50`) and in the way in of a comment (`Components/Comments/CommentWayIn.tsx:29`).
8. `App\Support\Landing` chooses the page after the address check and after a sign-in link (`app/Support/Landing.php:164-254`). Its pages are the routes of `ROUTES` (line 35): the community home and the pages in a space (a space, a post, a page, a resource, an event). The session keeps the link of an invitation and the page of an invite link (`KEPT_ROUTES`, line 56). A page in a space is the target only when `SpacePolicy::view` is true, else the community home (lines 244-251). It writes no table. ADR 0057 consequence 12 names `Landing::remember()` as "the place for a first page of new members".
9. A sign-in without an intended address goes to `/dashboard` (`config/fortify.php:76`); the address check to `/dashboard?verified=1` (ADR 0057 point 12). "Return to where I was" is the intended address of the session, which a guarded page writes (`app/Http/Middleware/AuthenticateIfPresent.php:69`).
10. `community_members` holds `id`, `cuid`, `community_id`, `user_id`, `role` and timestamps, unique per community and user (`database/migrations/2024_08_29_081029_create_community_members_table.php:15-24`). The owner has no row.
11. The settings of a community are columns (`join_policy`, `direct_messages_enabled`, `indexing_enabled`, `app/Models/Community.php:97-111`), each with its own route (`routes/api.php:144,146`) and its own policy ability: `manageJoinPolicy` and `manageInviteLinks` are the owner and the admins (`app/Policies/CommunityPolicy.php:79-92`). `CommunityResource` gives them to members (`app/Http/Resources/CommunityResource.php:41-65`). The settings page shows "Who can join" to the people of `canManageJoinPolicy` (`apps/knowii/src/Pages/Communities/Settings.tsx:122-128`).
12. A community has at most 50 access groups (`app/Constants.php:292`). `manageAccessGroups` is the owner and the admins (`CommunityPolicy.php:155-158`); `manageAccessGroupMembers` adds the moderators with `manage_members` (`documentation/architecture/roles-and-permissions.md:56-58`).
13. `space_visits` keeps one row per member and space with `visited_at` (`database/migrations/2026_11_16_150000_add_where_i_am_to_users_and_spaces.php:31-38`, ADR 0048 points 11 and 12). A visit is written when a member opens a page of the space, after the access check (`app/Http/Controllers/Inertia/SpaceController.php:47-52`), or writes in it.
14. The picture of a member is `users.avatar_path` (`app/Models/User.php:60`); the headline is `user_profiles.headline` (`app/Models/UserProfile.php:31`). Both belong to the account, not to a community.
15. `posts`, `comments` and `chat_messages` (the chat spaces and the direct messages share this table) each have `community_id` and a nullable `author_id` (`2026_11_09_140000_create_posts_table.php:17-21`, `2026_11_09_150000_create_comments_table.php:17-21`, `2026_11_10_110000_create_chat_messages_table.php:27-30`, `2026_11_10_140000_create_conversations.php:66`). None has an index on `author_id`. A chat message can be the notice of a leave (`notice = 'left'`, `2026_12_18_100100_add_notice_to_chat_messages.php:31`). A post or a comment that its author deletes is deleted, or stays as a marker without an author (`app/Models/Post.php:21-24`, `app/Models/Comment.php:24`).
16. The community home shows "Catch up", "Next events" and "Recent Resources" in its main column and the member count in its side column (`apps/knowii/src/Pages/Communities/Show.tsx:79-133`). The dashboard shows "My Communities", a search, a filter and the community cards (`apps/knowii/src/Pages/Dashboard.tsx:77-118`); its only data props are the communities and the limit of shared communities (`app/Http/Controllers/Inertia/DashboardController.php:31-36`).
17. The member export lists each membership with its role and the date of the join (`app/Actions/Users/ExportUser.php:264-274`). The community export writes the settings in its head (`app/Actions/Communities/ExportCommunity.php:134-147`) and each access group (lines 265-273).
18. The privacy policy (template `resources/legal-templates/policy.md`, section 2) lists the memberships and the access groups (item 3) and says that a manager chooses the groups and the tags of an invitation (item 7). Follows and levels live "while you are a member of the community" (section 5, item 12). Section 3, item 1 is the legal basis "to run your account and the communities you join".
19. A new token gets `user:read` and `communities:read` by default, never `user:write`, `communities:write` or `groups:write` (`app/Providers/JetstreamServiceProvider.php:236`). The personal choices of a member use `user:write` (the member list switch and the online status, `routes/api.php:105,107`) or `notifications:write` (the levels and the visits, lines 181-184).
20. A space has a default notification level that the managers set (ADR 0042 point 33). Nothing is written for a member at a join.
21. Related issues: #1575 (1.0: no next step for a new member or a new owner), #1399 (1.0: the feed of the community home; its point 4 is "the home page is the feed, or a chosen space or page"), #1457 and #213 (Later), #1403 (required profile fields, after the move), #1578 (merged as `fc4ebedd`: the texts of a join and a leave, in `apps/knowii/src/Components/Communities/membership-texts.ts`).
22. The audience import (#1396, ADR 0079) changes the joins. `CarriedMemberListChoice::applyAtJoin()` runs in the transaction of each of the three joins, right after the insert of the membership; in `AcceptCommunityInvitation` only when the person becomes a member now (a variable `$joins`), and the contract of `accept()` still returns the community only. Both API join answers add `metadata.hidden_from_member_list`. The link of an invitation and the invite link page add a sentence to the banner "Welcome to <name>" when the join hid the person. `JoinCommunity.tsx` shows that sentence in a toast that stays until it is dismissed. The import creates invitations only, refuses a group that a rule feeds, and adds sentences to item 7 of section 2 of both policy files. Its runbook is `documentation/runbooks/audience-import.md`.
23. One action writes the entitlement rules of a group: `SetAccessGroupRules`, in one transaction (`app/Actions/AccessGroups/SetAccessGroupRules.php:47-54`).
24. The page without access is rendered at the address that the person opened (`app/Support/NoAccess.php:35-44`, `app/Exceptions/NoAccessException.php:30-41`): a page in a space, the member list, or the home of a community without a public page. The "Join" button on it reloads that address (fact 7).
25. `User::isInAccessGroupOf()` reads `$this->accessGroups`, loaded once per request (`app/Traits/HasCommunities.php:86-99`). The joins load `communities` again, not `accessGroups` (`JoinCommunity.php:54`, `JoinCommunityThroughInviteLink.php:122`).
26. `JoinCommunity` locks the community `FOR UPDATE` and has no new attempt (`JoinCommunity.php:34-51`). The invitation and the invite link lock it `FOR KEY SHARE`, with 3 attempts (`AcceptCommunityInvitation.php:55-59`, `JoinCommunityThroughInviteLink.php:86-87`).
27. `CommunityResource` is the shape of a community on every community page and in the list of the dashboard. `withLargeFields()` adds `unread_direct_messages` only (`CommunityResource.php:59-62`); both join answers use it (`MemberApiController.php:106`, `app/Http/Controllers/API/InviteLinkJoinApiController.php:67`).
28. A new check constraint on a large table is added `NOT VALID` and validated after, outside the transaction of the migration (`2026_12_18_100100_add_notice_to_chat_messages.php:12-37`).

## 2. The promise

What a new member can read: "When you join, you get the access that every member of this community gets. You go back to the page that you opened, or you start in the place that the team prepared. A short card shows three first steps. Each one ticks itself when you do it. Hide the card when you want; it goes away by itself when you are done."

What a manager can read: "Choose the access groups that every new member gets and the space where new members land. It applies to every way in, from now on. It never changes the members who are already here."

## 3. Decisions

Each decision has its reason and the option that was refused. Decisions 3.2 (who sets it), 3.15.2 (the step "Read" done at the landing), 3.15.3 (what counts as a first post), 3.16.3 (the card again after a return) and 3.18.2 (the page "About" to find the card again) were taken under the standing rule of the project: the owner left the choices of the UI review to the maintainers (comment of 2026-11-17 on #1398), and can overrule each. The default page of a member who comes back is decided by #1399 point 4 (3.13).

### 3.1 The groups of every new member are a mark on the access group

1. An access group has the mark "Every new member gets this group" (`access_groups.for_new_members`). The managers set the marks of a community in one setting, "New members", with the landing space (3.9).
2. Reason: it is a yes or no per group. A deleted group takes its mark with it, and the export of a group carries it. The limit of 50 groups per community (fact 12) is the limit of the marks.
3. Refused: a link table between communities and groups, one more table for one yes or no per group. Refused: a JSON list of group identifiers on the community, a list without a foreign key (rules.md, Data rule 2).

### 3.2 Who sets it

1. The owner and the admins: a new ability `CommunityPolicy::manageOnboarding` (`CommunityRoles::isOwnerOrAdmin`, like `manageJoinPolicy` and `manageInviteLinks`, fact 11). The same people choose the landing space. No new moderator right (ADR 0017, point 1).
2. A personal API token that changes the list of groups also needs `groups:write`, as for the groups of an invitation or of an invite link (ADR 0061 decision 2, ADR 0062 decision 5).
3. Reason: a mark gives a group to every future member through every way in, the open join and the invite links included. It is a door for everyone, like "Who can join" and the invite links, which ADR 0062 (decision 9) gives to the owner and the admins for this reason.
4. Refused: the moderators with `manage_members`. They give groups to one invitation at a time, for a person they name; a mark gives a group to anyone who joins. Refused: the moderators with `manage_spaces` for the landing space alone: one section, one right.

### 3.3 A group that a rule feeds is never marked

1. The setting refuses a group that an entitlement rule feeds (400: "A group that an entitlement rule feeds cannot go to every new member"), whether the feature of ADR 0047 is on or not. There is no exception for a group that was marked before.
2. A rule that a manager adds to a marked group wins. In the same transaction, `SetAccessGroupRules` (the one writer of the rules, fact 23) clears the mark of the group. The rule editor says it before the save (6.1.7). Then the setting "New members" shows the group as a checkbox that cannot be checked, with the line "An entitlement rule feeds this group: new members do not get it from here." When the last rule of the group goes, the mark does not come back: a manager checks it again.
3. So a marked group never has a rule. The form never holds a checked group that the server refuses, and a client that sends the stored setting back always gets 200. The join still reads only the marked groups without a rule (3.4.1): the query of the invite links, as one more guard.
4. A join that commits before the rule keeps the group: it was a free group at that moment, as for a hand add. The rule never touches `manual` (ADR 0047 decision 14).
5. Reason: a paid group follows what a person owns (ADR 0047). A group that every new member gets is free by definition. The rule is the later decision and the stronger one. One writer of the rules makes the clear one update in its transaction.
6. Refused: keep the mark and skip the group at the join (the rule of the invite links, fact 4). The form then holds a checked group that the `PUT` refuses, and a client that drops it changes a setting that the manager did not touch. Refused: refuse the rule while the mark is there: the manager would have to open another section first. Refused: give the group by the mark and let the rule take it back at the next sync: the rule never touches `manual`, so the paid group would stay.

### 3.4 The groups are given at the join, by hand, with the groups of the way in

1. In each of the three joins (fact 1), in the transaction, right after the insert of the membership, `App\Support\NewMemberGrants::lockDefaults($community)` reads the marked groups without a rule, with a shared lock. The join passes them to `JoinGrants::apply()` together with the groups of the invitation or of the link. `JoinCommunity` calls `JoinGrants::apply()` for the first time. `AcceptCommunityInvitation` reads the marks only when the person becomes a member now (its variable `$joins` after #1396, fact 22).
2. After #1396, the order in the transaction of each join is: the insert of the membership (with `getting_started = 'open'`, 3.14), the groups (the marks and the groups of the way in, through `JoinGrants::apply()`), then the carried choice of the import (`CarriedMemberListChoice::applyAtJoin()`). The two write different rows: the groups write `access_group_members`, the choice writes the account and the invitations. A person whose imported invitation carries the choice to be hidden gets the marks and the choice at every way to join, and the groups of the row through the link of the invitation (section 5, row 2).
3. The membership is `manual` (`addManual`, fact 3). A group that the way in also gives counts once.
4. A role does not change anything: a person invited as an admin or a moderator gets the marked groups too.
5. `AcceptsCommunityInvitations::accept()` tells its caller whether a membership was made: it returns a small value `AcceptedInvitation` (`community`, `joined`), with `joined` from `$joins`. The link of the invitation needs it for the first page (3.10.1, section 5 row 3).
6. ADR 0044 point 6 said "Joining gives no access group". ADR 0083 amends it. The new words of point 6: "Joining gives the access groups that the managers marked for every new member (amended by ADR 0083), and no other group by itself." The rest of point 6 stays. The slice that brings the ADR (O1) edits point 6 in place and adds "amended by" to the status line of ADR 0044.
7. Reason: one place for the grants of a join, one transaction, the existing events after the commit (fact 3). A group deleted during the join is skipped, as today.
8. Refused: the groups of an invitation or a link replace the marked groups. A manager who invites a buyer of a paid group would then have to add the free group by hand to every invitation.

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
2. Reason: a mark that gives a group at once to hundreds of members changes who reads which spaces with no undo, and the rows would look like hand adds. It follows ADR 0062 decision 8: a change of an invite link changes nothing for the people who joined before. The need is the first community, whose members all join through the import (#1396), so they all get the marks at their join. A manager who wants every current member in a group uses the access group screen or the API today, and a "Give this group to every member" action comes later (section 10).
3. For the first community, the managers set the marks before the import sends its invitations, and slice O2 is deployed before that day. `documentation/runbooks/audience-import.md` gets that step (slice O2).
4. Refused: apply a new mark to every member at the save, with a confirmation. A bulk change of access hidden in a setting.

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

### 3.10 Where a person goes after a join

1. After an invitation by mail or from a file, accepted by a person who becomes a member: the link of the invitation answers with a redirect to `Landing::afterJoin()` (3.11), with the banner of today ("Welcome to <name>", and after #1396 the sentence of the carried choice when the join hid the person). The link of an invitation holds no page of its own. A person who was a member already goes to the community home with the banner, as today (`AcceptedInvitation::joined` is false, 3.4.5).
2. After a join through an invite link: the same redirect, with the banner of #1396 when the join hid the person, else none, as today.
3. After an open join with the button: the button sends the address of its page (`window.location.pathname`), and the answer gives the target (`metadata.landing`, 7.3). When that address is a page in a space (a space, a post, a page or a lesson, a resource, an event) and the member reads that space now, the target is that page: the button reloads it, as today, and the focus goes where it goes today (the comment field under a post, else the title). This covers a public page and the page without access of an item: a person who followed a link to a post of a `members` space reads the post after the join. Any other address gives the landing: the public page of the community, the page without access of the home or of the member list, and a page in a space that the member still cannot read.
4. After #1396, the toast that says that the join hid the person shows before the move to the landing, and it stays until it is dismissed (the `<Toaster>` is mounted once, in `main.tsx`).
5. An API client: the open join takes an optional `from` (a path), and both join answers hold `metadata.landing` (7.3). The client decides where to go.
6. Reason: ADR 0057 makes the page that a person was reading their destination. A join keeps that rule: the page wins when the member reads it, and the landing fills the gap when there is none. So the landing space is for a join that starts with no item: an invitation, an invite link, the join button of the community page. An address check link that carries its own landing composes with it: that link brings the person back to the page, the person joins there, and the page wins.
7. Refused: the landing after every join. The person who pressed "Join to comment" under a post, or who joined from the page without access of a post, would lose the post. Refused: a prop per page that tells the button to stay or to go: the server decides once, for the screen and for the API.

### 3.11 The target of a join is always a page that the member reads

1. `Landing::afterJoin(User $member, Community $community, ?string $from = null): string`, in `App\Support\Landing`. It runs after the commit of the join. It first loads the `communities` and the `accessGroups` of the account again (fact 25), so the marked groups and the groups of the way in count.
2. When `$from` is a page of `Landing::ROUTES` in this community, other than the home, and its space exists, is not a link space, and `SpacePolicy::view` is true for the member: that page. The checks are the ones of `remember()` today (`pathOf()`, the community slug, the space, fact 8). The space is checked, not the item: the page answers with its own rules.
3. Else the landing space, when the setting holds a space that is not a link space and `view` is true for the member. Else the community home.
4. It asks `view` only. Unlike `remember()` after the locked spaces (their slice 2 accepts `viewLocked` for the sign-in, row 28 of that design), it never gives a lock page. A member never lands on the page without access, on a 403 page or on a lock page. Like the rest of the class, it chooses an address and writes nothing.
5. A space that only an entitlement rule opens is not readable yet at that moment (fact 5): the member lands on the community home. The settings warn about it (6.1.4).
6. Visitors and the public pages are not concerned: a visitor is never a new member, and the public page of a community does not read the setting.
7. Reason: the promise is a welcome, and a refusal is the opposite.

### 3.12 The landing does not change the sign-in

1. The address check, the sign-in link (ADR 0057), the sign-in with a password or a provider, and "return to where I was" (fact 9) do not change.
2. ADR 0057 consequence 12 named `Landing::remember()` as the place of the first page of new members. A person who signs up is never a member at the address check (ADR 0057 consequence 5), so `remember()` never sees a new member. The first page belongs to the join: `Landing::afterJoin()` sits beside `remember()`, and ADR 0083 amends consequence 12. Slice O1 adds "amended by" to the status line of ADR 0057.

### 3.13 A member who comes back

1. The default page of a member who comes back is #1399 point 4: a setting of the community that #1399 builds ("the home page is the feed, or a chosen space or page"). Until then, and when that setting is the feed, it is the community home, as today: the community cards of the dashboard link to it.
2. The landing space of this design is the first page after a join only. When #1399 builds its setting, the first page after a join with no item is the landing space when one is set, else the page of the #1399 setting.
3. Reason: #1399 is in the milestone 1.0 and its point 4 is this choice; one setting for the page of a return avoids two. The card and "Catch up" live on the community home.

### 3.14 The card has one stored state per membership

1. `community_members.getting_started`: `open`, `hidden` or `done`, or null. Null means "no card": the members who joined before this feature, the former owner after a transfer, and any row that a join did not write.
2. The three joins write `open` when they insert the row. A member who accepts an invitation keeps their state.
3. Nothing about the steps is stored: they tick from data that exists (3.15).
4. Reason: the steps are per community (the landing space and the first post are in one community), so the state belongs to the membership. A leave and a removal delete the row (fact 6), so the state goes with them, with no new code. A null for the older members means that nothing changes for them, with no change of data in the migration.
5. Refused: a column on the account. One card for all communities would tick "first post" in one community for another. Refused: a row per step. It stores what the data already says. Refused: `open` written for every current member by the migration: every member of a running community would see a card made for newcomers.

### 3.15 The three steps and where each tick comes from

1. "Complete your profile": done when the account has a picture (`users.avatar_path` is not null) or a headline that is not empty after trimming (`user_profiles.headline`). It belongs to the account, so a member with a complete profile finds it done at once.
2. "Read <name of the landing space>": shown only when the community has a landing space that the member reads (3.11). Done when a row of `space_visits` exists for the member and that space. A visit of the community home does not count. Without a landing space, or when the member cannot read it, the card has two steps. The step reads the landing space of now: a manager who changes the landing space changes the step of the open cards, and a `done` card is not opened again. A member who lands on the space right after the join (section 5, rows 1, 2, 4 and 5) visits it at once, so the card opens with this step done. That is intended: the member read the welcome space, and the step points back to it.
3. "Write your first post or message": done when the member is the author of a post, a comment or a chat message of the community (a chat message of a chat space, or a direct message), at any time. A notice of a leave does not count (`notice` is null). A page, a lesson, a resource, an event and a reaction do not count.
4. Reason: three questions to the database that need no new data. Content that still names the member counts. A post or a comment that its author deleted no longer names them (fact 15), so the step can untick before the card is done; once `done`, the card stays done (3.18.3). A chat message that its author deleted stays as a marker that names its author, so it still counts.
5. The first post needs an index: `(author_id, community_id)` on `posts`, `comments` and `chat_messages` (fact 15). The same index serves the `nullOnDelete` of an account deletion on these tables.
6. Refused: count the resources, as a "contribution". The step is about speaking to people, as the UI review wrote it.

### 3.16 Who sees the card

1. A member whose state is `open`, in a shared community. The owner has no membership row (fact 10): an owner never sees this card. The next step of a new owner is #1575 point 2.
2. An admin or a moderator who joined by an invitation sees it, like any new member.
3. A person who comes back after a leave or a removal sees it again (a new row, `open`), with the steps that their data already ticks. Their visits went with the leave (fact 6), so "Read" starts again.

### 3.17 Where the card shows, beside #1575 and #1399

1. The community home: the first card of the main column, above "Catch up" (fact 16). Its prop `gettingStarted` is null for anyone else.
2. The dashboard: one card, for the newest membership (by the date of the join) whose state is `open`, with the name of its community and a link to it. The other open cards show on the home of their community.
3. Not on the landing space and not on the other pages of a space. The first page of a new member is the landing space; the step "Read" ticks there, so the card shows that step done on the next visit of the home or of the dashboard.
4. #1575 point 1 (a welcome card for a person who has only the personal community) and this card never show together: this card needs a membership of a shared community, that one needs none. #1575 point 2 (an owner with no spaces) concerns an owner, who never gets this card. #1575 owns the empty states and the search and filter of the dashboard.
5. #1399 builds the feed of the community home. It keeps this card first in the main column, then "Catch up", "Next events" and the feed. Its "welcome banner by the managers" is a welcome message, out of 1.0 (section 10).
6. Reason: the UI review placed the card on these two pages, and the two issues share them; one order of the cards and one border per issue avoid two first-run messages.

### 3.18 Hide, show again, done

1. "Hide" sets `hidden`, on both pages at once. The card leaves the page, and a status line says where to find it.
2. The page "About" of the community shows, for a member whose state is `hidden`, a section "Getting started" with the count of the steps done and the button "Show on the community home", which sets `open`.
3. When the community home or the dashboard loads and the server reads the three steps (or two) as done for an `open` card, the page load writes `done` through the action of 3.20, once, as a page load writes a visit (ADR 0048 point 12). That page still shows the card one last time, with every step ticked and "You are all set". A visit of a browser that has the files of an earlier version writes nothing: the full load that follows does. Then the card never comes back for that membership, also when a step later reads as not done (a deleted picture, a deleted post).
4. `GET .../getting-started` writes nothing: it answers `all_done: true` for an `open` card whose steps are all done, and an API client writes `done` with `PATCH` (7.5).
5. A `hidden` card stays `hidden`: the page "About" reads its steps for the count, and nothing writes `done` while it is hidden.
6. Reason: the review asked for a card that goes away once done, and comparable tools keep a dismissed checklist reachable. The page "About" is the page of the community that every member reads (`CommunityPolicy::view`), and its place does not depend on the account menu, which has no community. A read that writes would let a token with read rights change data.
7. Refused: the account menu. It is shared by all communities, and the card belongs to one.

### 3.19 No live update

1. The card reads its steps when the page loads. A step that a member does in another tab ticks at the next load.
2. Reason: rules.md, Architecture rule 8 (no polling), and a broadcast per step for a hint that a page load shows.

### 3.20 API parity

1. Every setting and every read has its route (section 7): the setting (`GET`, `PUT .../onboarding`), the target after a join (`metadata.landing` in both join answers), the mark on a group (`for_new_members`), the card of a community (`GET`, `PATCH .../getting-started`) and the open cards of the account for the dashboard (`GET user/getting-started`).
2. The setting uses `communities:read` and `communities:write`, plus `groups:write` for a change of the marked groups (3.2.2): it is a setting of the community.
3. The three card routes use `user:read` and `user:write`. The card is a personal choice of a member about their own screens, like the member list switch and the online status (fact 19). `communities:write` would also let the token join, leave and change the settings of a community.
4. Refused: new abilities `onboarding:*`: a token for the settings of a community would need two choices for one screen.

## 4. The data model

1. `access_groups.for_new_members`: boolean, not null, default false.
2. `communities.landing_space_id`: `spaces`, nullable, `nullOnDelete`. The action checks that the space is of the same community and not a link space; `Landing::afterJoin()` checks the type and the access again, so a value that is no longer valid gives the community home.
3. `community_members.getting_started`: text, nullable, with a check constraint (`getting_started IN ('open', 'hidden', 'done')`), added `NOT VALID` and validated after, outside the transaction of the migration, as the notice of chat messages (fact 28). The enum `KnowiiGettingStartedState`. No new table, no `cuid`: it is a field of a row that has one.
4. Indexes `(author_id, community_id)` on `posts`, `comments` and `chat_messages`. An index takes a lock on its table while it is built: acceptable at the size of today; the other way is `CREATE INDEX CONCURRENTLY` in a migration outside a transaction.
5. No new constant: the marks are bounded by `MAX_ACCESS_GROUPS_PER_COMMUNITY`.
6. New code: the ability `CommunityPolicy::manageOnboarding`; the action `UpdateOnboarding` behind `UpdatesOnboarding`; `OnboardingResource`; `NewMemberGrants::lockDefaults()`; the value `AcceptedInvitation` (3.4.5); `Landing::afterJoin()`; `App\Support\GettingStarted` (reads the state and the steps of one membership, with a fixed number of queries: the membership, the headline, the landing space with the rules of its access, one visit, one question for the three kinds of content; the picture comes from the account of the request); the action `UpdateGettingStarted` behind `UpdatesGettingStarted` (hide, show, and the write of `done`); `GettingStartedResource`. `SetAccessGroupRules` clears the mark of a group that gets its first rule (3.3.2).
7. `UpdateOnboarding` runs in one transaction, in this order: it locks the community row `FOR UPDATE` (the first lock of every join, fact 26: it waits for the `FOR KEY SHARE` of the invitation and of the invite link), then the access groups of the community `FOR UPDATE` (the insert of a rule waits for it), then it checks the refusals of 3.2, 3.3 and 3.9, then it writes the marks and the landing space. The order is named in its docblock. `SetAccessGroupRules`, the writer of the rules, locks the row of the group `FOR UPDATE` first in its transaction, before it reads the rules.
8. The marks and the landing space are in the community export (the landing space by its `cuid` in the head, `for_new_members` on each access group). The state of the card is in the member export (section 8), not in the community export: it is a state of the member, as the choice of ADR 0063 decision 19.

## 5. What each way to join gives

"The marks" means the marked groups without a rule, read in the transaction of the join. "Landing" means the landing space or the community home of `Landing::afterJoin()` (3.11).

| #   | Way in                                                                                                          | Access groups                                                                                                                                    | First page                                                                     | Card                     |
| --- | --------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------ | ------------------------ |
| 1   | Invitation by mail, accepted by a person who is not a member                                                    | the marks and the groups of the invitation (also a group that a rule feeds, ADR 0061)                                                            | landing, with the banner                                                       | `open`                   |
| 2   | Invitation from a file, and the import of #1396 (it creates invitations)                                        | the marks and the groups of the row; the carried choice of the import too, at any way to join (fact 22)                                          | landing, with the banner (and its sentence when the join hid the person)       | `open`                   |
| 3   | Invitation accepted by a person who is already a member                                                         | the groups of the invitation only (fact 2)                                                                                                       | the community home with the banner, as today                                   | unchanged                |
| 4   | Invite link                                                                                                     | the marks and the groups of the link (never one that a rule feeds)                                                                               | landing                                                                        | `open`                   |
| 5   | Open join from the public page of the community, or from the page without access of the home or the member list | the marks                                                                                                                                        | landing                                                                        | `open`                   |
| 6   | Open join from a page in a space: a public page, "Join to comment", or the page without access of an item       | the marks                                                                                                                                        | that page, reloaded, when the member reads its space now; else landing         | `open`                   |
| 7   | Open join or invite link through the API                                                                        | as rows 4 to 6                                                                                                                                   | `metadata.landing` of the answer (the open join takes `from`); the client goes | `open`                   |
| 8   | An entitlement rule                                                                                             | not a way in (fact 5); after a join, its groups come within seconds when the account is linked to the sign-in provider, else at the nightly read | not concerned; a space that only a rule opens is not the landing yet           | not concerned            |
| 9   | Return after a leave, by any way in                                                                             | the marks again, and the groups of that way in                                                                                                   | as that way in                                                                 | `open` again             |
| 10  | Return after a removal (an invitation, or "May join again" then a way in)                                       | the marks again, and the groups of that way in                                                                                                   | as that way in                                                                 | `open` again             |
| 11  | The owner who creates a community                                                                               | none (the owner reads every space)                                                                                                               | as today (#1575 point 2)                                                       | none (no membership row) |
| 12  | The former owner after a transfer of the ownership                                                              | none: not a join                                                                                                                                 | as today                                                                       | none (null)              |
| 13  | A member who joined before the feature, or before a group got its mark                                          | unchanged                                                                                                                                        | unchanged                                                                      | none (null)              |

Cases where the answer rests on a judgment: row 3 (an invitation to a member is not a join, so no marks and no landing); row 6 (the page that the person opened wins over the landing when they read it); row 8 (the target is checked before the queued read of the rules, so a paid welcome space that only a rule opens gives the community home); row 12 (a transfer writes a membership row but is not a join).

## 6. Screens

### 6.1 The setting "New members"

1. A section of the community settings, after "Who can join" (fact 11), for the people of `manageOnboarding`, in a shared community. Title "New members". Text under it: "What every person who joins gets, from now on. It never changes the members who are already here."
2. "Access groups for every new member": a `fieldset` with this legend and one checkbox per access group, by name. A group that a rule feeds is a disabled checkbox, never checked (3.3), with the text "An entitlement rule feeds this group: new members do not get it from here." The form sends the checked groups only. Under the list: "Whatever the way in: an invitation, an invite link or a join by themselves." With no group: "No access group yet." and a link to the section "Access groups".
3. "Landing space": a select, "The community home" first, then the spaces by space group, without the link spaces. Under it: "Where a new member lands after joining, unless they joined from a page that they can now read. A member who cannot read this space lands on the community home."
4. A warning (`Callout`, warning) when the chosen space has the visibility `groups` and no checked group opens it: "Some new members cannot read this space. They land on the community home." When an entitlement rule opens it: the same text, plus "A group that a rule gives comes after the join, within seconds when the member linked their account, else during the night."
5. "Save" sends one `PUT` (section 7). Errors show next to their field with `role="alert"`, and the focus stays. After the save, a status line says "Saved". A changed form asks before the manager leaves the page ("Discard your changes?").
6. The access group manager shows the text "Every new member" next to the name of a marked group, for the readers of the groups (`viewAccessGroups`). It is text, not a color or an icon alone.
7. The rule editor of a marked group shows, under the entitlement keys, the line "Every new member gets this group. With an entitlement rule, new members no longer get it from the setting "New members"." After the save of a first rule, the marker of 6.1.6 is gone.

### 6.2 The card on the community home

1. A `section` named by its heading, "Getting started" (`h2`), first in the main column.
2. Under the heading: "A few steps to find your way around. Each one ticks itself when you do it." Then the progress as text: "1 of 3 done" (or "of 2").
3. An ordered list of the steps. Each item: an icon (a check, or an empty circle) with `aria-hidden`, the visually hidden word "Done:" or "To do:", the step name, and a line of help:
   1. "Complete your profile", a link to the profile settings. Help: "Add a picture or a headline so members know who you are."
   2. "Read <name of the landing space>", a link to the space. Help: "The team put the essentials there."
   3. "Write your first post or message". Help: "Say hello, ask a question or answer someone." It is a link to the landing space when that space is a discussion or a chat space (the only two types that get the link) and the member may write there (`SpacePolicy::contribute`); else the step is text with no link.
4. A button "Hide", with the help "You can show it again from the About page." tied by `aria-describedby`.
5. After "Hide": the card is replaced by a status line (`role="status"`, focusable with `tabIndex -1`, and it gets the focus): "Getting started is hidden. You can show it again from the About page of <community>." with "About" as a link. The line is gone at the next load. If the request fails, the card stays and an error shows under the button with `role="alert"`; the focus stays on the button.
6. The last time (3.18.3): the heading "You are all set", the text "You finished getting started in <community>.", the three ticked steps, and a button "Close", which removes the card on this page only and moves the focus to the page title (on the dashboard, a visually hidden `h1` "Dashboard"). The page load already stored `done`. The screen keeps this card until "Close" or until the member leaves the page: the props of the page can load again before that, and the server then gives no card, or on the dashboard the card of another community.

### 6.3 The card on the dashboard

1. Above "My Communities", the same card with the heading "Getting started in <community>" and one more link, "Open <community>", to the community home. Both headings are `h2`, the card first, then "My Communities".
2. "Hide" acts on that membership; the next load shows the next open card, if there is one.

### 6.4 The section on the page "About"

1. For a member whose state is `hidden`: a section "Getting started", under the first card of the page, the text "2 of 3 steps done.", and the button "Show on the community home". After the click, the status line "Shown on the community home." (`role="status"`), with a link to it, takes the place of the text and of the button, and gets the focus.
2. For any other state, or another reader: nothing.

### 6.5 Texts

All in sentence case and American spelling. The words of 6.1 to 6.4 live in one module `onboarding-texts.ts`, next to `membership-texts.ts` (the texts of a join and a leave, #1578).

### 6.6 Keyboard, screen reader, themes, small screens

1. Every action works with the keyboard alone, with a visible focus (rules.md, Front-end rule 3). A busy "Save", "Hide" or "Show" uses `aria-busy` and keeps the focus (Front-end rule 12).
2. A screen reader hears the heading, the progress, "list, 3 items" and, per item, "Done: Complete your profile, link". No step is announced when it ticks: it ticks at a load.
3. Both themes and forced colors: brand tokens only; the state of a step is a word (visually hidden) and an icon, never a color alone.
4. At 360 px: one column, the card at the full width, the steps stacked, links of 44 px on small screens (Front-end rule 9), no horizontal scroll, usable at 400% zoom.
5. Release test of each screen slice, as the events design (11.6): axe in the Vitest tests of the setting, the card and the section of "About"; a written keyboard script (choose the marks and the landing space, save; hide the card, find it on "About", show it again); NVDA with a desktop browser and VoiceOver on a phone; 360 and 1920 px, both themes, forced colors, 400% zoom.

## 7. The API

Routes under `/api/v1` (`app/ApiRoutes.php`, ADR 0011). Each has a Bruno request, its OpenAPI text and Pest tests (`BrunoCollectionTest`, `OpenApiDocumentTest`, `ApiTokenAbilitiesTest`), and the limit of requests of ADR 0073 (the default API limiter).

| Method and path                                                                | What                                                                             | Ability                                                        | Who                  |
| ------------------------------------------------------------------------------ | -------------------------------------------------------------------------------- | -------------------------------------------------------------- | -------------------- |
| `GET communities/{community}/onboarding`                                       | the marked groups and the landing space                                          | `communities:read`                                             | `manageOnboarding`   |
| `PUT communities/{community}/onboarding`                                       | replaces both                                                                    | `communities:write`, and `groups:write` when the groups change | `manageOnboarding`   |
| `POST communities/{community}/membership`                                      | takes `from` (optional); the answer adds `metadata.landing`                      | as today                                                       | as today             |
| `POST invite-links/{token}/membership`                                         | the answer adds `metadata.landing`                                               | as today                                                       | as today             |
| `GET`, `POST communities/{community}/access-groups`, `PATCH .../{accessGroup}` | the list, the create and the update of access groups add `for_new_members`       | as today                                                       | as today             |
| `GET communities/{community}/getting-started`                                  | the card of the member in this community                                         | `user:read`                                                    | a member with a card |
| `PATCH communities/{community}/getting-started`                                | `state`: `hidden`, `open` or `done`                                              | `user:write`                                                   | a member with a card |
| `GET user/getting-started`                                                     | the open cards of the account, newest join first (the dashboard takes the first) | `user:read`                                                    | the account          |

1. The answer of `GET .../onboarding`: `access_groups` (a list of `cuid`, `name`, `fed_by_rule`) and `landing_space` (`cuid`, `name`, `slug`, `type`, `visibility`, or null). `fed_by_rule` is always false for a marked group (3.3); the list holds the marked groups.
2. The body of `PUT .../onboarding`: `access_groups` (a list of cuids of the community, a duplicate counts once) and `landing_space` (a cuid, or null). Both are required: the request replaces the setting. The routes answer as the other settings of a community. Refusals, in order: 404 for an unknown community; 403 without `manageOnboarding` (a person who is not a member too); 400 for the shape of the body (a missing field, a list that is not a list of strings, an item or a space that is not a well-formed cuid, more than 100 items as they come; the setting compares access groups by their cuid); 403 for a token without `groups:write` when the list of groups differs from the stored one; 400 for a personal community (on `community`), an unknown group or a group of another community (`access_groups.2`), a group that a rule feeds (3.3.1, in every case, on `access_groups.2` too), an unknown space, a space of another community or a link space (`landing_space`). It answers 200 with the setting. `GET` on a personal community answers 200 with the empty setting; only the `PUT` refuses it. A `PUT` that changes a mark or the landing space sends `AccessGroupsChanged`, so the open settings pages load the groups and the setting again (6.1.6).
3. `metadata.landing` in the answers of both joins, beside `metadata.hidden_from_member_list` of #1396: the path of `Landing::afterJoin()` (3.11). `from` in the body of the open join: an optional string of at most `Landing::MAX_LENGTH` characters; a value that is not a page of this community gives the landing, with no error. The invite link join takes no `from`: it starts with no item. The shape of the community does not change: no landing field in `CommunityResource`, which every community page and the dashboard list serialize (fact 27); only a join needs it.
4. The answer of `GET .../getting-started`: `state` (`open`, `hidden` or `done`), `steps` (a list of `key`: `profile`, `landing_space`, `first_post`; `done`; and for `landing_space`, the `space` with `cuid`, `name`, `slug`, `type` and `can_contribute`: whether the member may write there, `SpacePolicy::contribute`; the type and this right decide the link of 6.2.3), `done_count`, `total` and `all_done`. The steps and the counts tell the data of now, also on a card that is `done`: `state` alone tells that the card is finished. It writes nothing (3.18.4).
5. `PATCH .../getting-started`: `hidden` and `open` on a card that is `open` or `hidden`; `done` only on an `open` card whose steps are all done, else 409 "Some steps are not done yet"; `done` on a `hidden` card: 409 "Show the card again first", whatever its steps. Any state on a card that is `done`: 422 "Getting started is done". Another value: 400. Both card routes of a community answer 404 for a member without a card (the owner, a membership from before) and 403 for a person who is not a member, as `catch-up` (members only, ADR 0048 point 8).
6. The answer of `GET user/getting-started`: the open cards, each with its `state` and its `community` (`cuid`, `name`, `slug`), newest join first. Only the first card holds its `steps`, `done_count`, `total` and `all_done`: the step queries of 4.6 run once, whatever the number of open cards.
7. Constants in `ApiRoutes.php` and `constants.ts`: `COMMUNITY_ONBOARDING`, `COMMUNITY_GETTING_STARTED`, `USER_GETTING_STARTED`.
8. `PATCH .../access-groups/{accessGroup}` does not take `for_new_members`: one writer for one setting, as `show_locked` in the locked spaces design.
9. `documentation/api/README.md` lists the routes. The docblock of the open join, `documentation/api/Members - Join.bru` and `documentation/architecture/roles-and-permissions.md:175` ("Joining gives no access group", fact 2) say that a join gives the marked groups.

## 8. Personal data and the legal part

The words below are proposals. The owner reads all legal words once before the first deployment.

1. What is new: one state per membership, `getting_started` (open, hidden or done). It is personal data of the member (rules.md, Data rule 10).
2. What is not new: the ticks are computed from data that the policy already lists (the picture, the headline, the visits of spaces, the content). The marks and the landing space are settings of a community. A group that a mark gives is a membership of an access group, which the policy lists, and its row is `manual` like a hand add: nothing records that it came from a mark. The address that the join button sends (`from`) is read to choose the next page and is not kept.
3. Who reads the state: the member only (the pages, the API). No manager, no list, no count.
4. Life: while the membership exists. A leave and a removal delete the row (fact 6); an account deletion deletes it by the cascade of `community_members.user_id`. No retention period and no prune step: it lives with the membership, like the follows and the levels (`config/retention.php` says so in a comment).
5. Exports: the member export adds `getting_started` to each membership (`memberships`, fact 17), and its read-me names it. The community export holds the settings (4.8), not the state.
6. Proposed words for `resources/legal-templates/policy.md` and `deploy/knowii.net/legal/policy.md`, section 2, item 3 (Communities), after the follows and the levels ("which you can change at any time,"; a card that is done does not change any more): "the state of the "Getting started" card of each community that you joined (shown, hidden by you, or done),".
7. Section 2, item 7 (Data that we get from other people), after the sentences of the import of #1396 (they end with "You can change this in your profile."): "The managers of a community can also choose access groups that every new member gets when they join."
8. Section 5, item 12, becomes: "Follows, mutes, space levels and the state of the "Getting started" card: while you are a member of the community."
9. Proposed change of the register of processing, which the operator keeps outside the repository: the line of the memberships of communities adds "the state of the Getting started card" to its data. Purposes, legal bases, recipients and periods do not change. The state is data of the member that the operator keeps to run the service for them (policy section 3, item 1): no manager reads it and the community export does not hold it. The data processing agreement does not change.

## 9. Slices

Each slice fits one pull request. Server first, then screens. After each slice, every state of `main` is correct; it is only incomplete. Every slice builds on `main` after the audience import (#1396, ADR 0079) is merged: slices O2 to O4 change the three joins, the two join controllers and the join button, which #1396 changes too (fact 22). #1578 is merged (`fc4ebedd`).

1. Slice O1, "The setting of new members" (server, M). Scope: ADR 0083, the decision record of this design; ADR 0044 point 6 edited in place with the new words of 3.4.6 and "amended by" in its status line; "amended by" in the status line of ADR 0057 (consequence 12); the migration of 4.1 and 4.2; `manageOnboarding` and its rows in `PolicyTest` and in `roles-and-permissions.md` ("Choose the access groups of every new member and the landing space": owner and admins); `UpdateOnboarding` with its contract and the lock order of 4.7; `OnboardingResource`; `GET` and `PUT .../onboarding`; `for_new_members` in the resource of an access group; the clear of the mark in `SetAccessGroupRules` (3.3.2); the community export; the word "onboarding" in `naming.md`; Bruno, OpenAPI, `documentation/api/README.md`. Tests: each refusal of 7.2 in its order; a token with and without `groups:write` (a change of the groups, and a save of the same groups); the empty setting after a delete of the space (`nullOnDelete`) and of a group; a first rule on a marked group clears the mark, and a `PUT` of the stored setting then answers 200; a `PUT` that marks a group that a rule feeds answers 400; the export; `ApiTokenAbilitiesTest`. Nothing changes at a join yet.
2. Slice O2, "New members get the marked groups" (server, S). Scope: `NewMemberGrants::lockDefaults()`, its call in the three joins in the order of 3.4.2 (in `AcceptCommunityInvitation` under `$joins`), `JoinGrants::apply()` in `JoinCommunity`; the docblocks of the open join and of `MemberApiController::join`, `Members - Join.bru`, the sentence of `roles-and-permissions.md:175`, `backend.md` "Access groups"; the policy sentence of 8.7 in both policy files, with their `updated` date, `HostedLegalTextsTest` and `LegalTemplatesTest`; the step of 3.7.3 in `documentation/runbooks/audience-import.md`. Tests, in `CommunityJoinTest`, `InviteLinkTest` and the tests of the invitations: each row of section 5 for the groups; the union with the groups of the way in, counted once; a member who accepts an invitation gets no mark; a group that a rule feeds is skipped; an imported invitation that carries the choice to be hidden gives the marks and the choice by the mail link, by an invite link and by an open join, and the groups of its row by the mail link; a return after a leave gets the marks again; a hand removal after the join, and no group back at the next request; a transfer of the ownership gives none; a mark added later gives nothing to current members; `AccessGroupsChanged` and `SpaceTreeChanged` once per join.
3. Slice O3, "The page after a join" (server and the join button, M). Scope: `Landing::afterJoin()` with `from` and the new load of the relations of the account (3.11); `AcceptedInvitation` and the contract of `accept()`; the redirects of the link of an invitation and of the invite link page, with the banners of #1396; `from` and `metadata.landing` in both API joins, their schemas (`communityJoinMetadataSchema`), the Knowii API client, Bruno and OpenAPI; the join button sends its address and goes to the target or reloads, after the toast of #1396. Tests: `LandingTest` and the join tests: a landing space that the member reads; one that they cannot read, a link space stored by hand, a deleted space, a space that only a rule opens (each gives the community home); `$user->accessGroups` loaded before the join, then a landing space that only a marked group opens is the target; the banner after an invitation, with and without the sentence of #1396; a member who accepts an invitation goes to the home; a non-member opens a post of a `members` space, gets the page without access, joins, and the target is the post; the same for a post of a `groups` space that no mark opens: the landing; a public post stays the target; a `from` of another community gives the landing; Vitest for the button (the same page reloads with its focus; another target is visited; the sticky toast shows in both cases).
4. Slice O4, "The state of the card" (server, M). Scope: the migration of 4.3 and 4.4; the joins write `open`; `GettingStarted`, `UpdateGettingStarted` with its contract, `GettingStartedResource`; the three routes with `user:read` and `user:write`; the props `gettingStarted` of the community home and of the dashboard, which write `done` at the load (3.18.3), and the prop of the page "About"; the member export and its read-me; the policy words of 8.6 and 8.8 in both policy files, with their `updated` date and the two legal tests; the comment in `config/retention.php`; the row "Hide or show one's own Getting started card" in `roles-and-permissions.md`. Tests: each step from its data (a picture, a headline, a blank headline does not count; a visit of the landing space, a visit of another space does not count; a post, a comment, a chat message, a direct message; a notice of a leave and content of another community do not count; a deleted post unticks an open card); two steps without a landing space or when the member cannot read it; a change of the landing space changes the step of an open card; `done` written once by a page load and kept when a step later fails; a `GET` with every step done leaves the state `open` and answers `all_done`; `PATCH` `done` (200, and 409 with a step not done); hide and show; the answers of 7.5; `GET user/getting-started` with three open cards holds the steps of the first only; a leave deletes the state and a return gives `open`; the owner and an older membership get 404; the same number of queries with 3 spaces and with 30; the export.
5. Slice O5, "The setting on the screen" (screens, M). Scope: the section of 6.1 with its warning, the marker of 6.1.6 in the access group manager, and the line of 6.1.7 in the rule editor. Tests: Vitest and axe; the release test of 6.6.5. Until it lands, a manager uses the API.
6. Slice O6, "The card" (screens, M). Scope: `GettingStartedCard` on the community home (6.2) and on the dashboard (6.3), the section of "About" (6.4), the texts module, the focus and the status lines. Tests: Vitest and axe for the card in each state (open with 2 and 3 steps, done, after "Hide", a failed request) and for the section; the release test of 6.6.5.
   1. No link to a page that shows the card (the community home, the dashboard) uses the prefetch of Inertia: a load of these pages can store `done` (3.18.3).
   2. Measure again the number of queries of an open card on the community home and on the dashboard when the card is on the screen. Measured with a landing space that opens to an access group: 9 more on the community home and 12 more on the dashboard, the same with 1 and with 30 spaces (`GettingStartedTest` holds both limits).

### 9.1 Files shared with the designs built in the next days

The locked spaces design (#1421) and the reports design (#1394) are built in the next days. These files are changed by a slice of each, so the second pull request rebases on the first:

1. With the locked spaces (#1421): `app/Support/Landing.php` and `tests/Feature/LandingTest.php` (locked slice 2, the landing of row 28 of that design, and O3); `app/Http/Controllers/Inertia/CommunityController.php`, the props of the community home (locked slice 3 and O4); `app/Actions/Communities/ExportCommunity.php` (locked slice 1 and O1); `documentation/architecture/roles-and-permissions.md` (locked slice 1, O1, O2 and O4); `documentation/architecture/backend.md` "Access groups" (locked slice 3 and O2); `app/ApiRoutes.php`, `libs/common/src/lib/constants.ts`, `documentation/api/README.md` and the OpenAPI text (every server slice of both).
2. With the reports (#1394): both policy files, section 2 items 3 and 7 (R1, O2 and O4) and section 5 (R1 and O4); `app/Actions/Users/ExportUser.php` and its read-me (R1b and O4); the comments of `config/retention.php` (R1 and O4); `roles-and-permissions.md`, `ApiRoutes.php`, `constants.ts`, the API README and `ApiTokenAbilitiesTest` (R1, R2a, O1 and O4).
3. With the audience import (#1396), merged first: the three join actions, `CommunityInvitationController`, `InviteLinkController`, `MemberApiController`, `InviteLinkJoinApiController`, `JoinCommunity.tsx`, `membership-texts.ts`, `member.schema.ts`, `knowii-api-client.ts`, item 7 of section 2 of both policy files and `documentation/runbooks/audience-import.md` (O2 and O3 build on its version).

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

Answered on 2026-12-20: as recommended.

Decided elsewhere, so not asked: where a member who comes back arrives (#1399 point 4, 3.13); who sets the marks (ADR 0062 decision 9, 3.2); a mark that never applies to the current members (ADR 0062 decision 8, 3.7).

1. Does the "Getting started" card go away by itself after some time when its steps are not done, for example 30 days after the join? Recommended: no in 1.0. The member hides it with one click, and a member who stays quiet is the one who needs it most. For a member: with the recommended answer, the first steps stay on the community home until they are done or hidden; with a time limit, a member who comes back after a month no longer sees them.

## 12. Facts to check before the build

1. The number of the ADR of this design, at slice O1. Settled on 2026-12-20: ADR 0083.
2. That #1396 is merged, and the lines of facts 1, 2, 7 and 22 on that `main`: the place of `CarriedMemberListChoice::applyAtJoin()` and of `$joins` in the three joins.
3. Whether #1399 has built its setting of point 4 when O3 starts (3.13.2).
4. Whether locked slice 2 has added `viewLocked` to the checks of `Landing` when O3 starts: `afterJoin()` must keep `view` only (3.11.4).
5. Whether a toast that stays until it is dismissed survives an Inertia visit to another page (3.10.4), before O3.
