# Locked spaces design for the Knowii Platform (2026-12-19)

Status: PROPOSED on 2026-12-19; nothing is built. Tracking issue: #1421. Decision record: the draft [`adr-draft.md`](adr-draft.md) in this folder, numbered at the build; it replaces point 5 of [ADR 0025](../../adr/0025-access-groups.md). The navigation part needs #1579 merged first.

This design covers points 1, 2 and 5 of #1421, the reduced scope that the owner decided on 2026-12-19: the setting and the lock in the navigation, the lock screen with its ways in, and the tests that a locked space gives nothing else away. Point 3 (the outline of a course on the lock screen) and point 4 (the lock screen for visitors of a public community) come later; section 9 says where each one attaches.

The need behind the issue is general: a community where some spaces are open to some members only (paid, or for a team) wants the other members to know that these spaces exist and how to get in. The platform does not sell: a way in is a name, a short text and a link to any address. Nothing in this design is made for one community.

## 1. What exists today

Facts read on `main` at `4dc69a89` (the repository, not a run).

1. `SpacePolicy::view` is the one reading rule (`app/Policies/SpacePolicy.php:30-51`): a public space is open to anyone (not a chat space for a visitor), a `members` space to every member, a `groups` space to the owner, the admins and the members of an access group that opens it.
2. `Space::openingAccessGroupIds()` (`app/Models/Space.php:173-179`) lists the groups of the space and of its space group (ADR 0041). `User::isInAccessGroupOf()` (`app/Traits/HasCommunities.php:91-99`) compares them with the groups of the member. An entitlement rule (ADR 0047) only adds or removes access group rows: the reading rule does not know where a membership comes from.
3. A space has a `name` (64 characters at most, `app/Constants.php:69`), a `description` (255, `app/Constants.php:71`), an `emoji`, a `type`, a `visibility`, a posting policy and, for a link space, a `url` (`app/Models/Space.php:30-36`). `last_content_at` is hidden from serialization and read by the navigation only (`app/Models/Space.php:128-129`).
4. `SpaceTree::for()` (`app/Support/SpaceTree.php:27-54`) builds the navigation: it keeps the spaces that pass `view` (lines 34-42), adds the unread counts of chat spaces and the dots for a member (lines 47-50), and drops the empty space groups for a person who does not manage spaces (line 53).
5. `SpaceTree::for()` is also the list of "the spaces that I read" for other code: the recent resources and "Next events" of the community home (`app/Http/Controllers/Inertia/CommunityController.php:53-64`), `UpcomingEvents::spaces()` (`app/Support/UpcomingEvents.php:38-43`), the notification levels page (`app/Actions/Notifications/ChooseSpaceLevels.php:41`) and the public tree (`app/Support/PublicCommunity.php:79-90`). A locked space added to this method would leak through each of them.
6. The navigation reaches the screen as the `spaceGroups` prop of the community pages (`SpaceController.php:120`, `PostController.php:46`, `PageController.php:62`, `CommunityResourceController.php:49`, `EventController.php:48,112`, `MemberController.php:86,120`, `ConversationController.php:63`, `CommunityController.php:78,125,163`), and through the API as `GET /communities/{community}/space-groups` (`app/Http/Controllers/API/SpaceGroupApiController.php:35-48`). The settings page (`CommunityController.php:163`) uses the same tree for the space editor.
7. `SpaceResource` (`app/Http/Resources/SpaceResource.php:21-52`) cuts the access groups and the default level to the people who manage spaces (lines 36-42), and sends `has_new` and `notification_level` only when `SpaceTree` set them for a member (lines 47-48).
8. `SpaceAccess` (`app/Support/SpaceAccess.php:66-89`) is the one answer for a space that a reader cannot read, for the API (the binding of `{space}`, registered in `app/Providers/AppServiceProvider.php:437`) and for the pages (`forPage()`). A member of the community gets 403 (lines 77-80); a visitor and a person who is not a member get the answer of a space that does not exist (lines 83-88). ADR 0011 point 10 states it, and `tests/Feature/HiddenSpacesAnswerAsMissingTest.php` with the three `HiddenSpaces*Test.php` files beside it holds the matrix of readers and routes.
9. A 403 can be rendered as an Inertia page: `NoAccessException` (`app/Exceptions/NoAccessException.php:30-41`) renders `Communities/NoAccess` with the status 403 for a signed-in person who is not a member (#1561).
10. The navigation shows a lock on every `members` space and a lock with a person on every `groups` space, also for a member who reads them (`apps/knowii/src/Components/Spaces/SpaceNavigation.tsx:28-36`). #1579 removes them: the owner decided on 2026-11-17 that a member sees no icon on a space they read, that public spaces get a globe, and that the lock is kept for #1421.
11. The live channel of a space and its presence channel ask `view` (`routes/channels.php:30-36`, `app/Broadcasting/SpacePresenceChannel.php:27-32`), and so does the list of online members of a space (`app/Http/Controllers/API/OnlineMemberApiController.php:63`).
12. The visit of a space (the dot, ADR 0048) is written after the access check (`app/Http/Controllers/Inertia/SpaceController.php:47-52`), and its API route sits under `{space}`.
13. Notifications check `view` when a row is written, read and counted (`app/Support/NotificationAccess.php:31-45`). The "Catch up" card reads `NotificationAccess::viewableSpaces()` (`app/Actions/Notifications/BuildCatchUp.php:66`).
14. `UpdateSpace` needs `manageSpaces` and `view` (`app/Actions/Spaces/UpdateSpace.php:35-37`, the rule of #1325). After a change of who reads, it prunes the notifications, ends the live connections of the members (ADR 0075) and sends `SpaceTreeChanged` (lines 100-107).
15. Open pages reload `spaceGroups` and `space` on `community.space_tree.changed` (`apps/knowii/src/Components/Spaces/CommunityShell.tsx:98-107`).
16. `Markdown::render()` renders without mentions (`app/Support/Markdown.php:61`). The video extension is always on (`app/Support/Markdown.php:186`): a YouTube or Vimeo link alone on its line becomes a click-to-load player (ADR 0031).
17. An upload stays while a row of `upload_usages` points at it. Events added `upload_usages.event_id` and widened the check of one item (`database/migrations/2026_11_18_100000_create_events_table.php:76-81`).
18. The community export, an operator command (`app/Console/Commands/ExportCommunityCommand.php`), writes one row per space with its settings (`app/Actions/Communities/ExportCommunity.php:352-370`).
19. `GET .../spaces/{space}` needs `communities:read`, and `PATCH` and `DELETE` need `communities:write` (`routes/api.php:74,159-160`). `communities:read` is in the default set of a new token (`app/Providers/JetstreamServiceProvider.php:236`).
20. The invitation mail and the banner after a join name no access group (`documentation/architecture/backend.md:463`). The member directory never holds an access group (ADR 0056).
21. No search of content exists: the API has a search of members only (`app/ApiRoutes.php`).
22. Showing restricted spaces as locked was refused for later in ADR 0025 (alternative 3) and is listed under "Later" in `documentation/architecture/roles-and-permissions.md:192`.

## 2. The promise and the rule

### 2.1 The promise (what a member can read)

"Some spaces of this community are open to some members only. When the managers choose it, you see such a space in the navigation with a lock. Open it and you read what its managers wrote about it and the ways to get in. You never see what is inside: no titles, no names, no numbers, no activity. When you get access, the space opens by itself."

### 2.2 The rule

1. Every read of content still goes through `SpacePolicy::view`. Nothing in this design changes that method or what it returns.
2. The lock screen is a separate, deliberate answer. It carries only what the managers wrote for it, plus the name, the icon and the type of the space.
3. "Readable" and "shown in the navigation" become two different lists. Only the navigation gets the second one.
4. When unsure, the code shows less: the default is hidden, a reset goes back to hidden, and a person who is not a member never sees a locked space in 1.0.

## 3. Decisions

Each decision has its reason and the option that was refused.

### 3.1 The setting is per space

1. A space has the switch "Show to members without access, with a lock" (`spaces.show_locked`).
2. Reason: the lock screen is per space anyway (the issue, note 2: one lock screen per paid space, with the offers that open it), and the switch and its content belong together. A new space starts hidden, so a forgotten switch hides a space; it never shows one by mistake.
3. Refused: a switch per space group. A new space in that group would show at once with no lock screen written, and whether a space shows would depend on two settings, the reason that ADR 0041 (alternative 3) refused a visibility per space group. Refused: both, for the same reason.

### 3.2 The default is hidden

1. `show_locked` is false for every existing and new space. Nothing changes for any community until a manager turns it on.
2. Reason: today nothing leaks (ADR 0025, point 5); a community opts in, space by space.
3. Refused: on by default for `groups` spaces. A space that a community keeps secret (a team, a beta) would show its name the day of the upgrade.

### 3.3 It acts on `groups` spaces only, for members only

1. The switch is accepted only for a space with the visibility `groups` in a shared community. A request for another space is refused (400, "Only a space for access groups can show locked"). When a space leaves `groups`, `UpdateSpace` sets `show_locked` to false in the same transaction; its lock screen text stays as a draft.
2. "A member without access" is a member of the community (any role) for whom `SpacePolicy::view` is false. The owner and the admins read every space, so they never see a lock. A moderator outside the groups sees the lock like a member.
3. A visitor and a signed-in person who is not a member get what they get today (ADR 0044, point 4; ADR 0011, point 10): the answer of a space that does not exist. Point 4 of the issue changes this later (section 9).
4. Reason: a `members` space is readable by every member and a `public` space by everyone, so the lock has no meaning there for a member. A reset on leaving `groups` keeps a stored `true` always meaningful.
5. Refused: keep the value when the visibility changes. A space that goes back to `groups` would show again without a new decision.

### 3.4 Who sets it

1. The people who manage spaces and read the space: `CommunityPolicy::manageSpaces` (the owner, the admins, the moderators with `manage_spaces`, ADR 0017) and `SpacePolicy::view` (#1325). The same people write the lock screen.
2. Reason: they already choose the visibility and the access groups of a space, which can open a paid space to every member. Showing its name is less than that. A moderator who cannot read a space cannot change it (fact 14), so a moderator never writes the lock screen of a space they cannot open.
3. Refused: the owner and the admins only. It would be the first space setting that a moderator with `manage_spaces` cannot change, for less power than the visibility that they can change.
4. No new moderator right (ADR 0017, point 1).

### 3.5 One ability decides who sees a space locked

1. `SpacePolicy::viewLocked(User $user, Space $space)`: true when the user is a member of the community, the community is shared, the space has the visibility `groups` and `show_locked`, and `view` is false.
2. Every place that shows a locked space asks this ability. No code tests `show_locked` by itself to show something.
3. Reason: rules.md, Architecture rule 3: permissions live in policies. One ability gives one row in `PolicyTest` and in the roles table.
4. Refused: a check in each controller. It would drift, as ADR 0041 says of the reading rule.

### 3.6 What a member without access gets

1. The locked shape of the space: `cuid`, `name`, `slug`, `emoji`, `type`, `space_group_cuid`, `position` and `locked: true`. The navigation shows the emoji, or the emoji of the type when there is none (fact 10), so the type is part of the shape on purpose: it tells what kind of place it is (a course, a chat).
2. The lock screen: its title, its text, its image and its ways in (3.10).
3. Never: the description of the space, its visibility, its posting policy, its link address, its access groups (names or count), its dates, any count (members, posts, lessons, events, unread messages), any name of a member, any activity (the dot, the last content date), any content or title of an item, its live channel, its presence.
4. Reason for the description: it was written for the readers of the space and can hold what only buyers should read. The lock screen has its own text, written for people without access, so a manager decides on purpose what goes out.
5. Reason for no count: a count of members tells the size of a paid group (business data of the community) and pushes people (the events design refused counts as pressure, 2.3). A manager who wants to say "120 members are inside" writes it in the text.
6. Refused: a manager switch "Show the member count" in 1.0. It adds a reader of member data to a page for people without access, for a sentence that the text already allows.

### 3.7 The navigation gets a second list

1. `SpaceTree::for()` keeps its meaning: the spaces that the reader reads. Nothing that calls it changes.
2. A new method `SpaceTree::forNavigation()` returns the same tree plus the spaces that pass `viewLocked`, in their place in the order of the managers, each serialized with `LockedSpaceResource` (3.6, point 1). The readable spaces get `locked: false` in `SpaceResource`.
3. Only the navigation uses it: the `spaceGroups` prop of the community pages of fact 6, except the settings page, and `GET /communities/{community}/space-groups`. A test lists the allowed callers and fails on any other.
4. The dots, the unread counts and the levels are set before the locked spaces are added, on the readable spaces only: a locked entry never has them.
5. A space group that holds only locked spaces shows with its name. A space group whose spaces are all hidden from the member stays out, as today.
6. The settings page keeps `SpaceTree::for()`: the space editor lists only the spaces that the manager reads (#1325).
7. Reason: fact 5. Five callers read the tree as "what I read". Adding locked spaces to it would put their events, resources and levels in front of people without access.
8. Refused: a flag on the entries of `SpaceTree::for()` that every caller must filter. One forgotten filter leaks content.

### 3.8 What the pages answer

1. For a member who sees the space locked, every page under the space (the space, a post, a page or lesson, a resource, an event) answers 403 with the page `Spaces/Locked`. Its props: the community, the navigation, the locked shape of the space and its lock screen. The props are the same whether the item of the address exists or not.
2. `SpaceAccess::readable()` is the one place: where it refuses a member today (fact 8, lines 77-80), it throws `LockedSpaceException` when `viewLocked` is true. The exception renders the page for a web request only, as `NoAccessException` does (fact 9); a request that expects JSON keeps the 403 of before.
3. The page writes no visit (fact 12): the visit runs only after the access check passes.
4. For a member and a hidden space (switch off): the 403 of today. For a space that does not exist: 404. For a visitor and a person who is not a member: the answer of a space that does not exist, locked or not.
5. Reason for 403 and not 200: the member may not read the space, and the status says so to every client, cache and test. The page is the body of the refusal, like the page without access of #1561.
6. Refused: a redirect from the item to the space page. It would tell, by the address of the redirect, that the item exists.
7. The answers side by side (a page is a web request; the API is any route under `{space}`):

| Case                           | Member, page                 | Member, API under `{space}` | Member, `GET .../lock-screen` | Visitor or non-member, page and API      |
| ------------------------------ | ---------------------------- | --------------------------- | ----------------------------- | ---------------------------------------- |
| The space does not exist       | 404                          | 404                         | 404                           | the answer of a missing space (ADR 0044) |
| Hidden (switch off, no access) | 403, the error page of today | 403                         | 403                           | the answer of a missing space            |
| Locked (switch on, no access)  | 403 with `Spaces/Locked`     | 403, same body as hidden    | 200 with the lock screen      | the answer of a missing space            |
| Readable                       | the space                    | the content                 | 404 (200 for its writers)     | today (public spaces only)               |

### 3.9 What the API answers

1. Every route under `{space}` answers a member without access exactly as today: 403 with the same body, locked or hidden. The binding of `{space}` does not change. A test runs the matrix of `HiddenSpacesMembersOutsideGroupsTest` again with the switch on and expects the same answers.
2. The navigation route gives the locked entries (3.7).
3. One new read gives the lock screen: `GET /communities/{community}/spaces/{lockedSpace}/lock-screen` (section 7). It has its own route parameter and its own binding, so no route under `{space}` changes.
4. Reason: a client that reads content gets no new answer to handle, and the locked state is learned only from the two routes made for it.
5. Refused: `GET .../spaces/{space}` answers 200 with the locked shape. Every client that reads a space would then have to tell a readable space from a locked one, and the binding of `{space}`, which guards all content routes, would need an exception.

### 3.10 The lock screen content

1. A title (one line of plain text, 100 characters at most; empty means the name of the space).
2. A text in Markdown (5 000 characters at most), rendered on the server by `App\Support\Markdown` when it is saved (ADR 0013), with `render()`: no mention links (an `@name` stays text). The images follow the rules of every text: an upload or an http or https address (ADR 0013, point 6; ADR 0040). Links are plain links: they open in a new tab with `rel="nofollow noopener noreferrer"` (ADR 0013, point 2). The video extension is off for this text (a new option of `render()`, like `$imageSizes`): a video link stays a link.
3. An optional image: one upload of the community, with its alternative text (125 characters at most; empty means decorative), re-encoded and sized by the upload pipeline (ADR 0040). The image and the images of the text keep their upload alive through `upload_usages.space_lock_screen_id`.
4. Ways in: 0 to 5, in order. A way in is a name (one line, 1 to 80 characters), a short text (one line, 0 to 200 characters, plain text, no Markdown) and a link (an http or https address, 2 048 characters at most, the rule of link spaces, `SpaceInputRules.php:40`). No price field, no checkout, nothing about a seller.
5. Plain text fields go through `PlainText::clean()` (rules.md, Architecture rule 13). The front end puts a link in an `href` only through `safeHttpUrl()` (Front-end rule 5).
6. The Markdown source goes to the people who write the lock screen only (the rule of ADR 0044, point 8). Every other reader gets the rendered HTML.
7. Reason for 5 ways in: the need is one to three offers per space; five leaves room and keeps the screen short at 360 px. Reason for no video player: the page is for people without access, a player loads a third party after a click, and a link does the job.
8. Refused: the description of the space as the text (3.6, point 4). A rich block editor (banner, cards, call to action) as comparable tools have: more code for what Markdown, an image and a list already give.

### 3.11 Where it is edited

1. On its own page, "Lock screen", reached from the space form of a `groups` space. The page holds the switch and the content, with a preview of what a member without access sees. One save writes both.
2. The space form shows one line under the access groups: "Members without access: do not see this space" or "see it with a lock", and the link "Edit the lock screen".
3. Reason: a Markdown text, an image and a list of five items do not fit a dialog at 360 px (the events design chose a page for the same reason, 6.3), and a switch next to its content prevents an empty lock screen by accident.
4. Refused: the switch in the space form and the content elsewhere. Two writes for one decision.

### 3.12 An empty lock screen

1. A manager may turn the switch on with nothing written. The member then reads the name of the space as the title, the sentence "This space is open to some members only.", and "Ask the team of the community how to get access." with a link to the page "About" of the community (which lists the team, `CommunityPolicy::view`).
2. The same sentence shows under the ways in when there are none.
3. Reason: an empty screen is a dead end; the team is the general way in of any community.

### 3.13 Live updates

1. A change of the switch sends `SpaceTreeChanged` (identifiers only, ADR 0075 point 5). It changes no read access, so it ends no live connection.
2. A change of access (a group, a rule, a role, a move) already sends `SpaceTreeChanged` and ends the live connections (ADR 0025, 0047, 0075): the entry turns from locked to readable, or back, at the next reload of the navigation.
3. The lock page subscribes to the community channel only, never to a space channel or a presence channel. On `community.space_tree.changed` it reloads the whole page: a member who just got access sees the content without a click.
4. A change of the lock screen text sends nothing in 1.0: a member reads the new text at the next load.

### 3.14 Locked for some, hidden for others

1. The switch is one value per space. For a given space, every member without access sees it the same way: locked when the switch is on, hidden when it is off. Where the access comes from (a group given by hand, an entitlement rule, a space group) does not matter: only `view` does.
2. A member who gains access sees the space at once; a member who loses it (a refund, the end of a plan, a removal from a group) sees it locked when the switch is on, hidden when it is off, and their notifications of that space go as today (ADR 0042).
3. Refused in 1.0: show the lock only to the members of chosen access groups (for example, the advanced course only to the buyers of the first one). Later, if a community asks for it (section 9).

### 3.15 Privacy

1. The lock screen stores no personal data: the text, the image and the links of the managers, and the space.
2. Opening a lock screen is not recorded: no visit row, no count, no log line with the member. The way-in links carry `noreferrer`, so the site of a way in does not learn the address of the space.
3. No change to the privacy policy, to the register of processing or to the member export.

### 3.16 API parity

1. Every screen action and every read has its route: the navigation (`GET .../space-groups`), the lock screen (`GET .../lock-screen`) and its write with the switch (`PUT .../lock-screen`). The existing abilities cover them: `communities:read` and `communities:write`, the abilities of the space routes (fact 19).
2. Reason: the lock screen is a setting of a space; a new ability would split one setting across two token choices.
3. Refused: a new ability `lock-screens:*`.

## 4. The data model

1. `spaces.show_locked`: boolean, not null, default false. Read with the tree, so the navigation needs no join.
2. Table `space_lock_screens` (rules.md, Data rules 1 and 2):

| Column                   | Rule                                                                    |
| ------------------------ | ----------------------------------------------------------------------- |
| `id`, `cuid`, timestamps | as every table                                                          |
| `community_id`           | `communities`, cascade (Architecture rule 1)                            |
| `space_id`               | `spaces`, cascade, unique: one lock screen per space                    |
| `title`                  | text, nullable, 100 characters at most                                  |
| `body`, `body_html`      | Markdown and its HTML, nullable, 5 000 characters at most               |
| `image_upload_id`        | `uploads`, nullable, `nullOnDelete`                                     |
| `image_alt`              | text, nullable, 125 characters at most                                  |
| `ways_in`                | JSONB, not null, default `[]`: a list of `{name, text, url}`, 5 at most |

3. `upload_usages.space_lock_screen_id`: `space_lock_screens`, cascade, and the check of one item widened to it (the pattern of fact 17, ADR 0014).
4. The ways in are a JSONB list, not a table: they are read and written together with their lock screen, have no identity of their own, and no route or other row names one. The order is the order of the list. Refused: a table with a `cuid` and a `position` per way in, for items that nobody addresses alone.
5. New constants in `App\Constants` and `constants.ts`: `MAX_LENGTH_LOCK_SCREEN_TITLE` (100), `MAX_LENGTH_LOCK_SCREEN_BODY` (5 000), `MAX_LENGTH_LOCK_SCREEN_IMAGE_ALT` (125), `MAX_LOCK_SCREEN_WAYS_IN` (5), `MAX_LENGTH_WAY_IN_NAME` (80), `MAX_LENGTH_WAY_IN_TEXT` (200). The link uses `MAX_LENGTH_SPACE_URL`.
6. Model `SpaceLockScreen` with its docblock, `Space::lockScreen()` (has one), and `SpaceLockScreenResource` declared with `#[UseResource]`. `LockedSpaceResource` is the alternate view of a space (rules.md, Architecture rule 6).
7. The action `UpdateSpaceLockScreen` behind `UpdatesSpaceLockScreens` (ADR 0006): it checks `manageSpaces` and `view`, refuses a space that is not `groups` or a personal community, cleans and validates, renders the Markdown, writes the row and `spaces.show_locked` in one transaction, syncs the upload usages, and sends `SpaceTreeChanged` when the switch changed.
8. Deleting a space deletes its lock screen (cascade). The community export gets `show_locked` in the row of the space and a file of lock screens (the setting of the community, like the rules of ADR 0047). No retention entry: the row lives with its space.

## 5. What a person without access gets, place by place

"Member" is a member of the community who sees the space locked (3.5). "Non-member" is a visitor or a signed-in person who is not a member. "Today" means the answer on `main` does not change. Each row names its test; the tests live in a new file `tests/Feature/LockedSpacesTest.php` unless another file is named.

| #   | Place                                                                                                                                                                                                                                        | Member without access                                                                                                                  | Non-member                                      | Test                                                                                                                                                                           |
| --- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| 1   | Navigation of every community page (`spaceGroups` prop)                                                                                                                                                                                      | the locked entry: the keys of `LockedSpaceResource` only, no dot, no count, no level                                                   | today (public tree only, never locked)          | the serialized prop of each page holds, for the locked space, exactly the allowed keys; with the switch off, the space is absent                                               |
| 2   | `GET /communities/{community}/space-groups`                                                                                                                                                                                                  | same as row 1                                                                                                                          | today                                           | the same assertion on the API answer, for a session and for a token                                                                                                            |
| 3   | Space group headings                                                                                                                                                                                                                         | a group with only locked spaces shows its name; a group with only hidden spaces does not                                               | today                                           | both cases                                                                                                                                                                     |
| 4   | The page of the space and every page under it (post, page, lesson, resource, event)                                                                                                                                                          | 403 with `Spaces/Locked`: the locked shape and the lock screen; same props for an item that exists or not                              | today: sign-in page, page without access, 404   | a new dataset over `HIDDEN_KIND_NAMES`: the props are equal for an existing and a missing item and hold no key outside the allowed list; a JSON request gets the 403 of before |
| 5   | Every API route under `{space}` (posts, comments, reactions, chat messages and threads, follows, levels, the visit, pages, progress, quiz, materials and their download, resources, capture, events, answers, calendar file, online members) | 403, the same body as a hidden space                                                                                                   | today: 404 as a missing space                   | `HiddenSpacesMembersOutsideGroupsTest` run with `show_locked` on: the answers equal those with it off                                                                          |
| 6   | `GET /communities/{community}/spaces/{space}`                                                                                                                                                                                                | 403, as today                                                                                                                          | today                                           | part of row 5                                                                                                                                                                  |
| 7   | `GET .../spaces/{lockedSpace}/lock-screen`                                                                                                                                                                                                   | 200 with the lock screen, without the Markdown source, the switch or any date                                                          | 404 (a visitor 401: the route needs an account) | 200 for locked; 403 for a hidden space; 404 for a missing space, a non-member and a member of another community; the keys of the answer                                        |
| 8   | Community home: "Recent resources" and "Next events"                                                                                                                                                                                         | nothing of the locked space                                                                                                            | today                                           | a locked resources space and a locked events space with content: the props of the home hold none of it                                                                         |
| 9   | Search of content (does not exist, fact 21)                                                                                                                                                                                                  | the future search reads `view` only and never lists a locked space or its name                                                         | same                                            | belongs to the search issue; this design adds the rule to the ADR                                                                                                              |
| 10  | Notifications: the list, the count, "Why did I get this?"                                                                                                                                                                                    | no row for an item of the space, as today; rows go when access ends (ADR 0042)                                                         | today (never told)                              | a post, a reply, a mention and an event in the locked space: no row and the same count for the member, with the switch on                                                      |
| 11  | Mentions                                                                                                                                                                                                                                     | a mention of the member in the space writes no notification (row 10); the suggestions list members, as today (ADR 0025, consequence 4) | today                                           | part of row 10                                                                                                                                                                 |
| 12  | Links to items of the space inside readable content                                                                                                                                                                                          | a plain link; opening it gives the lock page with nothing of the item                                                                  | today                                           | part of row 4                                                                                                                                                                  |
| 13  | The "Catch up" card (`GET .../catch-up`)                                                                                                                                                                                                     | nothing of the space (`viewableSpaces`, fact 13)                                                                                       | today (403)                                     | an announcement and a followed thread in the locked space: no line, `has_more` unchanged                                                                                       |
| 14  | Dots and visits (ADR 0048)                                                                                                                                                                                                                   | no dot; opening the lock page writes no visit row                                                                                      | today                                           | `space_visits` unchanged after the lock page; `has_new` absent from the entry                                                                                                  |
| 15  | The notification levels page and its API (`GET`, `PUT .../notification-levels`)                                                                                                                                                              | the space is not listed; a `PUT` for it answers 403                                                                                    | today                                           | both                                                                                                                                                                           |
| 16  | Events: "Next events", `GET .../events`, "My events" (`GET user/events`), the calendar file                                                                                                                                                  | nothing of the space; the calendar file route answers 403 (row 5)                                                                      | today                                           | a published event in a locked events space, with an answer of the member from before the loss of access: absent from the three lists                                           |
| 17  | Member directory, member pages, the team of "About"                                                                                                                                                                                          | as today: no access group, no space, no field about a locked space                                                                     | today                                           | the keys of a directory entry and of a member page do not change when a locked space exists                                                                                    |
| 18  | Live channels and presence                                                                                                                                                                                                                   | the space channel and its presence channel refuse; the lock page joins the community channel only                                      | today (no websocket for a visitor, ADR 0044)    | the authorization of both channels for the member answers 403 with the switch on; a Vitest test of the lock page: no `useSocket` call for a space channel                      |
| 19  | Live events of the community channel                                                                                                                                                                                                         | `community.space_tree.changed` with the community cuid only, as today                                                                  | today                                           | `LiveUpdatePayloadsTest` covers it; no new event class                                                                                                                         |
| 20  | Emails (notification emails, the weekly summary when built)                                                                                                                                                                                  | nothing: an email follows a notification row (row 10); the summary (#191) must read `viewableSpaces`                                   | today                                           | belongs to #191; the rule goes into the ADR                                                                                                                                    |
| 21  | Community export (operator)                                                                                                                                                                                                                  | not a reader: the export holds `show_locked` and the lock screens, as settings                                                         | not a reader                                    | `ExportCommunity` writes both                                                                                                                                                  |
| 22  | Member export                                                                                                                                                                                                                                | unchanged: no new personal data                                                                                                        | not a reader                                    | no change to `ExportUser`; its existing test stays green                                                                                                                       |
| 23  | Invitations, invite links, access group screens                                                                                                                                                                                              | not a reader of these screens (managers only); the mail and the banner name no group (fact 20)                                         | today                                           | no change; `viewAccessGroups` still guards the names                                                                                                                           |
| 24  | Public community page and the reads of visitors                                                                                                                                                                                              | not concerned (the member gets the community home)                                                                                     | never a locked space                            | `PublicCommunityPageTest`: a locked space is absent from the public tree and from the API reads of a visitor                                                                   |
| 25  | Settings page and space editor                                                                                                                                                                                                               | a moderator with `manage_spaces` outside the groups does not get the space in the editor (#1325); it is locked in their navigation     | not a reader                                    | both                                                                                                                                                                           |
| 26  | Page title, robots                                                                                                                                                                                                                           | the title of the page is the name of the space; `noindex` (a signed-in reader, ADR 0044 "Indexing")                                    | not served                                      | the header `X-Robots-Tag` of the lock page                                                                                                                                     |
| 27  | The image of the lock screen                                                                                                                                                                                                                 | the address of an upload, as every image of a text; it gives access to no other file                                                   | not served                                      | the usage keeps the upload after `uploads:prune`                                                                                                                               |

Places where the answer rests on a feature that is not built yet: row 9 (search) and row 20 (the weekly summary). The ADR states the rule for both, and their own issues carry the test.

## 6. Screens

### 6.1 The navigation entry

1. Built on the `NavItem` building block of #1579, with its lock icon. The entry shows the emoji of the space (or of its type), the name, and the lock at the end. No dot and no count, ever.
2. It is a working link to the address of the space, which shows the lock page. Its accessible name is "<name of the space>, locked": the lock icon is `aria-hidden`, and the word is visually hidden text. It is not `aria-disabled`: it leads somewhere.
3. On the lock page, the entry has `aria-current="page"` and the current style of #1579.
4. A locked link space shows the lock page, never its address.
5. Both themes, forced colors (the lock has its text alternative, so no meaning rests on the icon), brand tokens only, 44 px targets on small screens (rules.md, Front-end rule 9).

### 6.2 The lock page (`Spaces/Locked`)

1. In the `CommunityShell` with the navigation, like a space page, in the readable width.
2. Order: the title as the only `h1` (the lock screen title, or the name of the space); a line with the emoji or the type and the name of the space when the title differs; the line "Locked: you do not have access to this space." with the lock icon (text, not color); the image when there is one (its own ratio, width and height set so the page does not jump); the text (`MarkdownContent`); then, when there are ways in, the heading "Ways in" (`h2`) and a list.
3. Each way in is a list item: its name is the link (one link per item, the name as its text, "opens in a new tab" as visually hidden text), its short text below. The link opens in a new tab with `rel="noopener noreferrer"`, only through `safeHttpUrl()`.
4. With no way in: "Ask the team of the community how to get access." with a link to "About" (3.12).
5. No composer, no list, no tab, no count, no member, no "Sign in" or "Join": the reader is a member already.
6. On `community.space_tree.changed` the page reloads in full (3.13): a member who got access sees the space.
7. 360 px: one column, the image at the full width, the ways in stacked, no horizontal scroll, usable at 400% zoom.
8. The page title (`<title>`) is the name of the space.

### 6.3 The space form

1. For a `groups` space of a shared community, one line under "Access groups that can read": "Members without access do not see this space." or "Members without access see this space with a lock.", and the link "Edit the lock screen", which opens the page of 6.4. For another visibility, nothing.
2. The space editor of the settings (`SpaceTreeEditor`) marks a space that shows locked with the text "Shown locked" next to its name (text, not an icon only).

### 6.4 The lock screen editor

1. A page for the people who write it (3.4): `/community/{communitySlug}/space/{spaceSlug}/lock-screen` (`lock-screens.edit`). Anyone else gets the answer of the space page for them (`SpaceAccess`), or 403 for a member who reads the space and does not manage spaces.
2. At the top, the switch "Show this space to members without access, with a lock". Under it, the sentence: "Every member of the community who cannot open this space reads this page. Write nothing that is only for the members inside."
3. The fields: "Title" (the name of the space as its placeholder and its value when empty), "Text" (`MarkdownEditor`), "Image" with "Image description", and "Ways in": a list of up to five groups of three fields ("Name", "Short text", "Link"), with "Add a way in", and for each item "Move up", "Move down" and "Remove" buttons (no drag: every move works with the keyboard; the focus follows the moved item, as `data-move` does in `SpaceTreeEditor`).
4. A preview below (or beside, from the `md` width) that uses the component of 6.2 with the values of the form, so the manager sees what a member without access sees.
5. "Save" sends one `PUT` (section 7). Errors show next to their field with `role="alert"`; the focus stays. After the save, a status line says "Saved".
6. A form with changes asks before the manager leaves the page ("Discard your changes?").
7. The limits show as counters on the text fields, from the constants.

### 6.5 Empty and error states

1. Navigation: a member without access to any space and no locked space sees what they see today.
2. Lock page with an empty lock screen: 3.12.
3. Editor: no way in yet: "No way in yet. Without one, the lock screen tells members to ask the team." "Add a way in" is `aria-disabled` with the reason as text when five exist.
4. Editor errors: a link that is not http or https ("Use an address that starts with http:// or https://"), a name that is missing, a field too long, a space that is not for access groups (the form does not offer the switch then; the API answers 400).
5. A space deleted while a member reads its lock page: the next navigation reload drops it; opening it answers 404.

### 6.6 Keyboard, screen reader, themes

1. Every action of 6.1 to 6.4 works with the keyboard alone and has a visible focus (rules.md, Front-end rule 3). The switch is a real `switch` role with its label. A busy "Save" uses `aria-busy` and keeps the focus (Front-end rule 12).
2. The headings give the outline of the lock page: `h1` title, `h2` "Ways in", the names of the ways in are links inside list items (a screen reader announces "list, 3 items").
3. Both themes, forced colors, brand tokens only, no signal by color alone.
4. Release test of each screen slice, as the events design (11.6): axe in the Vitest tests of the navigation entry, the lock page and the editor; a written keyboard script (find a locked space, open it, follow a way in; write a lock screen, reorder, save); NVDA with a desktop browser and VoiceOver on a phone; 360 and 1920 px, 400% zoom, both themes, forced colors.

## 7. The API

Routes under `/api/v1` (`app/ApiRoutes.php`, ADR 0011). Each has a Bruno request, its OpenAPI text and Pest tests (`BrunoCollectionTest`, `OpenApiDocumentTest`, `ApiTokenAbilitiesTest`), and the limit of requests of ADR 0073.

| Method and path                                                | What                                                                                        | Ability             | Who                                             |
| -------------------------------------------------------------- | ------------------------------------------------------------------------------------------- | ------------------- | ----------------------------------------------- |
| `GET communities/{community}/space-groups`                     | the navigation, with the locked entries (`locked: true`) for a member                       | `communities:read`  | as today                                        |
| `GET communities/{community}/spaces/{lockedSpace}/lock-screen` | the lock screen                                                                             | `communities:read`  | `viewLocked`, and the people who write it (3.4) |
| `PUT communities/{community}/spaces/{space}/lock-screen`       | replaces the lock screen and the switch                                                     | `communities:write` | `manageSpaces` and `view`                       |
| `GET communities/{community}/spaces/{space}`                   | adds `show_locked` for the people who manage spaces (cut like `default_notification_level`) | `communities:read`  | as today                                        |

1. The answer of `GET .../lock-screen`: `space` (the locked shape), `title` (never empty: the name of the space when no title is written), `body_html` (empty string when none), `image` (`url`, `width`, `height`, `srcset`, `alt`, or null), `ways_in` (a list of `name`, `text`, `url`). For the people who write it, also `body`, `image_upload_cuid`, `show_locked` and `updated_at`.
2. The other answers of `GET .../lock-screen`: a member of the community and a hidden space: 403 (as the space routes); a member who reads the space and does not write the lock screen: 404 (there is no lock screen for them); a space that does not exist, a person who is not a member, a member of another community: 404; a visitor: 401 (the route is not public, ADR 0044 point 10).
3. The body of `PUT`: `show_locked` (strict boolean), `title`, `body`, `image_upload_cuid` (an upload of the same community, or null), `image_alt`, `ways_in` (the whole list). It answers 200 with the lock screen as its writers read it. Validation issues are 400 with the field names (`ways_in.2.url`). A space that is not `groups`, or of a personal community, with `show_locked: true`: 400 on `show_locked`.
4. `PATCH .../spaces/{space}` does not take `show_locked`: one writer for one setting.
5. Constants in `ApiRoutes.php` and `constants.ts`: `COMMUNITY_SPACE_LOCK_SCREEN` and the parameter `PARAM_LOCKED_SPACE`, with its binding `SpaceAccess::bindLocked()` next to `bindRoute()`.
6. `documentation/api/README.md` lists the routes.

## 8. Slices

Each slice fits one pull request. Server first, then screens. Slices 2 and 3 go out in the same release: between them, a locked entry leads to the 403 page of today.

1. Slice 1, "A lock screen can be written" (server, M). Scope: the ADR with its number, the status lines of ADR 0025 and ADR 0012 ("amended by"); the migration (`spaces.show_locked`, `space_lock_screens`, `upload_usages.space_lock_screen_id` and its check); the model, `SpaceLockScreenResource`, the constants; `UpdateSpaceLockScreen` with its contract; the reset in `UpdateSpace` when a space leaves `groups`; the option of `Markdown::render()` without videos; `show_locked` in `SpaceResource` for managers and in `space.schema.ts`; `PUT .../lock-screen` and `GET .../lock-screen` for its writers only; the community export; Bruno, OpenAPI, `documentation/api/README.md`; the rows of `roles-and-permissions.md`. Tests: the action (limits, the plain text cleaning in `PlainTextFieldsTest`, the Markdown rules: no mention link, no player, the image rules), the reset, the policy rows in `PolicyTest`, the upload usage after `uploads:prune`, the export, `ApiTokenAbilitiesTest`. Nothing changes for members: no reading code reads `show_locked` yet.
2. Slice 2, "Locked spaces in the navigation" (server and the navigation entry, M). Needs #1579 merged (its `NavItem` and its lock). Scope: `SpacePolicy::viewLocked`, `LockedSpaceResource`, `SpaceTree::forNavigation()`, its use by the navigation props and by `GET .../space-groups` (the community home keeps the readable tree for "Recent resources" and "Next events", `CommunityController.php:53-64`, and sends the navigation tree as its prop), `locked: false` in `SpaceResource`, `locked` in `space.schema.ts` (a union of the two shapes), the entry of 6.1, the "Shown locked" marker of 6.3 point 2, `backend.md` "Access groups". Tests: rows 1, 2, 3, 8, 10, 11, 13, 14, 15, 16, 17, 24, 25 of section 5; the test of the allowed callers of `forNavigation()`; `PolicyTest` rows of `viewLocked`; Vitest and axe for the entry.
3. Slice 3, "The lock page" (server and the page, M). Scope: `LockedSpaceException` and the branch in `SpaceAccess::readable()`, the binding `bindLocked()`, `GET .../lock-screen` for `viewLocked`, the page `Spaces/Locked` (6.2) with its full reload, the empty lock screen (3.12). Tests: rows 4, 5, 6, 7, 12, 18, 19, 26 of section 5; Vitest and axe for the page; the release test of 6.6.
4. Slice 4, "The managers write it" (screens, M). Scope: the line and the link in the space form (6.3), the editor page (6.4) with its preview, the image upload, the ways in list, the empty and error states (6.5), and "Copy from another space" if question 4 gets its recommended answer. Tests: Vitest and axe for the editor, the keyboard order of the moves, the release test of 6.6.

## 9. Later

1. Point 3 of the issue, the outline of a course: the lock screen of a course space gets the section and lesson titles (the columns of `Page::LIST_COLUMNS`, never a body), behind a switch of the managers. It attaches to `SpaceLockScreenResource` as a field `outline` and to the lock page as a block after the text.
2. Point 4 of the issue, visitors of a public community: the non-member branch of `SpaceAccess::readable()` renders the same lock page, with "Sign up" and "Sign in" first, when the space shows locked and the community has a public page; `PublicCommunity::tree()` gets the locked entries; the switch is then accepted for `members` spaces too. It needs its own amendment of ADR 0044 (point 4).
3. Show the lock to the members of chosen access groups only (3.14, point 3).
4. A live update of the lock screen text.

## 10. Questions for the owner

1. Should a member be able to hide the locked spaces from their own navigation? Recommended: no in 1.0; the managers choose which spaces show, and we add a switch if members ask for it. For a member: a member who will never buy keeps seeing the locks of the spaces that the managers show.
2. Where do locked spaces sit in a space group: in the order that the managers set, or at the end of the group? Recommended: in the order of the managers, so a community places its paid spaces where they make sense. For a member: the locks mix with the open spaces instead of being grouped at the bottom.
3. Should the platform count how many times each lock screen is opened (one number per space, no person)? Recommended: no; a manager who wants to measure puts campaign parameters in the links of the ways in, on the site that receives them. For a member: nothing changes; with a yes, a new number is stored about the visits of members, even without names.
4. Should a lock screen be written once for several spaces (for example, all the spaces of a paid space group)? Recommended: one lock screen per space, with a "Copy from another space" button in the editor (part of slice 4). For a member: nothing changes; for the managers, ten paid spaces with the same offers take one copy each instead of one shared text.
