# 0083. New members get marked access groups and a landing space

- Status: Accepted. Amended by [0088](0088-each-access-keeps-its-reasons-and-one-row-says-who-is-in-a-group.md): the groups of a new member keep the reason "new member"
- Date: 2026-12-20
- Issue: #1398
- Pull request: #1800
- Design: [Onboarding of new members](../design/onboarding/design.md)
- Amends: [0044](0044-public-spaces-for-visitors.md) (point 6 of "Who can join": a join gives the marked access groups), [0057](0057-the-landing-after-the-address-check-travels-in-the-link.md) (consequence 12: the first page after a join is `Landing::afterJoin()`, beside `Landing::remember()`)

## Context

A community wants every person who joins to get the same base access (for example a free tier) and to start in one place (a welcome space). A new member wants to know what to do first. Before this decision, an open join gave no access group ([ADR 0044](0044-public-spaces-for-visitors.md) point 6 of "Who can join"); an invitation and an invite link gave only their own groups ([ADR 0061](0061-invitations-carry-access-groups-and-tags-and-come-from-a-file.md), [ADR 0062](0062-invite-links-a-shared-link-to-join-a-community-with-set-access-groups-and-tags.md)). Every join went to the community home or reloaded the page of the person.

The owner decided the scope on 2026-12-19: the access groups of every new member, the landing space and a "Getting started" card. A welcome message, a welcome email, a checklist that the managers write, an own text of the invitation email, required profile fields and a product tour come later. Nothing is made for one community: every value is a setting of a community. The design was approved on 2026-12-20.

## Decision

### The setting "New members"

