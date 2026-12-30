# 0077. One account owns at most ten shared communities

- Status: Accepted
- Date: 2026-12-18
- Issue: none
- Pull request: none
- Amends: [0033](0033-unique-names-for-shared-communities.md) (a name of a shared community is taken by an account that may still own one more), [0036](0036-reserved-community-names.md) (the accounts of its list have no limit)

## Context

Every account may create communities, and the name of a shared community is unique on the instance (ADR 0033). Without a limit, one account could own any number of shared communities and take any number of names. An owner of many communities also has many sets of members' data to care for (the data processing agreement of each one).

## Decision

1. One account owns at most `COMMUNITY_MAX_OWNED` shared communities (private or public): 10 by default, an instance setting. Only an explicit `0` means no limit: an absent, empty or wrong value gives the default, so a typing mistake never removes the limit.
2. Personal communities do not count: they hold no data of other people and take no unique name. Their rate is the limit of requests of the API ([ADR 0073](0073-every-api-route-has-a-limit-of-requests.md)).
3. The count reads the communities that the account owns now. A transfer of a community out frees a place. An account at the limit cannot be asked to own a community (422, "This member cannot own a community at the moment. Choose another new owner": the number is a fact about their account, so the owner does not read it), before the second factor is asked. The yes of the member asks again, with the row of their account locked, as a create locks it, and the member reads the number (422). An open question takes no place.
4. The accounts of `COMMUNITY_RESERVED_NAMES_OWNERS` (the administrators of the instance, with a verified address, ADR 0036) have no limit. No second list: the same accounts already act for the instance.
5. At the limit the create of a shared community answers the validation error of the application (400 on `visibility`): "You own 10 communities, which is the most that one account can own here." The create locks the row of the account, so that two creates at the same moment count one after the other.
6. The create dialog shows the same words before the person types (the prop `sharedCommunityLimit` of the dashboard), and adds "You can still create a personal community." Its button stays off for a shared community.

## Consequences

1. `App\Support\OwnedCommunities` holds the count and the words; `CreateCommunity` and `TransferCommunityOwnership` call it.
2. `COMMUNITY_MAX_OWNED` is in `.env.example`, `.env.production.example` and `SELF_HOSTING.md`.
3. An instance that lowers the value keeps the communities that exist: an account above the new limit creates no new shared community until it is under it.

## Alternatives considered

1. A limit that counts personal communities too: a person who keeps notes for each project would hit it, and a personal community takes no name.
2. A new list of accounts without a limit: a second list of the same administrators to keep in step.
3. A limit of creates per day only: an account could still collect names over time.
