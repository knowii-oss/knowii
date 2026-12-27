# 0088. Each access keeps its reasons, and one row says who is in a group

- Status: Accepted. Built: the reasons, their writer, the migration, and who sees them (points 1 to 4, 6 and 9), and the dates (points 5 and 7). Not built yet: purchases and cohorts
- Date: 2026-12-27
- Issue: #1452
- Design: [Access, plans and sales](../design/access-plans-sales/design.md), section 4
- Amends: [0047](0047-entitlement-rules-feed-access-groups.md) (point 14: the two flags; alternative 5), [0061](0061-invitations-carry-access-groups-and-tags-and-come-from-a-file.md), [0062](0062-invite-links-a-shared-link-to-join-a-community-with-set-access-groups-and-tags.md) and [0083](0083-new-members-get-marked-access-groups-and-a-landing-space.md) (a group that they give is a reason of its own kind, no longer "by hand")

## Context

A person is in an access group by a row of `access_group_members` with two flags, `manual` and `by_rule`. Everything that reads access reads this row. The flags say nothing about who gave the access, by which way and until when. A purchase and a cohort need an end, one person can have two purchases that give one group, and the end of one reason must not touch another.

## Decision

1. `access_group_grants` holds one row for each reason: the community, the group, the person, the kind, who gave it, the start, the end, a note, who changed it last, and when and by whom it was ended. The kinds are `manual`, `invitation`, `invite_link`, `new_member` and `rule`. A purchase and a cohort come later, each with a kind, a key and an index of its own. The unique index on the group, the person and the kind names the five kinds of now.
2. A grant is active when it was not ended, its start has passed and its end has not. A grant that ended never comes back. A new one is a new row.
3. `access_group_members` stays, without its flags: one row for a person and a group, exactly while one grant is active. **Every reader keeps reading this row and nothing else.**
4. `AccessGroupMemberships` is the one writer of both tables. It locks or inserts the row of the person first, then writes the grant, then deletes the row when no grant is active, in one transaction. The delete of a leave or a removal (`Community::removeUser`) goes through it too. The rule "Data" 11 gets the place of a purchase and of a member in the order of the locks.
5. `access:settle` runs each minute for the starts and the ends. A nightly run compares all rows with all grants and repairs a difference.
6. "Remove from the group" ends the reasons that people of the community gave (`manual`, `invitation`, `invite_link`, `new_member`). A rule, a purchase and a cohort have their own end.
7. An invitation and an invite link can give a group for a number of days from the day a person accepts it. An import from a file gives none. One person gets one such length for one group.
8. A pause is not a state of a grant. What pauses ends its grants, and makes new ones when it goes on.
9. One migration writes a `manual` or a `rule` grant for each flag, and drops the flags. It changes no row: a row of a person who is not in the community stays, with its reason. The old rows have no giver: the screen says "Given before the reasons were kept".

### Settled with the first slice (2026-12-27)

1. A reason exists only for a member of the community. The writer reads the row of the member under a shared lock before it writes a reason, and a leave deletes the reasons and the rows of the person in that community.
2. An invitation keeps who sent it (`community_invitations.invited_by_id`). For a row of an import it is the person who confirmed the import. This person is the giver of the reason `invitation`.
3. The same kind of reason again changes nothing: the first giver and the first date stay.
4. Events go out only when the person enters or leaves the group, not when one of several reasons changes.
5. A removal that leaves a reason answers with the member and what stays, so a screen can say it. A removal that leaves none answers without a body.
6. An answer holds at most the 20 newest reasons that ended. The export holds all of them.

### Settled with the dates (2026-12-27)

1. A read never writes. Between the end of a reason and the next run of `access:settle`, at most about a minute, the row still opens the spaces. The writer settles first the one person and group that it is about to change, under its own locks. So a change, a removal or a new reason never works on a reason whose end passed, and never brings one back. "Your access" and the member list show a reason whose end passed as ended.
2. `access:settle` works on 500 reasons at a time. A run that comes late or twice gives the same rows. The events, the notifications and the end of the live connections go after the commit.
3. A reason that an invitation or a link gave for a number of days keeps that number (`access_group_grants.access_days`). It is how "one length for one person and one group" is known. A second length gives nothing, also a longer one. An invitation or a link without an end takes the end away. A manager can always give the group again by hand.
4. A leave ends such a reason and keeps its row for `RETENTION_ENDED_GRANTS_DAYS`. This changes point 1 of the first slice for these reasons only: the other ones are deleted.
5. A number of days ends at the end of the last day, in the time zone of the person who joins. A date by hand is an instant that the client gives: the screens give the last second of the day, in the time zone of the manager.
6. The reminder is claimed with one write on the reason, so two runs send one. A new end makes a new reminder possible.

## Consequences

1. No rule of reading changes: `SpacePolicy::view`, `SpaceReaders` and the counts stay as they are.
2. A later reason adds a column that is null for the rows of before, and changes no row.
3. An access ends at most about a minute after its time. It needs a scheduler that runs, and the health check looks at it.
4. The managers read who gave an access and until when. A purchase and a rule are named to the owner and the admins only: a moderator reads "another way".
5. The rows that ended are personal data with their own period (`RETENTION_ENDED_GRANTS_DAYS`). They are in the exports.

## Alternatives considered

1. One more flag for each way in: a flag holds no date, no author and no second purchase.
2. The grants as the row that everybody reads: a person has several, so every count and every query needs a "distinct" and a date. ADR 0047 refused it for this reason, and this decision keeps the reason: the readers have one row.
3. An end date on the row that everybody reads: each reader, in PHP and in SQL, would compare a date.
4. One table for each kind of reason: "is one still active" would ask all of them, under one lock.