1. An access group has the mark "Every new member gets this group" (`access_groups.for_new_members`, boolean, false by default). A community has a landing space (`communities.landing_space_id`, a space of the community that is not a link space, or empty for the community home; `nullOnDelete`). A deleted group takes its mark with it.
2. The owner and the admins set both, in one setting: `CommunityPolicy::manageOnboarding`, like "Who can join" and the invite links ([ADR 0062](0062-invite-links-a-shared-link-to-join-a-community-with-set-access-groups-and-tags.md) decision 9). A mark gives a group to anyone who joins, by every way in. No new moderator right.
3. `GET` and `PUT /communities/{community}/onboarding`, with `communities:read` and `communities:write`. A personal API token also needs `groups:write` when the list of marked groups changes. The `PUT` replaces both fields. It answers as the other settings of a community: 404 for an unknown community, 403 for a person without `manageOnboarding` (a person who is not a member too), then 400 for the shape of the body, 403 for a token without `groups:write` whose list differs from the stored one, 409 with the stored setting when it is not the one that the client names (`expected`, optional, #1824), 400 for a personal community, for a group that is not of the community, for a group that an entitlement rule feeds, and for a space that is not of the community or is a link space.
4. `UpdateOnboarding` locks the community row `FOR UPDATE` (the first lock of every join), then the access groups of the community `FOR UPDATE` (the insert of a rule waits for it), then checks and writes, in one transaction. `SetAccessGroupRules`, the writer of the rules, locks the row of the group `FOR UPDATE` first in its transaction, before it reads the rules.
5. A group that an entitlement rule feeds is never marked: a paid group follows what a person owns ([ADR 0047](0047-entitlement-rules-feed-access-groups.md)). The setting refuses it whether the feature of ADR 0047 is on or not. A rule that a manager adds to a marked group wins: `SetAccessGroupRules`, the one writer of the rules, clears the mark in its transaction. The mark does not come back when the last rule goes.
6. `for_new_members` is on every answer of an access group. The update of a group does not take it: one writer for one setting. The community export holds the marks and the landing space.

### What a join gives

7. In each of the three joins, in its transaction, the marked groups without a rule are given with the groups of the invitation or of the invite link, through `JoinGrants::apply()`, by hand (`manual`). A group that the way in also gives counts once. A role does not change it.
8. Only a join gives them: not an invitation accepted by a person who is already a member, not a transfer of the ownership that makes the former owner an admin, not a change of role, not an entitlement rule, never the owner. A hand removal holds for that membership. A person who leaves or is removed and comes back gets the marks of that moment. A former owner who becomes a member (2026-12-30, #1910, [ADR 0035](0035-ownership-transfer.md)) gets them too: an owner has no access group, and a member without one reads less than a person who joins today.
9. A mark changes nothing for the members who joined before: added, it gives the group to nobody; removed, it takes it from nobody.
10. Point 6 of "Who can join" of ADR 0044 becomes: "Joining gives the access groups that the managers marked for every new member, and no other group by itself."

### The first page after a join

11. `Landing::afterJoin(User $member, Community $community, ?string $from = null)` chooses the page after a join, after its commit: the page that the person opened (`from`), when it is a page in a space of the community that the member now reads (`SpacePolicy::view`), or the search or the members of the community with a question (`?query=`), which goes along; else the landing space, when the member reads it; else the community home. It never gives a page without access or a lock page. The link of an invitation and the page of an invite link redirect to it; both join answers of the API hold `metadata.landing`; the open join takes `from`.
12. The address check, the sign-in link and the other sign-ins do not change. A person who signs up is never a member at the address check, so `Landing::remember()` never sees a new member: the first page belongs to the join. This amends consequence 12 of [ADR 0057](0057-the-landing-after-the-address-check-travels-in-the-link.md).

### The "Getting started" card

13. `community_members.getting_started`: `open`, `hidden`, `done` or null (null: no card, for the members from before and the former owner after a transfer). The three joins write `open`. The steps are not stored: "Complete your profile" (a picture or a headline), "Read" the landing space (a visit of it) and "Write your first post or message" tick from the data that exists. Since #1864 ([ADR 0085](0085-a-program-points-at-its-steps-and-opens-nothing.md)) a step comes after the landing space when the community has a published program that is marked "Start here": "Start with" the program, or "Choose where to start" with several of them. It ticks when the member started any program of the community, marked or not: a member with a running program has chosen. The card shows on the community home and on the dashboard; a member hides it with one click and shows it again from the page "About". A page load writes `done` once when every step is done, and an open card that reads this at the focus of the window stores it with the `PATCH`; a read through the API writes nothing.
14. The card routes use `user:read` and `user:write`: the card is a personal choice of the member about their own screens.

## Consequences

1. `roles-and-permissions.md` gets the row of `manageOnboarding`, and later the row of the card. The sentence "Joining gives no access group" changes with the slice that gives the marks at the join.
2. Every new way to join calls `JoinGrants::apply()` with the marks and writes `getting_started = 'open'`. Every new writer of the entitlement rules clears the mark of the group.
3. The member export holds the state of the card, and the privacy policy names it. The marks and the landing space are settings of the community, in the community export.
4. A welcome message, a welcome email, an invite link with its own landing space, and a page or a lesson as the landing attach to the setting "New members" and to `Landing::afterJoin()` later.

## Alternatives considered

1. A link table between communities and groups, or a JSON list of group identifiers on the community: one more table for one yes or no per group, or a list without a foreign key.
2. The moderators with `manage_members` set the marks: they give groups to one person at a time; a mark gives a group to anyone who joins.
3. Keep the mark of a group that gets a rule and skip the group at the join: the form would hold a checked group that the setting refuses.
4. The groups of an invitation or a link replace the marks: a manager who invites a buyer of a paid group would have to add the free group by hand each time.
5. A "default" source of a membership beside `manual` and `by_rule`, so that a mark could add and remove the group like a rule: it changes the reading rule of the memberships of ADR 0047 for a case that the managers handle by hand.
6. Apply a new mark to every current member at the save: a bulk change of access hidden in a setting.
7. The landing space after every join: the person who joined from a post would lose the post.
8. A card state on the account, or a stored row per step: one card for every community, or data that the content already says.
