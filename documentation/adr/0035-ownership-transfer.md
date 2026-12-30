# 0035. The owner transfers a community to a member and becomes an admin

- Status: Accepted
- Date: 2026-11-14
- Issue: #1339, changed by #1910 (2026-12-30: points 3, 5, 6 and 7)
- Pull request: #1357

## Context

A community has one owner (`communities.owner_id`). The owner is not a row of the member table, and the role hierarchy gives them rank 4 ([ADR 0017](0017-roles-with-configurable-moderator-rights.md)). Until now the owner could not give the community to someone else, and they cannot leave it (#1338): a person who stops running a community could only delete it.

The change is sensitive. The new owner can delete the community and remove the former owner, and the former owner cannot undo the transfer by themselves.

## Decision

1. `POST /api/v1/communities/{community}/ownership` (ability `communities:write`) with `member` (the user cuid of the new owner) and `password` (of the current owner). `App\Actions\Communities\TransferCommunityOwnership` does it behind `TransfersCommunityOwnership` ([ADR 0006](0006-actions-behind-contracts.md)).
2. Only the owner transfers (`CommunityPolicy::transferOwnership`). A personal community never changes its owner: it is the private space of one member.
3. Every member who can own one more community can receive it (2026-12-30, #1910; before, only an admin): a person with a confirmed address, who does not own the most communities already ([ADR 0077](0077-one-account-owns-at-most-ten-shared-communities.md)). A plan can give a community a number of admins and moderators, and the way through the role of admin is closed when that number is reached. A member who cannot receive the community gives a 422; a user who is not a member gives a 404.
4. The owner confirms with their password (a 400 on `password` when it is wrong), and with the code of the authenticator app or a recovery code (`code`) when two-factor authentication is on, as for the deletion of the account (a 400 on `code` when it is missing or wrong; the wrong codes count per account with the sign-in, `App\Support\SecondFactorTries`). The code is the last check, after the new owner ([ADR 0071](0071-the-two-factor-code-is-the-last-check-and-a-closed-second-step-sends-a-mail.md)). The route has its own rate limit (`ownership-transfers`, 5 per minute per user), so nobody can try many passwords on it. The deletion of a community asks for its name only, but a deletion gives nobody control over the members and their content. The server checks that name too (2026-11-24): `DELETE /api/v1/communities/{community}` takes `name` in its body, which must be the name of the community, whatever the case (a 400 on `name` otherwise), and the screen sends what the owner typed. A token needs the ability `communities:delete` for it, never `communities:write` ([ADR 0022](0022-api-token-abilities.md)).
5. One transaction, which runs again after a deadlock (3 attempts in all). Each attempt reads the owner (409 when it is another one) and the role of the new owner (422) again under its locks, then: the new owner leaves the member table, `owner_id` changes, and the former owner becomes an admin. When the new owner was a plain member and the team has no free place on the plan of the community, the former owner becomes a member instead (2026-12-30, #1910). Nobody loses a role without knowing it: the screen says what both people become before the password, and the request needs `accept_member_role: true` (a 400 on this field without it, and nothing changes). The free places are read again under the lock of the community. Access groups and course progress do not change, except for a former owner who becomes a member: they get the groups of every new member ([ADR 0083](0083-new-members-get-marked-access-groups-and-a-landing-space.md), point 8). The name and the address of the community do not change.
6. The new owner gets an email (`App\Mail\CommunityOwnershipTransferred`), which says whether the former owner is an admin or a member now. The members get `community.members.changed`, like any role change.
7. The transfer applies at once. The new owner does not accept it first: they can give the community back the same way, and they can leave after that.

## Consequences

1. The owner can leave a community in two steps: transfer the ownership, then leave (#1338).
2. A community always has exactly one owner. Nothing in the code may set `owner_id` except this action and the creation of the community.
3. The former owner who became a member gets a role again from the new owner, when the team has a free place.
4. An account without a usable password (a future sign-in with an identity provider only, [ADR 0010](0010-own-accounts-optional-oidc.md)) cannot transfer a community. That work must add another confirmation, for example a sign-in link.
5. An API token with `communities:write` is not enough to transfer a community: the caller also needs the password of the owner.

## Alternatives considered

1. The new owner accepts the transfer first (a pending transfer with an email link): safer against a mistake, but it adds a state, a table and an expiry for a rare action between two people who already run the community together. To add if owners ask for it.
2. Only an admin can receive the community, as it was until 2026-12-30: a wrong choice in a long list is less easy to make. But a community with a full team could be given to nobody except its team. The screen now searches by name, shows the username and the role of each person, and names the chosen one again before the password.
3. No password, the name of the community instead (like the deletion): a stolen session could give the community away for good.
4. The former owner leaves the community: they would lose their access with one click. They can leave after the transfer if they want to.
