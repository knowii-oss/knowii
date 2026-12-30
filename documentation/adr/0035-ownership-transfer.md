# 0035. The owner asks a member to own the community, and the member says yes first

- Status: Accepted
- Date: 2026-11-14
- Issue: #1339, changed by #1910 (2026-12-30: every point except 2)
- Pull request: #1357

## Context

A community has one owner (`communities.owner_id`). The owner is not a row of the member table, and the role hierarchy gives them rank 4 ([ADR 0017](0017-roles-with-configurable-moderator-rights.md)). Until now the owner could not give the community to someone else, and they cannot leave it (#1338): a person who stops running a community could only delete it.

The change is sensitive. The new owner can delete the community and remove the former owner, and the former owner cannot undo the transfer by themselves. The new owner takes over duties: the community, its members and their data, and one of the communities that one account can own ([ADR 0077](0077-one-account-owns-at-most-ten-shared-communities.md)).

## Decision

1. The owner asks a member, and nothing changes before the member says yes (2026-12-30, #1910). `App\Actions\Communities\TransferCommunityOwnership` holds the three acts behind `TransfersCommunityOwnership` ([ADR 0006](0006-actions-behind-contracts.md)):
   - `POST /api/v1/communities/{community}/ownership-offer`: the owner asks, with `member` (the user cuid of the person) and `password` (of the owner). 201 with the question.
   - `POST .../ownership-offer/acceptance`: the member says yes. 200 with the community.
   - `DELETE .../ownership-offer`: the owner takes the question back, or the member says no. 204.

   The yes, the no and the take-back name the question that the person read, in `offer` (its `cuid`): an answer from an old page is never for a newer question, whose terms can be other ones (409).

   `GET .../ownership-offer` gives the open question to these two people. Every other member gets a 404, as when there is none, and a person who is not in the community a 403, as for each read of a community. The reads need the ability `communities:read`, the acts `communities:write`.

2. Only the owner asks (`CommunityPolicy::transferOwnership`). A personal community never changes its owner: it is the private space of one member.
3. Every member who can own one more community can be asked (2026-12-30, #1910): a person with a confirmed address, who does not own the most communities already ([ADR 0077](0077-one-account-owns-at-most-ten-shared-communities.md)). A plan can give a community a number of admins and moderators, and the way through the role of admin is closed when that number is reached. The question checks it, and the yes checks it again. A member who cannot own the community gives a 422, and the owner does not read why, because it is about the account of the member; a user who is not a member gives a 404.
4. The owner confirms the question with their password (a 400 on `password` when it is wrong), and with the code of the authenticator app or a recovery code (`code`) when two-factor authentication is on, as for the deletion of the account (a 400 on `code` when it is missing or wrong; the wrong codes count per account with the sign-in, `App\Support\SecondFactorTries`). The code is the last check, after every rule about the question ([ADR 0071](0071-the-two-factor-code-is-the-last-check-and-a-closed-second-step-sends-a-mail.md)). The route has its own rate limit (`ownership-transfers`, 5 per minute per user), so nobody can try many passwords on it. The member says yes without a password: they lose nothing by it, and the card says everything beside the button. The deletion of a community asks for its name only, but a deletion gives nobody control over the members and their content. The server checks that name too (2026-11-24): `DELETE /api/v1/communities/{community}` takes `name` in its body, which must be the name of the community, whatever the case (a 400 on `name` otherwise), and the screen sends what the owner typed. A token needs the ability `communities:delete` for it, never `communities:write` ([ADR 0022](0022-api-token-abilities.md)).
5. A question is a row of `ownership_offers`, one for a community (a unique `community_id`): a second one gives a 409 until the owner takes the first one back. It ends after 7 days (`Constants::OWNERSHIP_QUESTION_DAYS`), when the member leaves, is removed or deletes the account, and when the person who asked is not the owner any more. `App\Support\OwnershipOffers::open()` is the one place that says whether a question is open; no job ends it. The row goes with the answer, and the daily deletion takes a question that ended. An account asks 5 times a day (`OWNERSHIP_QUESTIONS_PER_DAY`; the day starts with the first question), because each question sends an email.
6. The yes is one transaction, which runs again after a deadlock (3 attempts in all). Each act takes the lock of the community first, so of a yes, a no, a question taken back and a new question at the same moment, the second one finds what the first one left (409, "This question is over"). Under the locks, the yes reads the question, the role of the member and their account again, then: the new owner leaves the member table, `owner_id` changes, and the former owner becomes an admin. When the new owner was a plain member and the team has no free place on the plan of the community at that moment, the former owner becomes a member instead. Nobody loses a role without knowing it: before the password, the owner reads that they become "an admin, or a member when the team has no free place at that moment", and the question holds `accept_member_role: true`. Without this field and without a place, the question is refused (a 400 on the field), or the yes is (a 422 with words for the member), and nothing changes. A refused yes leaves the question open, because each reason can go away before its end. Access groups and course progress do not change, except for a former owner who becomes a member: they get the groups of every new member ([ADR 0083](0083-new-members-get-marked-access-groups-and-a-landing-space.md), point 8). The name and the address of the community do not change. The new owner accepts the data processing agreement of the instance with the yes, as at the create of a community: `dpa_accepted_at` and `dpa_version` are the ones of the yes.
7. The member reads the question in a card at the top of the community home: what the owner does, for how many members they are responsible, that it takes one of the communities that they can own, what the former owner becomes, and until when they can answer. When they cannot say yes now, the reason stands in the place of the button. The owner sees the open question in the settings, in the place of the button.
8. Emails, all of them account mail ([ADR 0054](0054-email-delivery-the-mail-queue-the-budget-bounces-and-the-one-click-stop.md)): the question to the member (`OwnershipAsked`), the yes or the no to the person who asked (`OwnershipAnswered`), and what the new owner can do now (`CommunityOwnershipTransferred`). An email can come late, or not at all (a limit of the mail provider, an address that bounced), so the owner reads that the card is on the home of the community. No email when the question is taken back or ends, and none that is not true any more at the send: a question that is over, or an answer whose reader has another role since. After a yes, a no and a take-back, the members get `community.members.changed`, like any role change: the open pages of the two people read the question again.

## Consequences

1. The owner can leave a community in three steps: ask a member, wait for the yes, then leave (#1338).
2. A community always has exactly one owner. Nothing in the code may set `owner_id` except this action and the creation of the community.
3. The former owner who became a member gets a role again from the new owner, when the team has a free place.
4. An account without a usable password (a future sign-in with an identity provider only, [ADR 0010](0010-own-accounts-optional-oidc.md)) cannot ask a member to own a community. That work must add another confirmation, for example a sign-in link.
5. An API token with `communities:write` is not enough to give a community away: the caller also needs the password of the owner. It is enough to say yes for the account of the token.
6. An owner whom nobody wants to follow keeps the community, or deletes it.

## Alternatives considered

1. The transfer applies at once, and the new owner reads it in an email: no state and no table. Refused: duties for a community and its members need a yes, and the way back needs the same trust again.
2. Only an admin can be asked: a wrong choice in a long list is less easy to make. Refused: a community with a full team could then ask nobody except its team. The screen now searches by name, shows the username and the role of each person, and names the chosen one again before the password.
3. No password, the name of the community instead (like the deletion): a stolen session could give the community away for good.
4. The former owner leaves the community: they would lose their access with one click. They can leave after the transfer if they want to.
5. The member also confirms with a password: refused. A signed-in person says yes to an invitation the same way, and a new owner who changes their mind asks another member.
6. The question is a notification with an answer in it: a new kind, with its switches and its place in the summary, for a rare act between two people. The card stands on the page that members open first, and the email leads to it. A notification can come later.
