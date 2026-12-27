# 0091. A community sells through an offer, and the provider is read

- Status: Accepted. Not built yet
- Date: 2026-12-27
- Issue: #869, #613, #1900, #1901, #335, #1912
- Design: [Access, plans and sales](../design/access-plans-sales/design.md), section 6
- Amends: [0082](0082-a-space-for-access-groups-can-show-locked.md) (point 8 and alternative 8: an offer with a price can be a way in, beside the links), [0085](0085-a-program-points-at-its-steps-and-opens-nothing.md) (its door can be "people who buy it", which is a door for groups) and [0025](0025-access-groups.md) (consequence 1: how a purchase gives a group)

## Context

Until now the platform does not sell: a way in is a link. The owner decided on 2026-12-27 that a community can sell access with its own account at a payment provider, and that the platform takes no share. A provider sends messages about a payment. They can come late, twice, in another order, or never. A person who paid expects access at once, and a person who cancels keeps what they paid for.

## Decision

1. An **offer** gives one or more access groups for a price: once, each month or each year. It is the only thing that is sold. A price never changes; a new one is a new row.
2. A **purchase** belongs to an account and gives reasons for access ([ADR 0088](0088-each-access-keeps-its-reasons-and-one-row-says-who-is-in-a-group.md)). It opens something only while the account is a member of the community. It keeps the price, the groups and the words that the buyer saw.
3. **The provider is read, never believed.** A message only causes a reading with the keys of that community. The state of a purchase is a pure function of the reading, of what the person asked, and of the time. A failed reading changes nothing, and a reading that started before the last one that counted is dropped. A nightly reading compares every purchase for which money can still move.
4. The reason of a subscription holds its end from the start: the paid date plus 14 days, moved by each renewal, or the paid date alone after a cancel. The 14 days are given once in 12 months for a person and an offer. So no message is needed for an access to end.
5. The amount and the currency of the reading must be the ones of the purchase before the access opens.
6. A contract (`PaymentProvider`) stands between the domain and the providers. An offer, a purchase and an access name no provider. A provider says what it can do, and what it cannot is done by our data or said on the screen.
7. The payment is made on the page of the provider. No form and no script of a provider is in the application.
8. A community connects its own account. The keys are encrypted, shown to nobody, and in no log and no export. Another account is a new connection, and the old one stays for its purchases. One connection of a community sells at a time.
9. A buyer cancels in two presses, and withdraws within 14 days with the whole amount back, without a manager.
10. Nothing that a provider still charges for loses its row: an account, a community, a connection and a feature end after the subscriptions. A purchase that ended here is ended at the provider too, and a payment that arrives after it goes back.
11. A sale of a community and a purchase of a plan use the same code for the states, and two tables. They are two sellers.
12. `payments` keeps each payment and refund for 10 years, without the identity of the buyer.
13. A program still opens nothing and has no price. "Paid" on a program sets its door, its group and an offer in one request. The people who started it while it was free get a group of this program only.
14. A group is not deleted while an offer on sale or a purchase that gives access uses it. A purchase that made the membership ends it with a full refund, when the community is not open.

## Consequences

1. The order and the repeats of messages have no effect. One test plays each story in every order.
2. The access after a payment waits for one reading, some seconds at most.
3. A provider without a paid date, or without a way to take a cancel back, works with the same states.
4. A community is the seller. It says who it is before its first sale, and the page of each offer shows it.
5. The application gets its first encrypted columns, so a change of `APP_KEY` has to keep the previous key.

## Alternatives considered

1. The state from the messages themselves: each order and each missing message is a case of its own.
2. Laravel Cashier: it knows one key for an application, and a subscription of an account to that application.
3. The platform as the seller, or as a marketplace with a share: the platform would hold the money and answer for the sales of others.
4. A price on a space, a program or a course: three places that sell, and three ways to open a space. The group is there already.
5. A payment form in the page: a second set of hosts in the Content Security Policy, for a small gain.
