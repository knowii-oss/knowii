# 0090. Plans are configuration and open tools for the managers

- Status: Accepted. Built in part (#1910): the file, the plan of a community, the plan by hand with its commands and its routes, the page "Plan", the answers of `Features`, the gate with the programs (slice P2a-1), the numbers of the spaces and of the storage with the list of `plans:check` (slice P2b-1), the live rooms (slice P2a-2), a private community, a new one, and the door of an open one (slice P2a-3), the numbers of the members and of the team (slice P2b-2), and the messages about the members (slice P2b-3): an instance that people use can have its first file. The end of a plan (#1911) is not built
- Date: 2026-12-27
- Issue: #1910, #1911
- Design: [Access, plans and sales](../design/access-plans-sales/design.md), sections 5.2 to 5.6

## Context

An operator can offer plans to the communities of an instance: a free one and paid ones, with features and limits. Another operator wants none. A community that stops paying has members, who did nothing, and some of them pay the community. [ADR 0055](0055-instance-values-come-from-configuration.md) keeps the values of one instance out of the code.

## Decision

1. The plans are a JSON file of the instance (`PLANS_FILE`): the features, the limits, whether a community can be private, the prices, the packs, and the exemptions with a reason and an optional end. The plans go from small to large, and each one has at least what the one before it has. No file means no plans: every community has everything that is on.
2. The code names no plan and no community. It asks for a feature or a limit: `Features::allows`, `Features::limit`, `Features::canBePrivate`. A mistake in the file stops the start.
3. **A plan opens tools for the managers. It never decides who reads.** No rule of reading asks about a plan.
4. The check is in the action, after the role, in the transaction that writes. **One class refuses, `App\Support\PlanGate`**: it is the lock of the transaction, and it reads the community again under this lock. `Features` answers and never refuses. A refusal is a 403 with a reason: `plan_required` or `limit_reached` for the people who read the plan, the owner and the admins, with its name. Everybody else who can do the act gets `not_available`, or `limit_reached` alone, and no word about a plan. A full storage keeps its 409 with `storage_full` ([ADR 0089](0089-the-storage-of-a-community-is-the-sum-of-its-stored-files.md)).
5. A community has a plan by an exemption of the file, by hand (`community_plan_grants`, with a reason; `all` is an exemption by hand) or by a purchase (`plan_purchases`). The largest one counts. One writer, `CommunityPlan::settle`, stores the result in three columns: `plan_key`, what the reasons give now; `kept_plan_key`, what the community had before a loss; and `plan_lost_on`, the day of the loss. The last two are written only when the community falls to a plan without a feature, or without the rule `private`, that it had.
6. The whole end of a plan is computed from this date and two settings (14 and 60 days). First only reminders, and the kept plan works. Then nobody new joins a private community, the sales stop, and the managers make nothing that needs the plan. Then the subscriptions of the members end, each on its paid date.
7. The platform never opens a private community, deletes nothing, and demotes nobody. With a first plan without the rule `private`, a new shared community is public and open, and the request has to say so: the platform opens nothing in silence. A community that is private, or by invitation, stays so on every plan. A smaller plan with too much in it is possible: what is new waits. Every plan has every kind of space.
8. A plan has a price for a month and for a year, and the platform takes no share of a sale.
9. `plans:settle` refuses a file without a plan that communities have, and changes nothing then. The image runs it after the migrations, so there the start stops. A feature that the operator takes out of a plan is gone at once for its communities, because their key does not change. `plans:check` says so before, and it names the communities for which a file closes something, by their short name and their cuid. The health check names no community, and this list never names a personal one. A community from before the plans keeps everything that it had when it gets its first plan, one time. Later, what it uses gives it nothing: it keeps what exists, and makes nothing new of it.
10. The owner and the admins of a community read its plan on the page "Plan" and with the API. For a moderator, a member and an outsider, this page and this address do not exist (404), because no word about a plan is for them. The routes of the administrators of the instance are under `/api/v1/instance/`. They check the person before the ability of the token, and everybody else gets the 404 of an address that does not exist.
11. The owner and the admins are told when a community has 80 % of the members of its plan, with a place left, and when it is full. Each message comes one time for one number: a row of `member_alerts`, written under the lock of the join, says that they know. People who leave and come change nothing. Another number, or a plan without one in between, is a new start. A manager who comes after the message gets none, and reads the numbers on the page "Plan". A person who finds no place writes the message too, because a plan can get a smaller number; the refusal stays the same. In the notifications, "full" takes the place of a "nearly full" that the person did not read. The email has a group of its own, `member_places`, with the rules of [ADR 0084](0084-the-rules-of-the-notification-email.md): it is not account mail, because nothing stops for the people who are in. Its switch and its key in the API exist for the owner and the admins of a shared community on an instance with plans, and for nobody else. One line has one email: a second one goes only when the first one had nothing to say at its moment, because a person left, and the message is true again. An email that a pause moved goes at the end that the pause had then, also when the person ends the pause before.

## Consequences

1. The operator changes a price or a limit without a release, by a deployment of the file.
2. A line that is taken out by mistake starts 14 days of reminders, and nothing else.
3. What a member reads, writes and finishes does not depend on the payment of the community.
4. A test walks each day of the end with a clock, and compares what every member can read before and after.

## Alternatives considered

1. Plans in the database with an administration screen: no such screen exists, and the file can move into one later behind the same class.
2. A plan as an access group of the community: it would mix two relations, and a payment of the community could change who reads.
3. A stored state for each step of the end, moved by a job: a job that did not run would leave a community in the wrong step. A date cannot.
4. A share of each sale: decided against by the owner.
5. The messages about the members again when people left and came back, as the ones about the storage after 70 %: people come and go every week, and the managers would read the same words each time.
6. A nightly rule that gives everything to a community on the first plan that uses more than this plan has. One copy of an old event with its live room would open every feature, without a limit.
7. The answer `plan_required` for everybody who can do the act: a moderator would read that there is a plan, and which one is missing.
