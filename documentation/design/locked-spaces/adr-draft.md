# NNNN. A space for access groups can show locked to the members without access, with a lock screen that its managers write

- Status: Proposed (draft of the design [Locked spaces](design.md); the number is given at the build)
- Date: 2026-12-19
- Issue: #1421
- Pull request: none yet
- Amends: [0025](../../adr/0025-access-groups.md) (point 5 is replaced; alternative 3 is taken), [0012](../../adr/0012-space-groups-and-typed-spaces.md) (point 8: the navigation)

## Context

[ADR 0025](../../adr/0025-access-groups.md) point 5 hides a restricted space from the members outside its access groups, in the navigation and everywhere else, so nobody learns that it exists. Showing such a space as locked was logged as an option for later (alternative 3).

Communities with paid or reserved spaces need the opposite for some of them: the members without access must see that the space exists and read how to get in, because that is how they find the offers. The platform does not sell, and it holds nothing made for one community or one seller: the need is a general setting.

Today the rule "hidden everywhere" is safe because one method, `SpacePolicy::view`, decides every read, and the navigation (`SpaceTree::for()`) lists only what passes it. Other code reads that same tree as "the spaces that I read": the recent resources and the next events of the community home, `UpcomingEvents`, the notification levels and the public tree. Showing a name must not open any of these.

The owner decided the scope on 2026-12-19: the setting and the lock in the navigation, the lock screen with its ways in, and the tests that a locked space gives nothing else away. The outline of a course on the lock screen and the lock screen for visitors come later.

## Decision

### The setting

1. A space has the setting `show_locked` (boolean, false by default for every existing and new space): "Show to members without access, with a lock". It is accepted only for a space with the visibility `groups` in a shared community (400 otherwise). When a space leaves `groups`, the setting goes back to false in the same transaction.
2. The people who manage spaces and read the space set it and write the lock screen: `CommunityPolicy::manageSpaces` and `SpacePolicy::view` (the owner, the admins and the moderators with `manage_spaces`, [ADR 0017](../../adr/0017-roles-with-configurable-moderator-rights.md); #1325). No new moderator right.
3. The setting is per space. There is no setting per space group: whether a space shows must not depend on two settings, and a new space starts hidden.

### Point 5 of ADR 0025, replaced

4. A restricted space is hidden from the members outside its access groups, in the navigation and everywhere else, unless its managers show it locked. A member of the community who cannot read a space that shows locked gets its name, its emoji, its type and its lock screen, and nothing else. Every read of content still goes through `SpacePolicy::view`, which does not change (navigation of content, pages, API, channels, presence, notifications, feeds, exports). The lock screen is a separate answer that carries only what the managers wrote for it.
5. `SpacePolicy::viewLocked` is the one place that decides who sees a space locked: a member of the community, a shared community, a `groups` space with `show_locked`, and `view` false. No other code tests `show_locked` to show something. The owner and the admins read every space and never see a lock.
6. A visitor and a signed-in person who is not a member never get a locked space: every answer of [ADR 0044](../../adr/0044-public-spaces-for-visitors.md) point 4 and [ADR 0011](../../adr/0011-rest-api-design-guide.md) point 10 stays.

### What a member without access gets

7. The locked shape of the space (`LockedSpaceResource`): `cuid`, `name`, `slug`, `emoji`, `type`, `space_group_cuid`, `position`, `locked: true`.
8. The lock screen (`space_lock_screens`, one per space): a title (100 characters), a Markdown text (5 000 characters) rendered on the server with `Markdown::render()` ([ADR 0013](../../adr/0013-markdown-rendered-on-the-server.md)) without mention links and without video players, an optional uploaded image with its alternative text, and 0 to 5 ways in (`ways_in`, JSONB): a name (80 characters), a short plain text (200 characters) and an http or https address. A way in is only a link: no price, no checkout. The Markdown source goes to the writers of the lock screen only.
9. Never: the description of the space, its visibility, its posting policy, its link address, its access groups, its dates, any count, any name of a member, any activity (the dot, the unread count, the last content date), any item or title of an item, its live channel or its presence. No setting of the managers shows a count in this decision.

### The navigation

10. `SpaceTree::for()` keeps its meaning: the spaces that the reader reads. `SpaceTree::forNavigation()` adds the spaces that pass `viewLocked`, in the order of the managers, after the dots and the counts are set on the readable ones. Only the navigation uses it: the `spaceGroups` prop of the community pages (not the settings page) and `GET /communities/{community}/space-groups`. A test lists its allowed callers. This amends point 8 of [ADR 0012](../../adr/0012-space-groups-and-typed-spaces.md).
11. A space group with only locked spaces shows its name; a space group with only hidden spaces stays out for a member.

### The answers

12. Pages: for a member who sees the space locked, every page under the space (the space, a post, a page or lesson, a resource, an event) answers 403 with the page `Spaces/Locked` (the community, the navigation, the locked shape and the lock screen), the same whether the item of the address exists or not. `SpaceAccess` is the one place: where it refuses a member, it throws `LockedSpaceException` when `viewLocked` is true. A request that expects JSON keeps the 403 of before. The page writes no visit.
13. API: every route under `{space}` answers a member without access as before: 403, the same body for a locked and a hidden space. The lock screen has its own read, `GET /communities/{community}/spaces/{lockedSpace}/lock-screen`, with its own binding: 200 for `viewLocked` and for the writers of the lock screen; 403 for a member and a hidden space; 404 for a member who reads the space and does not write it, for a space that does not exist and for a person who is not a member; 401 for a visitor. `PUT .../spaces/{space}/lock-screen` replaces the lock screen and the setting in one write. The abilities are `communities:read` and `communities:write` ([ADR 0022](../../adr/0022-api-token-abilities.md)).

### Live updates and privacy

14. A change of the setting sends `SpaceTreeChanged` (identifiers only, [ADR 0075](../../adr/0075-live-connections-end-with-the-access.md)) and ends no live connection: no read access changes. The lock page joins the community channel only and reloads in full on `community.space_tree.changed`, so a member who gets access sees the space.
15. Nothing about the readers of a lock screen is stored: no visit, no count, no log line with the member. The way-in links open with `noreferrer`. The lock screen holds no personal data, so the privacy policy and the member export do not change. The community export holds the setting and the lock screens.

## Consequences

1. Two lists of spaces exist. Code that needs "the spaces that I read" uses `SpaceTree::for()` or `NotificationAccess::viewableSpaces()`, never `SpaceTree::forNavigation()`. `documentation/architecture/backend.md` ("Access groups") says it, and the test of the allowed callers enforces it.
2. Every new way to read or list space content (search, the weekly summary, feeds, webhooks) reads `SpacePolicy::view` and never lists a locked space or its name. A new place that shows a locked space asks `viewLocked` and sends `LockedSpaceResource` only.
3. `tests/Feature/LockedSpacesTest.php` holds the table of the design (section 5), and the matrix of `HiddenSpacesMembersOutsideGroupsTest` runs with the setting on and expects the same answers as with it off.
4. A member learns that a locked space exists and what its managers wrote about it. A member outside the groups could already learn that a space exists from a 403 (ADR 0011 point 10); the setting makes it visible on purpose, space by space.
5. `roles-and-permissions.md` gets the rows "See a space locked" (`SpacePolicy::viewLocked`) and "Write the lock screen and show a space locked" (`manageSpaces` and `view`), and loses item 2 of "Later".
6. The outline of a course on the lock screen and the lock screen for visitors (#1421, points 3 and 4) extend this decision later; the second one amends ADR 0044 point 4.

## Alternatives considered

1. Keep every restricted space hidden (ADR 0025 point 5 as it was): members do not find the spaces that they could join.
2. A setting per space group, or per space group and per space: whether a space shows would depend on two settings, and a new space in such a group would show before its lock screen is written.
3. Add the locked spaces to `SpaceTree::for()` with a flag that every caller filters: one forgotten filter shows the events, the resources or the levels of a space to people without access.
4. `GET .../spaces/{space}` answers 200 with the locked shape: the binding of `{space}`, which guards every content route, would need an exception, and every client of a space would have to handle a second shape.
5. Show the description of the space on the lock screen: it was written for the readers of the space.
6. A manager switch to show the member count: a count tells the size of a paid group and pushes people; the text of the lock screen can say it when a community wants to.
7. Offer cards with prices and a checkout, as comparable tools have: the platform does not sell; a way in is a link.
