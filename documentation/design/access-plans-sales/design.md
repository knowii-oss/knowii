# Access, plans and sales design for the Knowii Platform (2026-12-27)

Status: Approved (2026-12-27). Built: slice F1, the switches of an instance (#1908), with the programs as the first feature, slices G1 and G2, the reasons for access and their dates (#1452), slice N1, one meaning of "offer" (#1915), slice T1, the storage of a community with the limit of the instance (#1909), slice P1, the plans with their commands, their routes and the page "Plan" (#1910), slice P2a-1, the gate of the plans with the programs, slice P2b-1, the spaces and the list of `plans:check`, slice P2a-2, the live rooms, slice P2a-3, a private community, a new one, and the door of an open one, slice P2b-2, the members and the team, and slice P2b-3, the messages about the members (#1910): each limit of a plan holds, and an instance that people use can have its first file of plans (`SELF_HOSTING.md`, "The way to your first file"). The numbers and the prices of section 12 are decided (2026-12-28). Tracking issues: #1903 (switches and plans) and #1899 (sales), with #1908, #1452, #1909, #1910, #1911, #869, #613, #1900, #1901, #335, #1907 and #1912. Order of the work: #1913. Decision records: [ADR 0087](../../adr/0087-one-class-answers-which-features-an-instance-has.md) (switches), [ADR 0088](../../adr/0088-each-access-keeps-its-reasons-and-one-row-says-who-is-in-a-group.md) (reasons), [ADR 0089](../../adr/0089-the-storage-of-a-community-is-the-sum-of-its-stored-files.md) (storage), [ADR 0090](../../adr/0090-plans-are-configuration-and-open-tools-for-the-managers.md) (plans) and [ADR 0091](../../adr/0091-a-community-sells-through-an-offer-and-the-provider-is-read.md) (sales).

An instance chooses which features exist. A community can pay the instance for a plan. A member can pay a community for an offer. This design says how the three fit together, and what a person keeps when one of them ends.

The answers of the owner are in the lists "Decided" of #1899 and #1903. They are respected here and not repeated. Every other choice is made here, with its reason where a second way exists. Every text between quotes is a word of the screen.

## 1. How everything fits together

**A payment gives a reason for access. A reason puts a person in a group. A group opens spaces. A plan opens tools for the managers. No other part gives access.**

```mermaid
flowchart LR
    subgraph instance ["The instance: configuration"]
        SW["Switch: does it exist here?"]
        PL["Plan: features, limits, rules"]
        EX["Exemption"]
    end
    subgraph tools ["The managers"]
        TO["Tools: programs, offers, private community"]
    end
    subgraph access ["The members"]
        RE["Reasons: by hand, invitation, invite link, new member, entitlement, purchase, cohort"]
        GR["Access group"]
        SP["Spaces"]
    end
    SW --> PL
    SW -- without plans --> TO
    PL --> TO
    EX --> TO
    CO["Community"] -- pays the instance --> PL
    ME["Member"] -- pays the community --> PU["Purchase of an offer"]
    TO -. makes .-> OF["Offer"]
    OF --> PU
    PU --> RE
    RE --> GR
    GR --> SP
```

Two relations, and they never mix:

|                    | A plan                                      | An offer                                     |
| ------------------ | ------------------------------------------- | -------------------------------------------- |
| Who pays           | A community, through its owner              | A person                                     |
| Who is the seller  | The operator of the instance                | The community                                |
| Where the money is | The account of the operator at its provider | The account of the community at its provider |
| What it gives      | Tools and limits for the managers           | Reasons for access                           |
| What it never does | Decide who reads                            | Change a plan                                |
| Where it is stored | `plan_purchases`, and the configuration     | `offers`, `purchases`, `payment_connections` |
| Where it is shown  | "Plan", in the settings. Only the managers  | The offer, "Your purchases" and "Sales"      |

Five questions, and one place that answers each:

| Question                                       | The one place                               | Who asks                                       |
| ---------------------------------------------- | ------------------------------------------- | ---------------------------------------------- |
| Does this feature exist here?                  | `Features::exists`                          | Routes, menus, jobs, commands, mails           |
| Can this community make it, up to which limit? | `Features::allows`, `limit`, `canBePrivate` | The actions that write                         |
| Which person of the community manages it?      | The policies of today                       | The same actions, before the question above    |
| What can this person read?                     | `SpacePolicy::view`, `PagePolicy::view`     | Every read. **This design does not change it** |
| Why is this person in the group, until when?   | `AccessGroupMemberships`                    | Everything that gives or ends an access        |

**The words**

| Word      | Meaning                                                                                                                                                                       |
| --------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Reason    | Why a person is in an access group: "by an invitation", "bought: Writing club". A person can have several                                                                     |
| Grant     | The row that stores one reason, with its start and its end (`access_group_grants`). A word of the code only                                                                   |
| Group     | An access group, as today ([ADR 0025](../../adr/0025-access-groups.md)). It opens spaces and space groups, and nothing else                                                   |
| Offer     | What a community sells: a name, one to three prices, and the groups that it gives                                                                                             |
| Purchase  | One person bought one offer, once. It has a state and a paid date                                                                                                             |
| Charging  | A purchase for which money can still move: a subscription that is not ended, an open payment page, a payment on its way, an open dispute, a payment in its 14 days            |
| Holding   | A purchase that gives access, or that would give it without an open dispute: its state is `active`, `late`, `cancelled` or `contested`. A single payment holds without an end |
| Way in    | What a closed door shows: an offer, or a link of the managers to any address                                                                                                  |
| Plan      | What a community can use on an instance: features, limits and rules. Written in the configuration                                                                             |
| Pack      | More of one limit, bought on top of a plan: spaces or storage                                                                                                                 |
| Switch    | The choice of an instance that a feature does not exist                                                                                                                       |
| Exemption | A community that has everything that the instance has, without a plan and without a payment. Written in the configuration                                                     |

An example. Ana buys "Writing club" for EUR 12 each month. The provider says that she paid. Her purchase gives the group "Club" a reason that ends 14 days after the paid month, unless she pays again. The group opens three spaces. A year before, an admin also gave her this group by hand. She cancels: the purchase ends on its paid date, and she stays in the group, because the other reason is still there. The page says so.

## 2. Facts about `main` at `ff9dc5cd`

1. `SpacePolicy::view` (`app/Policies/SpacePolicy.php:30`) and its form in SQL, `SpaceReaders`, read one row of `access_group_members` for a person and a group. The owner and the admins read every space without a group. `PagePolicy::view` adds the free preview ([ADR 0086](../../adr/0086-a-page-can-be-a-free-preview-by-its-own-reading-rule.md)).
2. `App\Support\AccessGroupMemberships` writes that row. One more place deletes it: `Community::removeUser`. The row holds two flags: `manual` and `by_rule`. An invitation, an invite link and the mark "new members" all end as `manual` (`JoinGrants.php:43`), so their reason is lost. There is no date.
3. `Community::removeUser` (`app/Models/Community.php:446`) takes the groups, the progress, the marks and the answers of a person who leaves. The owner has no row in `community_members`.
4. A page never moves to another space (programs design, fact 4).
5. `uploads.size_bytes` is the original image, without its smaller versions. `course_materials.size_bytes` is the file. The images of a captured article have no stored size. A cover of a captured page (`resources`) is shared by communities.
6. `CreateSpace` and `CreateProgram` count against a constant. `JoinCommunity` locks the community `FOR UPDATE`; an accepted invitation and an invite link lock it `FOR KEY SHARE`.
7. A shared community is `public` or `private`, and joined by `invitation` (the default) or `open`. There is no list of communities.
8. `docker/production/entrypoint.sh` caches the configuration and the routes at the start. An error in a configuration file stops the start.
9. `OidcEntitlements` is the pattern of an optional feature: one class says if it is on, and everything asks it.
10. The accounts of `COMMUNITY_RESERVED_NAMES_OWNERS` with a verified address are the administrators of the instance ([ADR 0036](../../adr/0036-reserved-community-names.md)).

## 3. The switches of an instance (#1908)

### 3.1 The list and the one answer

`App\Enums\KnowiiFeature` is the list. Everything is on by default. The configuration names what is off:

```
FEATURES_OFF=programs,payments
```

| Name             | What it holds                                                       | A plan can hold it | Built by |
| ---------------- | ------------------------------------------------------------------- | ------------------ | -------- |
| `programs`       | Programs, their catalog, "Your programs"                            | yes                | #1908    |
| `cohorts`        | Cohorts of a program. Needs `programs`                              | yes                | #1835    |
| `payments`       | Offers, purchases, connections, sales, affiliates                   | yes                | #869     |
| `plans`          | The plans of the instance. Without a file of plans, there are none  | no                 | #1910    |
| `community_list` | The list of the communities that everybody can join                 | no                 | #1910    |
| `rooms`          | Live rooms                                                          | yes                | #1412    |
| `recordings`     | Recordings of the rooms, and stored films of events. Needs no rooms | yes                | #1412    |
| `custom_domain`  | An own domain for a community                                       | yes                | later    |
| `branding`       | An own logo and own colors for a community                          | yes                | later    |

1. `App\Support\Features::exists(KnowiiFeature)` is the one answer. A feature that needs another one is off with it.
2. An unknown name stops the start of the instance with a text that names it. A typing mistake never leaves a feature on in silence.
3. The names are all there from the first slice, so an operator can switch off a part before it is built.
4. **The switches are changed in the configuration of the deployment only.** The API reads them and does not write them. Reason: the routes, the mails and the jobs of a running instance have to agree, and a start makes them agree. There is also no screen of the instance today.
5. Events are not in the list. They are a type of a space, so "off" would touch spaces that hold content. It can come later as one more name.

### 3.2 What "off" does

| Place                       | A feature that is off                                                                                                                                                                   |
| --------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Pages and API routes        | 404, as an address that does not exist. The routes stay registered, and the middleware `feature:<name>` answers before anything else                                                    |
| Menus, settings, cards      | No entry and no empty place. The pages get one shared list, `features`, with the names that are on                                                                                      |
| Jobs and commands           | They ask at the start of the run and end. The tasks that end an access, end a payment or delete old data always run                                                                     |
| Notifications and emails    | None is written. The kind is not in the settings. A line of before is not shown                                                                                                         |
| Live channels, search       | Refused; not in the results                                                                                                                                                             |
| Tokens and moderator rights | The ability and the right are not offered. A token that has the ability keeps it and gets the 404. Its page shows the ability as "Off on this instance", and the owner can take it away |
| Legal texts                 | A block `{{#feature payments}} ... {{/feature}}` shows with the feature, and while the instance still holds personal data of it (8.3)                                                   |
| Exports                     | **The data is always in them**, of a person and of a community                                                                                                                          |
| The API document            | It describes the product. A route of a feature says "404 when the instance has this feature off"                                                                                        |
| What people read            | Nothing changes. The lessons of a program stay in their spaces                                                                                                                          |

The data stays. When the feature is on again, everything is as before. The two permissions of the administrators of the instance (`instance:read`, `instance:write`) show "Your account cannot use this now".

`App\Support\FeatureParts` lists, for each feature, its route names, jobs, commands, notification kinds, mail kinds, abilities and rights. The menus and the settings read it. The test of rule 4 walks it, and a second test fails when a route, a job or a command that belongs to a feature is not in it.

### 3.3 Payments: "no new sales", then "off"

One setting says who sells (#1903, decided 8):

| `SALES_BY`  | Who can sell                                                                                   |
| ----------- | ---------------------------------------------------------------------------------------------- |
| `nobody`    | Nobody. **This is "no new sales"**: the purchases of before go on                              |
| `listed`    | The communities whose cuid is in `SALES_COMMUNITIES`. With plans: when their plan has payments |
| `everybody` | Every community. With plans: every community whose plan has payments                           |

Without a value, an instance without plans has `everybody`, and an instance with a file of plans has `nobody`. So an operator who offers plans says on purpose who sells.

There is no second setting for the middle state: "nobody sells" is the same thing.

When `payments` is in `FEATURES_OFF` and a purchase is still charging, the platform does not obey yet. `Features::exists` stays true, nobody can sell, and the health check says "Payments are not off: 12 purchases are not done in 2 communities". A single payment after its 14 days is holding and not charging: its access is a grant, and a grant needs no feature. `php artisan payments:wind-down` sets every subscription to end on its paid date and names each one that the provider refused. The same rule holds for `plans` and the purchases of plans.

`SELF_HOSTING.md` gets the section "Before you close an instance": end the subscriptions first, because a provider goes on charging when a server stops.

## 4. The reasons for access, with their end (#1452)

### 4.1 One row for each reason, one row for each person and group

`access_group_members` stays: one row for each person and group. It loses its two flags and gains nothing. Everything that reads access keeps reading this row, and only this row: the policies, `SpaceReaders`, the counts, the notifications, the live connections.

`access_group_grants` is new: one row for each reason.

| Column                            | Rule                                                                                                                  |
| --------------------------------- | --------------------------------------------------------------------------------------------------------------------- |
| `cuid`                            | Unique: a manager changes one reason                                                                                  |
| `community_id`, `access_group_id` | Not null. Together to `access_groups (id, community_id)`, cascade                                                     |
| `user_id`                         | Not null, to `users`, cascade                                                                                         |
| `kind`                            | `manual`, `invitation`, `invite_link`, `new_member` or `rule` (check). `purchase` and `cohort` come with their tables |
| `granted_by_id`                   | Null, to `users`, null on delete: the manager who gave it, for `manual` and `invitation`                              |
| `invite_link_id`                  | Null, to `invite_links`, null on delete. Only for the kind `invite_link` (check)                                      |
| `starts_at`                       | Not null, now by default. It can be in the future                                                                     |
| `ends_at`                         | Null: no end. Later than `starts_at` (check)                                                                          |
| `changed_by_id`                   | Null, to `users`, null on delete: the last person who changed a date or the note                                      |
| `note`                            | Null, 120 characters, plain text: "Guest until June". The managers and the person read it                             |
| `ended_at`                        | Null while the reason holds. Written once: a reason that ended never comes back, a new row does                       |
| `ended_by_id`                     | Null, to `users`, null on delete: the manager who took it away                                                        |
| `reminded_at`                     | Null: the reminder of the end was not sent. A change of `ends_at` clears it                                           |

Unique `(access_group_id, user_id, kind)` where `ended_at` is null and `kind` is one of `manual`, `invitation`, `invite_link`, `new_member` and `rule`. So a second invitation with the same group changes the end of the first reason when it gives more, and makes no second row. The kind `purchase` gets its own index later: `(purchase_id, access_group_id)`, because one person can have two purchases that give one group.

**A grant is active when `ended_at` is null, `starts_at` has passed and `ends_at` has not.** A person has the row in `access_group_members` exactly while one of their grants for the group is active.

`AccessGroupMemberships` stays the one writer, now of both tables. Each change is one transaction:

1. Take the locks in one order: the community, then the invitation, the link, the space, the case or the purchase, then the row of the member, then the groups in the order of their `id`. The rule "Data" 11 gets the purchase and the member in this place.
2. Insert the row of `access_group_members`, or lock the one that exists. This makes two changes for one person and group wait for each other, also when no row was there.
3. End the grants of this person and group whose end passed, then write the grant. So the unique index never waits for the task of the minute.
4. Delete the row when no grant is active.

A change that adds or removes the row sends what it sends today: `AccessGroupsChanged`, `SpaceTreeChanged` and, for a loss, the end of the live connections ([ADR 0075](../../adr/0075-live-connections-end-with-the-access.md)). A change that keeps the row sends nothing: the person sees no difference.

`access:settle` runs each minute. It ends the grants whose end passed and adds the rows of the grants that start. So an access ends at most about a minute after its time. It uses the writer above, and a run that comes late or twice gives the same result. The health check names a scheduler that did not run for 5 minutes. A nightly run compares all rows with all grants, repairs a difference and logs it as an error.

Refused: dates on the row that everybody reads. Each reader, in PHP and in SQL, would then have to compare a date, and one forgotten place would answer another thing.

### 4.2 What each way in writes

| The way in                                       | The reason (kind)                                        | Its end                                                                                                                          |
| ------------------------------------------------ | -------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| A manager adds the person, or an API client does | `manual`, with the manager                               | None, or a date                                                                                                                  |
| An invitation with groups                        | `invitation`, with its sender                            | None, or a number of days from the day the invitation is accepted (`access_days` on the invitation). A member can accept one too |
| A file of people, or the import of an audience   | `invitation`, with the person who confirmed the import   | None. A file has no length in the first version                                                                                  |
| An invite link with groups                       | `invite_link`, with the link                             | None, or a number of days from the join (`access_days` on the link)                                                              |
| The mark "Every new member gets this group"      | `new_member`                                             | None                                                                                                                             |
| An approval by a manager (#838, not built)       | `new_member`; `manual` for a group that the manager adds | As above                                                                                                                         |
| An entitlement of an external account            | `rule`                                                   | None: it ends when the entitlement does ([ADR 0047](../../adr/0047-entitlement-rules-feed-access-groups.md))                     |
| A purchase (#869)                                | `purchase`, with the purchase                            | The paid date plus the days of a late payment, or none for a single payment (6.4)                                                |
| A cohort (#1835)                                 | `cohort`, with the cohort                                | None, or the end date of the cohort                                                                                              |
| The owner, an admin                              | No reason: they read everything                          | With the role. A reason that they had stays, and counts again when the role goes                                                 |

1. **"Remove from the group" ends the reasons that people of the community gave**: `manual`, `invitation`, `invite_link` and `new_member`. A `rule`, a `purchase` and a `cohort` stay, because each has its own end. The answer names what stays: the owner and the admins read "Ana stays in Club: she bought Writing club." A moderator reads "Ana stays in Club by another way. Ask an admin."
2. **One length for one person and one group.** A person who had a group for a number of days by an invitation or a link does not get it again that way. The join works, and the page says "You had Club until 3 March." A manager can always give it again by hand.
3. A length is 1 to 365 days. A date by hand is at most 10 years away.
4. A group that a rule feeds is not on a link and has no mark, as today. A group that an offer sells has no mark either: the setting refuses it, and an offer that starts to sell a marked group asks first. A link can give a sold group, after a warning: "People get for free what Writing club sells." This is how a community lets people try for 14 days.
5. A moderator with "manage members" gives groups as today, with a date when they want one. The row keeps who gave it and who changed it last.
6. A person who leaves or is removed loses every grant. The rows go, except the ones of point 2: they end, and stay for the retention period.

### 4.3 The states, for the person

The states are computed from the grants, for the last reason that holds.

| State  | When                                                                       | What the person reads                                                                                                             |
| ------ | -------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------- |
| Starts | Only grants that start later                                               | "Club opens for you on 14 January, 18:00."                                                                                        |
| Active | One active grant without an end, or a purchase that renews and is not late | Nothing for a grant without an end: the spaces are open. For a purchase: "You have Club with Writing club. It renews on 3 April." |
| Ends   | Active, and every active grant has an end that is an end for the person    | "You have Club until 28 January." The latest end counts. A late purchase counts with its date                                     |
| Paused | Only a purchase whose payment is contested (6.4)                           | "Club is paused, because the payment of 3 January is contested. What you did here stays."                                         |
| Ended  | No active grant, and one that ended in the last 30 days                    | "Your access to Club ended on 28 January. What you wrote and what you did stays." With the way in of the space                    |

Each kind says if its date is an end for the person. For a purchase that renews and is not late, it is not: the date only moves (6.4). G2 builds the states with this question, so O2 adds one answer and no state.

The line stands on the page "About" of the community, in the block "Your access", and on the lock page of a space that the group opened. The person sees their own reasons in words: "By an invitation of Ben", "From your account at Example account", "You bought Writing club".

An entitlement that goes away and comes back is one grant that ended and a new one. The progress of a course does not depend on a group, so nothing is lost between the two.

### 4.4 The reminder and the end

1. A reminder goes 7 days before the end: a notification and an email ("Your access to Club ends on 28 January"). An access of less than 14 days gets it 2 days before, one of less than 3 days gets none. None goes when another reason keeps the person in the group, and none for a purchase, which has its own messages (6.8).
2. At the end: one notification, no email. The row goes, the live connections end, and the notifications of the spaces that closed go, as today.
3. What the person wrote stays. The progress stays, because they are still a member.

Settled with slice G2:

1. The reminder and the line of the end are of level 1 ("Needs you"). The reminder goes at 08:00 in the time zone of the person. Its email has no group and no switch of its own: the pause, the quiet hours and the stop of a community count.
2. The reminder waits 10 minutes after a change of the end, so a mistake that is repaired sends nothing. It goes away when the end moves, and the new end has its own one. A scheduler that stopped for some days sends no reminder for an end that passed.
3. No reminder and no line of the end goes to the owner and the admins: they read every space. A removal by hand sends no line.
4. The state "Paused" and the purchases come with O2.
5. The start of a reason and the end of one single reason are in the API only. The screens show a start, and change the end of one reason.

### 4.5 Who sees the reasons

| Reader                                       | What they see                                                                                               |
| -------------------------------------------- | ----------------------------------------------------------------------------------------------------------- |
| The person                                   | All their own reasons, with their dates                                                                     |
| The owner and the admins                     | Every reason of every member, with who gave it, the dates, and the ones that ended in the retention period  |
| A moderator who sees the access groups today | The same, but a `purchase` and a `rule` say "By another way" only: who pays is for the owner and the admins |
| Another member                               | Nothing                                                                                                     |

Three details, settled with slice G1. The name of an invite link is for the owner and the admins only, as its page is: a moderator and the person read "By an invite link". The person reads who invited them, and no name of a manager who added them by hand. The person sees their own reasons on the About page of the community.

The member list of a group gets a filter "Ends in the next 30 days", with the person, the reason and the date. It leaves out the purchases that renew. It is the report of #1452, and it answers its wish for a reminder to the managers too: a list that they open, no message.

### 4.6 The migration

One migration makes `access_group_grants`, writes one `manual` row for each `manual` flag and one `rule` row for each `by_rule` flag, and drops the two columns. A grant starts on the day of the old row (`created_at`). It has no giver, and the screen says "Given before the reasons were kept", because `manual` holds the invitations, the links and the new members of before too. Where `invite_link_uses` names a link that still gives the group, the kind is `invite_link`. No access changes. `access_groups` has its unique `(id, community_id)` already. No reader of access changes in this migration or in a later one: 11.2 shows it.

The same slice moves the delete of `Community::removeUser` into `AccessGroupMemberships`, and changes what reads the two flags: `SyncEntitlementRules`, `RemoveAccessGroupMember`, `AccessGroup`, `HasCommunities`, `ExportUser`, `AccessGroupApiController`, `AccessGroupMembershipResource`, `AccessGroupsManager.tsx` and `access-group.schema.ts`. None of them decides who reads.

## 5. Storage, limits and plans

### 5.1 Storage: what is counted (#1909)

**The storage of a community is the sum of the sizes of its stored files. It is computed from the rows, never kept as a second number.**

| Counted                                                          | Where the size is                                                  |
| ---------------------------------------------------------------- | ------------------------------------------------------------------ |
| Images of posts, comments, chats, pages, events and lock screens | `uploads.stored_bytes`, new: the original and its smaller versions |
| Files of courses                                                 | `course_materials.size_bytes`, as today                            |
| Images of captured articles                                      | `community_resources.captured_images_bytes`, new                   |
| Recordings, later                                                | A column of their own table                                        |

Not counted: text of any kind, the picture of an account, the cover and the icon of a web page (one file for all communities), and the export files, which go after some days.

Reason for the sum: a space that is deleted takes its rows by a cascade of the database, which no code sees. A counter would need a correction at each such place, for ever. The sum is right after every delete, import and restore. Each table has an index on `community_id` that holds the size, so the sum reads the index only. Refused: a counter in the row of the community. If a measure shows a sum above 50 ms, a counter can come later behind the same method, `StorageUse::of`.

1. **When it is checked.** `StorageUse::reserve` has two steps. Before the work, a quick check refuses a community that is full. Then the file is stored, and one transaction locks the community (`FOR NO KEY UPDATE`), sums, and writes the row or refuses. A refused file is deleted at once. Two files at the same moment come one after the other in this transaction. It reads the limit under the lock too, because a plan can end while a file waits.
2. **A capture never fails for storage.** At the limit, the text of the article is kept and each image becomes its alternative text, as for an image that cannot be read.
3. **A personal community** has no plan. Its limit is for the account: the sum of all personal communities of one owner, under a lock on the row of the account.
4. **The setting before plans**: `COMMUNITY_STORAGE_GB` and `PERSONAL_STORAGE_GB`. Empty means no limit, which is the default for a self-hosted instance. A plan replaces the first one.
5. **The files that exist** get their full size by a command that runs once after the update (`uploads:measure`). Until then, an image counts with its original size.
6. **A nightly task** compares the rows with the files: a row without a file and a file without a row are logged with their number. It changes nothing by itself.
7. **The messages.** The owner and the admins get one notification and one email at 80 % and one at 100 %. The next one of the same kind goes only after the use was under 70 %.

**What a full community can still do**: everything except a new file. People write, comment, chat, answer events, learn, join, export and delete. A member reads "This community has no room for this image. Your text can go without the image." A manager reads "4.0 of 4.0 GB used", and the list of the largest files with their place.

### 5.2 The four limits

| Limit     | What counts                                      | Where it is asked                                                                                          | At the limit                                                                                                         |
| --------- | ------------------------------------------------ | ---------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------- |
| `members` | The owner and the members                        | The three joins of today, and the approval of #838                                                         | Nobody new joins. The invitation is not used up and keeps its date, and the managers read that the community is full |
| `team`    | The admins and the moderators, without the owner | A change of role, an invitation with a role when it is sent and accepted, a file of invitations with roles | No new admin or moderator. The person joins as a member                                                              |
| `spaces`  | Every space                                      | `CreateSpace`                                                                                              | No new space                                                                                                         |
| `storage` | 5.1                                              | 5.1                                                                                                        | No new file                                                                                                          |

1. `Features::limit(community, limit)` gives the number: the plan plus its packs, or null for no limit. The fixed numbers of `App\Constants` (200 spaces, 50 programs) stay the ceiling and protect the server. A plan never goes above them, and the start refuses a file of plans that does.
2. Each action asks in the transaction that writes, under a lock on the community (`FOR NO KEY UPDATE`). An accepted invitation, an invite link and `CreateSpace`: each of them takes this lock. "Join" takes the full lock (`FOR UPDATE`). The removal of a member takes the one of each action, so a person joins before it, or finds its block.
3. **A payment that is done always gives the access.** The limit on members is asked before the payment opens, not after. So a person who paid gets in, and the community can be one person over. A person with a holding purchase comes back the same way, also into a full community and after day 14 of 5.5.
4. A transfer of the ownership never changes the number of members. The owner can ask any member who can own one more community, and nothing changes before this person says yes (ADR 0035). The question is open for 7 days, so the places of the team are read at the yes. When the new owner had a role, the owner before becomes an admin in this place. When the new owner had none, the owner before becomes an admin if the team has a free place, else a member. Both read the two ways before: the owner before the password, and the new owner before the yes.
5. The person who cannot join reads "Writers Club is full at the moment. You can join when there is a place." No number, and no word about a plan. With an invite link, the sentence goes on: "Ask the person who sent you this link." With an invitation: "Your invitation works until 5 January 2027, 14:20. Open its link again when there is a place, or ask the person who invited you." The page says it in the place of "Join", before a press (`is_full`), and the email of an invitation to a full community says it too. An invitation that waits takes no place and holds none: the first person who joins gets the last place.
6. **The people who can invite read it at the members, at a file of invitations and at the invite links.** The invite links have one sentence without a number. At the other places the owner and the admins read the number, and the way to the plans when a larger one helps: "All 500 places for members are in use. Nobody new can join, and everybody who is in stays. For more, you need a larger plan." A moderator reads "Writers Club is full at the moment: nobody new can join. Ask the owner or an admin." To invite somebody still works. **The owner and the admins are told at 80 %, with a place left, and at 100 %**: one notification and one email for each, one time for one number of the plan: people who leave and come change nothing, and another number is a new start. A person who finds no place writes the message at 100 % too. The email has a switch in the notification settings, "Places for members", which only they have. The team and the spaces have no message: the same people do the act and read it there.
7. **The team has places of its own.** The act that gives a role asks: a change of role from member to admin or moderator, an invitation with a role when it is sent, and a file with roles. An admin who becomes a moderator, or the other way round, never asks. The owner and the admins read "All 3 places for admins and moderators are in use. Everybody keeps the role. For more, you need a larger plan." An invitation with a role waits without a place: **when the team is full on the day of the acceptance, the person joins as a member**, and the page after the join says so without a word about a plan ("You joined as a member, because the team has no free place at the moment. Ask the owner or an admin."). In a file, the first rows with a role take the free places, and the others are refused with the reason `team_full`, at the check and again at "Send". To take a role away always works, and a smaller plan takes no role away.
8. **Two people at the last place come one after the other**, whatever way they take. The action asks last, after each other rule of the join, so a person who could not join anyway does not hear that the community is full. A person who is in never asks, and a smaller plan removes nobody.
9. **Nobody new for 7 days** is not a rule of a plan: the owner and the admins have it on every plan, also on an instance without plans ([ADR 0044](../../adr/0044-public-spaces-for-visitors.md), "Who can join", point 8). A community that is full and has a pause says the pause only. The pause stops "Join" and the invite links, and never an invitation by email. It comes before the question about a place, so a person whom the pause refuses writes no message at 100 %. **A purchase passes a pause**, as an invitation does: the payment opens, and the person gets in (stage 4).

### 5.3 The plans are configuration (#1910)

`PLANS_FILE` is the path of a JSON file, `storage/app/instance/plans.json` by default. No file means no plans: every community has every feature that is on, and no limit but the fixed ones. The file is read when the configuration is cached. A file with a mistake stops the start with a text that names each mistake with its place in the file, and the line for JSON that cannot be read. `php artisan plans:check <file>` says the same before a deployment, and what the communities of a plan would lose. It names the communities for which the file closes something that is open today, by their short name and their cuid: 50 of them, and all with `--all`. Before the first plans, it also says how many communities get each plan. It counts the personal communities that lose their live rooms, and names none. `deploy/plans.example.json` is an example, never a default.

```json
{
  "plans": [
    {
      "key": "free",
      "name": "Free",
      "features": [],
      "private": false,
      "limits": { "members": 500, "team": 3, "spaces": 10, "storage_gb": 2 }
    },
    {
      "key": "standard",
      "name": "Standard",
      "features": ["programs", "cohorts", "payments", "rooms", "recordings", "custom_domain", "branding"],
      "private": true,
      "limits": { "team": 10, "spaces": 30, "storage_gb": 200 },
      "prices": { "currency": "EUR", "month": 5900, "year": 59000 }
    }
  ],
  "packs": [{ "key": "spaces", "name": "10 more spaces", "limit": "spaces", "adds": 10, "month": 1000, "year": 10000 }],
  "exempt": [{ "community": "<cuid>", "reason": "Run by the team of this site", "until": null }]
}
```

1. **The first plan is the one of a community that has nothing else.** The order of the list is the order from small to large. Each plan has at least what the one before it has. The start refuses another order.
2. `private` is the one rule: with `false`, a community is `public` and joined by `open`. When the first plan has `private: false`, the form of a new community offers "Personal" and "Shared" only, and says "Everybody with an account can join a new community here. You choose for each space who can read it." It names no plan, because every account can open this form. A request for a new shared community that does not say `visibility: public` and `join_policy: open` is refused: nothing becomes open in silence. An open community needs a door, so the page without access of a public and open community offers "Join" ([ADR 0044](../../adr/0044-public-spaces-for-visitors.md), "Who can join", point 7).
3. A limit that is not named is no limit. For the storage, `COMMUNITY_STORAGE_GB` then holds, and no plan can have more than this setting. A plan without `prices` cannot be bought: the operator gives it by hand.
4. An exemption is in the file, with a cuid, a reason and an optional last day: the communities of the operator. Or it is given by hand, as `all`, with the same reason, last day, email and history as a plan. It gives everything that the instance has on. It says nothing about what the members of that community pay.
5. No code, test or text names a plan or a community. The code asks for a feature or a limit.
6. **Every plan has every kind of space**: discussion, chat, events, pages, courses, resources and links. A kind of space is not a feature of a plan. `all` is not a key of a plan: it is the key of an exemption.
7. A personal community has no plan of its own. It has the features of the first plan, and its storage is the one of 5.1.

**Which plan a community has.** `App\Support\CommunityPlan::settle` looks at the exemption, the plans given by hand (`community_plan_grants`: community, plan, reason, who, start, end, ended) and the purchase of a plan. The largest one that is active counts, and an exemption is larger than every plan. It stores the result in three columns of the community:

| Column          | Meaning                                                                                                                                         |
| --------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| `plan_key`      | What the active reasons give now: the key of a plan, or `all` for an exemption: everything that a plan of the file can hold. Null without plans |
| `kept_plan_key` | Null, or what the community had before it lost something. It works until day 14 of 5.5, beside `plan_key`                                       |
| `plan_lost_on`  | Null, or day 0 of 5.5. Everything of 5.5 comes from it                                                                                          |

1. **The last two are written only when the community falls to a plan without a feature, or without the rule `private`, that it had.** A smaller paid plan with the same features never writes them. An exemption that ends while the community pays for such a plan does not write them either.
2. They are emptied when `plan_key` has again every feature and the rule `private` of the kept plan.
3. Until day 14, the community has the larger one of the two plans, for its features and its limits. From day 14, it has `plan_key` alone.
4. A refund of a plan writes the day of the refund minus `PLAN_REMINDER_DAYS`: the money is back, so there is nothing to remind of.

It is the same idea as in section 4: reasons on one side, one stored answer on the other, one writer. It runs after each change, at the start of the instance and each night. So a line that somebody takes out of the file by mistake starts the 14 days of reminders, and nothing else. The line put back ends them.

When an instance gets its first plans, each shared community that is private or joined by invitation, or that has a program, an offer or a coming event in a live room, starts with `kept_plan_key = all` and `plan_lost_on = today`: the same slow way as every other one.

**This happens one time for a community, when it gets its first plan.** Later, what a community uses gives it nothing. A community on the first plan can use more than this plan has: the plans were off for a time, or somebody copied an old event with its room. It keeps what exists, and makes nothing new of it. A rule that gives it everything would open each feature, without a limit, to everybody who makes such a copy, and it would say the opposite of "a feature that leaves a plan is gone at once". Before the plans are on again, `plans:check` names the communities that use more than their plan has, and the operator gives them a plan or an exemption by hand. `plans:show <short name>` shows one community at any time.

**The answers of `Features`:**

| Method                       | Gives                                                                                                      |
| ---------------------------- | ---------------------------------------------------------------------------------------------------------- |
| `allows(community, feature)` | The managers can make something new with it                                                                |
| `limit(community, limit)`    | The number, or null                                                                                        |
| `canBePrivate(community)`    | The community can choose private or by invitation                                                          |
| `takesNewMembers(community)` | False only from day 14 of 5.5, for a community that is not open and whose `plan_key` has no rule `private` |

**One class refuses what a plan does not give: `App\Support\PlanGate`.** Only a storage that is full has its own refusal (5.1). An action takes it as the lock of its transaction (`lockForPlan`, or `lockToCount` for a number), after the check of the role, and asks it before it writes something new. The gate reads the community again under the lock, so the row of the request, which can be older than the end of a plan, is never the one that answers. A page asks the same class before a press (`closed`), and shows the notice in the place of the button. `PlanRefusals` has the words. `Features` only answers.

**A room that cannot open says so before the event** (rooms design, 3.1, point 6). The person who can change it reads why. A member reads one sentence, without the reason. No event loses its room, an answer or a reminder.

A refusal by a plan is a 403, never a 404: the thing exists. `metadata.reason` says which one:

| Reason          | Who gets it                                                                                             | What it says                                                                           |
| --------------- | ------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------- |
| `plan_required` | The owner and the admins, who read the page "Plan". With a token: only when it can read the community   | The feature, the smallest plan that has it (null: no plan has it), and the page "Plan" |
| `limit_reached` | The same people. Everybody else gets the reason alone                                                   | The limit, the use, the most, and the smallest plan that helps                         |
| `not_available` | Everybody else, in the place of `plan_required`: a moderator, a host, the owner of a personal community | One sentence without a word about a plan: "Ask the owner or an admin."                 |

A full storage keeps the 409 with `storage_full` that the clients know (5.1). **The name of the plan is in the answer for the owner and the admins only**, and only a person who can do the act gets this answer. The five sentences that a member can meet name no plan: "no room for new files" (5.1), "is full at the moment" and, for a person whose invitation had a role, "the team has no free place at the moment" (5.2), "cannot open at the moment" (a live room) and "takes no new people at the moment" (5.5).

**The gates:**

| Feature or rule | What needs it                                                                                                                                                                           | What never needs it                                                                                                                                                                         |
| --------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `programs`      | Make a program, also from a course; publish it, or publish it again; save it with more steps than before; from day 14 of 5.5, a person who starts one                                   | Read it, go on with it, correct a text, move a step, take one out or put another one in its place, take it back to draft, archive it, delete it                                             |
| `cohorts`       | Make a cohort, open its entry                                                                                                                                                           | The cohort that runs                                                                                                                                                                        |
| `payments`      | A new offer, a new price, a new checkout, a new connection                                                                                                                              | A renewal, a cancel, a refund, a withdrawal, the list of sales                                                                                                                              |
| `rooms`         | Give an event a live room, also a new or a draft one; publish an event in a room, or publish it again before its end; give one that is over a time that is still to come; open its room | Change, copy, cancel or move an event that keeps its place in the calendar of the rooms; take the room away; publish one that is over, for its replay; join a room that is open, and end it |
| `recordings`    | Start a recording                                                                                                                                                                       | Watch a recording that exists                                                                                                                                                               |
| `private`       | Make a shared community that is private or by invitation; change one to private or to "by invitation"                                                                                   | Stay private, or by invitation; open the community (a question says before that there is no way back)                                                                                       |
| Safety          | -                                                                                                                                                                                       | Reports, moderation, privacy, export, the second factor. Never in a plan                                                                                                                    |

**The list of communities** (`/communities`) shows the shared communities that are public and open: the name, the picture, the description, the number of members rounded down, and "Join". Everybody reads it, without an account too. A community on the free plan is always in it. The page asks search engines not to list it at first (section 13, choice 14).

### 5.4 Who does what

| Person                           | Can                                                                                                                                                              |
| -------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| The owner                        | Read "Plan", buy, change and end a plan or a pack                                                                                                                |
| An admin                         | Read "Plan", with the use and the price                                                                                                                          |
| A moderator, a member            | Nothing: the page does not exist for them                                                                                                                        |
| An administrator of the instance | Give a plan by hand with a reason and an end, end it, read the plan of every community, stop the sales of a community with a reason. By a command and by the API |

Each act of an administrator of the instance is in the page "Plan" of that community, with its reason and its date, and the owner gets an email. The managers read "the team of" the site. Only the administrators read who it was.

### 5.5 The end of a plan, day by day

Day 0 is `plan_lost_on`, and the kept plan works until day 14. The reasons: a payment failed, a plan that was cancelled reached its paid date, a plan by hand or an exemption ended. The two numbers are settings: `PLAN_REMINDER_DAYS=14` and `PLAN_RENEWAL_DAYS=60`. The table is for a community that falls to the first plan. When it falls to a plan that has a part of the features, a line holds only for what `plan_key` does not have: with `payments`, the sales and the subscriptions go on, and with the rule `private`, people join.

| Day      | The owner and the admins                                                                                                                                                                                                          | The members and the buyers                                                                                                          |
| -------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------- |
| 0        | An email and a banner: "The payment for Standard failed. Everything works until 14 March. Then the sales stop, and you cannot make new programs or offers." When it is not open, also: "Nobody new can join then." With "Pay now" | Nothing changes                                                                                                                     |
| 7, 13    | The same email, shorter                                                                                                                                                                                                           | Nothing changes                                                                                                                     |
| 14       | An email: what stopped, what goes on, and the ways out. "Open the community to everybody" is one of them only when it is not open and its members fit the first plan                                                              | The sales stop. Each person with a subscription reads one email: "Your subscription goes on until May. We tell you before it ends." |
| 14 to 74 | The managers make nothing that needs the plan. The limits of the first plan hold for what is new                                                                                                                                  | Everybody reads and writes as before. Subscriptions renew. People finish the programs that they started                             |
| 74       | An email: the subscriptions of your members end                                                                                                                                                                                   | Each subscription is set to end on its paid date, and its buyer reads that date in an email. A yearly one can go on for months      |
| After    | The community stays as it is. A private one stays private                                                                                                                                                                         | The access of a subscription ends on its paid date. What was bought with one payment stays open                                     |

1. **The platform never opens a private community.** From day 14, nobody new joins a community that is private or by invitation. When the owner changes it to public and open, people join again, up to the limit of the first plan. The other lines of the table go on: only a plan ends them.
2. **From day 14, nobody new starts a program**, except a person who bought it. The page says "This program takes no new people at the moment." A person who started goes on. This is the reading of "people finish what they started", and it asks nothing of a reading rule: the lessons stay in their spaces, and a door is not an access ([ADR 0085](../../adr/0085-a-program-points-at-its-steps-and-opens-nothing.md)).
3. **To pay again** ends it on any day: everything works at once, and the offers sell again. A subscription that was set to end stays so. Its buyer gets an email: with "Go on with it" when the provider can, and else "The offers are back. You can buy again from 3 May on."
4. **A refund of a plan** in its 14 days starts at day 14 of the table, not at day 0 (5.3).
5. Nothing is deleted at any step, and the export always works.
6. **Until W2 is built, a kept plan has no end**, and `plan_lost_on` can be old on the day that W2 comes. W2 gives each of these communities the 14 days from its first email, not from the old date.

### 5.6 To buy, change and end a plan (#1911)

1. The page shows the plans side by side: what each holds, what this community uses, the price each month and each year, with tax for a private person and without and with tax for a company.
2. The seller is the operator. Its connection is in the environment of the instance, never in a row (`PLANS_STRIPE_KEY`, `PLANS_PAYPAL_CLIENT_ID` and so on). The provider contract is the one of 6.3.
3. `plan_purchases` holds the community, the person who pays, the plan, the number of each pack, the period, and the states and dates of 6.4. One runs at a time for a community. It is a table of its own, so a sale of the instance is never in a list of sales of a community. The days of a late payment of a plan are the 14 days of 5.5, each time, so rule 31 is not for plans. The state `late` is no active reason, so it starts them, and the provider goes on trying. A payment until day 14 goes on with the same purchase. On day 14, the purchase is `ended`, here and at the provider, and to pay again is a new purchase.
4. **A larger plan or more packs** counts at once, and the provider charges the difference for the days that are left. A provider that cannot do this (`changes_the_amount`) offers it "from the next payment".
5. **A smaller plan or fewer packs** counts from the next payment. It is never refused for what is too much. The page lists it before the press: "You have 42 spaces, and Standard has 30. You keep all 42. You can make a new one when you have fewer than 30." The same for the team and the storage. Nobody loses a role.
6. **The owner changes.** The plan belongs to the community, so it stays. The person who pays stays the same until the new owner presses "Pay for this plan myself". Both get an email. The former owner can end their payment at any time, and the 14 days of 5.5 start on its paid date.
7. Invoices and tax are the work of the provider and of the operator. The instance keeps the country, the VAT number and the tax of each payment (6.9) and gives a list as CSV.

## 6. Offers and purchases

### 6.1 What a community needs before it sells (#869)

1. **A seller.** "Who sells": the name, the address, the email, the company number, the VAT number, "I sell as a business" or "as a private person", and the address of the terms. The owner fills it in and confirms it. The buyer sees it before the payment. When the owner of the community changes, the confirmation goes and the new sales wait for the new owner.
2. **A connection** to a provider (6.3).
3. **An offer.**

| Table                                    | What it holds                                                                                                                                                                                                                                                                                                                                                                                                       |
| ---------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `community_sellers`                      | One for a community: the fields above, who confirmed it and when, the day on which the owner stopped the sales for good (`closing_on`), and the stop of an administrator of the instance with its reason                                                                                                                                                                                                            |
| `payment_connections`                    | The community, the provider, the mode (`test` or `live`), the way to connect (`restricted_key`, `app`), the keys (encrypted), the last 4 characters, the account at the provider, a secret for the messages (encrypted), "sells" yes or no, the last message, the last good read                                                                                                                                    |
| `offers`                                 | The community, a name, a text, the state (`draft`, `on_sale`, `stopped`), the order                                                                                                                                                                                                                                                                                                                                 |
| `offer_access_groups`                    | The groups that it gives, of the same community (a key of both columns). An offer on sale gives at least one group or one cohort                                                                                                                                                                                                                                                                                    |
| `offer_cohorts`                          | The cohorts in which it gives a place (slice C1), the same way                                                                                                                                                                                                                                                                                                                                                      |
| `offer_prices`                           | The offer, the period (`once`, `month`, `year`), the amount **with tax** in the smallest unit, the currency, retired or not. One live price for each period, one currency for an offer                                                                                                                                                                                                                              |
| `purchases`                              | The account (null when it is gone), the offer, the price, the connection, the identifiers at the provider, the first and the later amount, the currency, the state, the paid date, the start of the last reading that counted (`read_at`), the day of the last late payment (`late_on`), the last day to withdraw, whether it made the membership (`made_member`), the code, and the words that the buyer saw (6.4) |
| `purchase_access_groups`                 | The groups that this purchase gives. `purchase_cohorts` is the same for its cohorts (slice C1)                                                                                                                                                                                                                                                                                                                      |
| `payments`                               | One row for each payment and each refund: 6.9                                                                                                                                                                                                                                                                                                                                                                       |
| `discount_codes`, `discount_code_offers` | 6.7                                                                                                                                                                                                                                                                                                                                                                                                                 |

Rules of an offer:

1. A price never changes. A new price is a new row, and the old one is retired. So a purchase keeps the price that it was made with.
2. **A group that is added to an offer goes to its holding purchases too. A group that is taken away stays with them.** The buyer never gets less than what they saw. The dialog says how many people it touches.
3. A stopped offer sells nothing more, and its purchases go on. An offer with a purchase is never deleted.
4. **A group is not deleted while an offer on sale or a holding purchase gives it.** The refusal names both, and the way out: stop the offer, then "Give these buyers another group", which opens the same spaces or more, or give the money back.
5. **The check before the sale** names each space and each program that the offer opens, and what else its groups open. It asks about the spaces that every member reads: "These 4 spaces stay open for a person whose purchase ended, because they are for every member." It says that a purchase lets a person in without an approval.

### 6.2 To buy

1. The offer shows where the way in is today: on the lock page of a space that one of its groups opens, on the page of a program for a person outside its door, at the end of a free lesson, and on the public page of the community. A place shows at most two offers, then "More ways". The links of the managers to another seller stay possible, below the offers. Such a link of a program is `way_in_name` and `way_in_url`, and its way in has `type: 'link'` (slice N1), so "offer" has one meaning.
2. The page of an offer says what it opens by the names that this reader can see already, and the text of the managers says the rest. It never shows the number of buyers. It holds the price with tax, the period, the date of the next payment, how to end it, the 14 days, and who sells. The button is "Continue to payment". The button that orders is the one of the provider ("Pay", "Subscribe").
3. A person without an account signs up first, confirms the address, and comes back to the offer.
4. The checks before the payment, in this order: the address is confirmed; the person is not the owner; no manager removed them (`CommunityJoinBlock`); the offer is on sale, the seller is confirmed, the community can sell and has room; they do not have this offer already; no dispute is open with this community. A person who has every group of the offer by another reason reads "You already have this" with the reason, and "Buy it anyway" is a quiet link.
5. A community with entitlement rules shows a person without a linked account one line above the button: "Already a customer? Link your account first."
6. The platform writes the purchase (`waiting`), with the price, the groups and the words of the page, and asks the provider for a page that lives 30 minutes. A second press gives the same page, and the number of new pages has a limit for each account and each community. **The purchase keeps what the person saw**: a price or an offer that changes in these minutes changes nothing for them.
7. The browser goes to the page of the provider. No form and no script of a provider is in the application, so the Content Security Policy does not change.
8. The page after the payment reads the provider at once. "You are in", and the place that the person came from. When the provider does not know yet: "Your payment is on its way. You can close this page. We send an email when it is done." A bank payment can take days.
9. **The payment makes the person a member when they are not one**, with the groups, in one transaction: the row of the membership, the groups of every new member, the groups of the purchase. It passes the approval and "by invitation only", because the seller said yes by selling. The purchase keeps that it made the membership.
10. An email holds the facts of the page, the seller, the terms, and the yes to an immediate start. It is the copy that the buyer keeps.

The owner cannot buy from their own community. An offer with a connection in test mode has "Try it" for the owner and the admins: the whole way, with the test cards of the provider. Its last page says "Test: this opens nothing", and a test purchase never gives a reason.

### 6.3 One contract for the providers

`App\Contracts\Payments\PaymentProvider`. An offer, a purchase and an access know no provider.

| Method                          | What it does                                                                                                  |
| ------------------------------- | ------------------------------------------------------------------------------------------------------------- |
| `check(connection)`             | Tests the keys and each right, names what is missing, gives the account                                       |
| `openCheckout(purchase)`        | Gives the address of a payment page: the first amount, the amount of each later period, the end in 30 minutes |
| `read(purchase)`                | The truth of now: `ProviderReading`, below                                                                    |
| `endAtPaidDate(purchase)`       | No renewal after this moment. The paid days stay                                                              |
| `endNow(purchase)`              | The end at the provider: no charge, no new try of a failed payment, no open invoice                           |
| `goOn(purchase)`                | Takes an end at the paid date back, when the provider can. Never an `endNow`                                  |
| `refund(payment, amount)`       | Gives money back                                                                                              |
| `reference(request)`            | Checks a message and says which purchase it is about. Nothing else of the message is used                     |
| `changedSince(connection, day)` | The purchases that changed, for the nightly comparison                                                        |
| `can(ability)`                  | `takes_a_cancel_back`, `has_a_portal`, `writes_invoices`, `computes_tax`, `changes_the_amount`                |

`ProviderReading` is the same for each provider: paid or not, the payments with their amount, tax, country and refunds, the end of the last paid period, "renews" yes or no, a payment on its way, a failed payment, a dispute and its result.

| The point                | Stripe                                                                                                                                                                     | PayPal                                                                                                                                |
| ------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------- |
| The connection           | A restricted key that the seller makes, and a secret for the messages                                                                                                      | The client id and the secret of an app of the seller, and the id of the webhook                                                       |
| The library              | `stripe/stripe-php`, one client for each key                                                                                                                               | The HTTP client of Laravel, about eight calls                                                                                         |
| A lower first payment    | A coupon for one payment, made for this purchase                                                                                                                           | A plan with a first cycle, whose price is set when the subscription starts. Y1 begins with a proof of this in the test mode of PayPal |
| End at the paid date     | The provider holds the date                                                                                                                                                | The provider ends it at once. **Our data holds the paid date**                                                                        |
| Take it back             | Yes, until the date                                                                                                                                                        | No. The page offers to buy again, from the paid date on                                                                               |
| The end of a paid period | The end of the period of the last invoice that is **paid**. Never the period of the subscription, which moves while a payment is late. S1 proves it with a recorded answer | The last payment plus one period                                                                                                      |
| Tax                      | The tool of Stripe, when the seller switched it on                                                                                                                         | A percentage that the seller gives                                                                                                    |
| Invoices, a portal       | Links to both                                                                                                                                                              | None. "Your purchases" gives the list of payments, and the settings say it to the seller                                              |

1. The keys are encrypted, and no answer, log, export or event holds them. The screen shows the last 4 characters and the mode. A Stripe key that is not restricted is refused. The test tries each right that the platform needs and names the one that is missing, and the guide lists the rights that the key does not need.
2. Only the owner and the admins connect. It asks for the proof of a sensitive action ([ADR 0078](../../adr/0078-a-sensitive-action-asks-for-a-proof-and-a-new-password-has-12-characters.md)), and all of them get an email about it.
3. A new key for the same account replaces the old one. **Another account is a new connection**: the old one stays for its purchases and sells nothing more. A connection goes only when no purchase needs it.
4. **One connection of a community sells at a time.** The managers can change to the other provider: the new sales go there, and the old connection keeps its purchases. A purchase has one provider for its whole life. The tables hold more than one connection that sells, so a choice for the buyer can come later.
   - A buyer who prefers PayPal, in a community with Stripe: Stripe shows PayPal on its own payment page, as one of the ways to pay, when the seller switched it on. This is for sellers in the European countries of the list of Stripe, and PayPal has to allow recurring payments for this seller, which is so for most accounts from the start ([PayPal payments](https://docs.stripe.com/payments/paypal), read on 2026-12-27). Such a payment is a purchase by Stripe for the platform. Elsewhere, this buyer pays by card. The guide of the connection says so to the seller, and S1 tries it.
5. The address for messages holds the identifier of the connection. A message is checked with the secret of that connection, and it can only make the platform read a purchase of that connection. Every message that is not valid gets the same empty answer.
6. The addresses of a provider are in the code. A community never types one. A change of `APP_KEY` keeps the stored keys readable with the previous one, and `SELF_HOSTING.md` says how.
7. The way to connect is stored, so a connection with one press can come later without a change of a purchase.
8. A provider made for the tests runs every case of section 9. Stripe and PayPal pass the same file of tests, against recorded answers.

### 6.4 The state of a purchase

**A state is computed from a reading and from what the person asked here. It is never the sum of the messages.** `PurchaseState::from(reading, purchase, now)` is one pure function. **A reading keeps the moment at which it started, and `settle` drops a reading that started before the last one that it applied.** So a message that comes late, twice, before the buyer is back, or after a newer one gives the same result: each one only asks for a new reading.

The first line that is true wins:

| State       | When                                                                                                                                                              | The access of its groups                                                                 | "Your purchases" says                                                               |
| ----------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------- |
| `refunded`  | The person withdrew, or the last payment was given back in full                                                                                                   | Ends now                                                                                 | "Refunded on 5 January: EUR 12.00"                                                  |
| `contested` | A dispute is open at the provider                                                                                                                                 | Paused                                                                                   | "Your bank asks about this payment. Your access is paused until the answer."        |
| `ended`     | It does not renew and the paid date passed; or the paid date and the days of a late payment passed; or the seller lost a dispute; or a manager removed the person | None                                                                                     | "Ended on 3 March"                                                                  |
| `cancelled` | It does not renew, and the paid date is still to come                                                                                                             | Until the paid date                                                                      | "You have it until 3 March." With "Go on with it" when the provider can             |
| `late`      | A renewal failed                                                                                                                                                  | Until the paid date plus the days of a late payment (14, or 2: below)                    | "The payment of 3 March failed. You have it until 17 March." With "Change the card" |
| `active`    | Paid                                                                                                                                                              | Until the paid date plus the days of a late payment; without an end for a single payment | "Next payment on 3 April: EUR 12.00"                                                |
| `waiting`   | The page of the provider was opened, or a bank payment is on its way                                                                                              | None                                                                                     | "Your payment is on its way"                                                        |
| `expired`   | The page of the provider was not used in time                                                                                                                     | None                                                                                     | Not shown                                                                           |

**The grant of a purchase holds its end from the first day.** For a subscription, `ends_at` is the paid date plus `PURCHASE_LATE_DAYS` (14). Each renewal moves it. A cancel sets it to the paid date. So nothing has to arrive for an access to end on time, and a provider that does not answer for a day takes nothing away.

**The days of a late payment are given once in 12 months for one person and one offer**, over all their purchases of it. `late_on` is written when a renewal is not paid 2 days after its date, and that renewal keeps its 14 days. For each later renewal in the 12 months after `late_on`, `ends_at` is the paid date plus `PURCHASE_RENEWAL_DAYS` (2), the time that a renewal takes, and the texts say this date. A late payment in these 12 months does not write `late_on` again.

**A renewal whose payment is on its way is not late.** A bank debit can need 6 working days ([SEPA debits](https://docs.stripe.com/payments/sepa-debit), read on 2026-12-27). The reading says that it is on its way, and `ends_at` is then the paid date plus `PURCHASE_LATE_DAYS`, also in the 12 months after `late_on`. When it fails, the paragraph above counts, from the paid date.

**The end here is also the end at the provider.** A purchase that becomes `ended` or `refunded` gets `endNow`, again and again until the provider said yes. A payment that still arrives after it goes back in full, with an email. A buyer who cancels while a payment is late has no paid days left, so the purchase ends at once.

`App\Support\PurchaseAccess::settle(purchase)` does everything that follows from a state, in one transaction: it takes its locks in the order of 4.1, writes the state and the dates, then makes, moves or ends one grant for each row of `purchase_access_groups` through `AccessGroupMemberships`. A second run changes nothing. It is called after each reading, each choice of a person, each join and each change of the groups of an offer.

1. **A purchase belongs to the account. It opens something only while the account is a member of the community.** A person who comes back while days are left gets the groups back at the join. This join passes an approval, "by invitation only", the limit of members and day 14 of 5.5, because the days are paid.
   - An admin who buys and then becomes the owner is not in the list of members any more. The renewal ends at the transfer, and the page of the transfer says it. The purchase and its days stay, and count again when this person is a member again.
2. Readings happen after a message, at the return from the payment, after a press in the application, and once a night for every charging purchase of a connection. A reading that fails changes nothing and is tried again.
3. The amount and the currency of the reading must be the ones of the purchase. If not, the purchase stays `waiting`, and the managers get a line in "Sales" and an email.
4. A second payment for the same offer by the same person is given back at once, with an email.
5. A dispute stops the renewal when it opens. Won: the purchase holds until its paid date, so the access comes back only when days are left. A person who wants to go on then buys again.
6. **A membership that the purchase made ends with a full refund or a withdrawal**, when the community is not open and the person has no other reason and no other holding purchase there. The groups of every new member that this join gave are not another reason. The end of a subscription does not end it: the person stays a member and reads the spaces for every member.
7. A connection whose keys are refused stops the new sales. The managers get an email with what to repair. Nobody loses a day: the known paid dates hold.

### 6.5 To cancel, to withdraw, to give back

| Act            | Who                       | What it does                                                                                                                                                                                                                                                             |
| -------------- | ------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Cancel         | The buyer, in two presses | The renewal ends. The access stays until the paid date                                                                                                                                                                                                                   |
| Withdraw       | The buyer, for 14 days    | "Withdraw from the contract here", then "Confirm withdrawal". The whole amount goes back by itself, the access ends, and an email holds the day and the time. No manager is asked                                                                                        |
| Refund         | The owner and the admins  | The whole last payment: the purchase is `refunded`, and ends at the provider too. A part of a payment goes back only when a person is removed (6.8) or the community is deleted (8.2, point 4). A seller who gives back a part at the provider changes nothing else here |
| End a purchase | The owner and the admins  | As a cancel, with a reason that the buyer reads                                                                                                                                                                                                                          |

1. The 14 days count from the first payment of a purchase. The number is `PURCHASE_WITHDRAWAL_DAYS`, and 14 is the smallest value.
2. Both functions work without the second factor, after the access ended, after the person left the community, and while the community winds down.
3. When the provider refuses the refund, the withdrawal stands: the access ended, and the managers get "Give back EUR 49.00 at Stripe" with the link. This also holds for a payment that is too old for the provider to give back.
4. A dispute pauses the access. The seller answers it at the provider. Won: 6.4, point 5. Lost: it ends. While it is open, the person buys nothing more from this community.
5. A yearly subscription gets an email 30 days before each renewal, with the date, the amount and the way to end it. No setting stops this email.

### 6.6 "Free" or "Paid" on a program, in one move (#1912)

"Paid" is a sentence about three things that agree: the **door** says who can start, the **group** opens the spaces of the steps, the **offer** gives this group for a price. The program still opens nothing and has no price.

In the editor, under "Who can start it": "Every member, free", "The people of these groups", "People who buy it". The third one asks for a price and a period, or for an offer that exists. It is for the owner and the admins; a moderator reads "An admin sets the price."

1. **The preview.** `POST .../programs/{program}/sale-preview` gives what will change, and writes nothing. The screen and an API client read the same answer:

| The space of some steps                          | The proposal                                                                                 | The other choice                                 |
| ------------------------------------------------ | -------------------------------------------------------------------------------------------- | ------------------------------------------------ |
| Only steps of this program, open for the members | "Close it: only the buyers and the people of its groups open it. 240 members read it today." | "Leave it open for every member"                 |
| Steps of this program and other things           | "Leave it open for every member. These 6 lessons are then free."                             | "Close it, with the 14 other pages"              |
| Closed, for other groups                         | "Open it for the buyers too. They also get 14 other pages."                                  | "Leave it closed": the check then stops the sale |
| Public                                           | "Leave it public. Visitors read these steps."                                                | "Close it"                                       |

2. **The write.** `PUT .../programs/{program}/sale` sends the choices and the version of the preview. One transaction makes the group with the name of the program (or takes the one of the chosen offer), the access of the spaces, the door and the offer. When something changed since the preview, nothing is written and the new preview comes back.
3. A lesson does not move to another space, because pages do not move (fact 4). A creator who wants a lesson apart makes the space first. This is the largest limit of the first version, and the preview says it in one line.
4. When the community cannot sell yet, everything is saved and the offer is a draft: "The program is ready. To sell it, say who sells and connect a provider."
5. **From free to paid**: the people who started get a group of this program only, "Started: <name of the program>". It opens the spaces of its steps, and it is a second group of the door. **They never get the group of an offer**, because an offer can open more. Their reason is `manual`, with the note "Kept: started while it was free". The page says how many.
6. **From paid to free**: the door opens, and the page lists the offers that give this group: "Stop selling" is chosen for the ones that open nothing else. For the subscriptions: "End them on their paid date" (chosen) or "They go on". The spaces stay closed until the creator opens them. A single payment of the last 14 days can be withdrawn by its buyer as always.
7. **The check** (`ProgramCheck`) gets these lines:

| Line                                                                         | What it does                  |
| ---------------------------------------------------------------------------- | ----------------------------- |
| "Step 4 is closed for the buyers."                                           | Stops the sale, not the draft |
| "Steps 2 to 5 are open for every member. People can do them without paying." | Says it                       |
| "Every member can read all of this without paying. Sell it?"                 | Asks                          |
| "The buyers also open 14 pages in Review table."                             | Says it                       |
| "3 of 12 steps are free to try."                                             | Says it                       |
| "This lesson is in a free program too, so everybody can read it."            | Says it                       |

8. **The same question later** (slice O4). An owner or an admin who closes or opens a sold space, takes a group away from it, removes a group from a door, deletes a space or changes a required step reads "42 people paid for this" when a holding purchase opens it. It asks and does not stop. `PaidPromise::touches` is the one place that counts, and the API answers 409 with the same sentence until the request says `confirm`. **A moderator cannot do it**: "This space is part of an offer. Ask an admin." The API answers 403 with the same words, which hold no number and no buyer.
9. **A lesson in a free and in a paid program is free**, by its space or by the mark "Free preview". There is no copy: the progress and the corrections would split.

### 6.7 Discount codes and affiliates

**A code** (`discount_codes`): 3 to 32 letters and digits, unique in the community whatever the case; a percentage (1 to 99) or an amount; the offers; an optional last day; an optional number of uses.

1. **It lowers the first payment.** The page says both amounts: "EUR 25.00 today, then EUR 50.00 each year." A single payment has only the first one. Reason: it needs one number more in the contract, and a seller does not give away every later year by mistake.
2. At least EUR 1.00 stays to pay. A free access is given by hand or by a link, which asks for no card.
3. A use is taken when the page of the provider opens, under a lock on the code, and given back when the page expires. One code for one purchase, and each person uses a code once.
4. An address can carry the code (`?code=SPRING`). An unknown, ended or used code gives one answer: "This code does not work for this offer."

**Affiliates** (#1907), the smallest version that a community can use:

1. The program of a community: on or off, the offers, the share (a percentage of the payment without tax), for how many payments (1 to 12, or all), the days that a link counts, the terms, and who can take part: people whom the managers accept, or every member.
2. The link of an affiliate is the address of the offer with `?via=<code>`. The code stays in the session, and with the account once the person is signed in, for the days of the link. No cookie is added, so a visitor who comes back days later without an account is not counted. The page of the community says this to the affiliate.
3. The last link before the payment counts. A purchase has one affiliate at most, written at its start. Nobody earns on their own purchase.
4. `affiliate_shares` has one row for each payment that counts: `waiting` for 14 days after the payment, then `due`, then `paid` by a manager. A refund or a lost dispute takes a row that is not paid back, and lowers the next one when it is.
5. **The community pays outside the platform.** The managers export the list of the month as CSV and press "Paid". The platform never holds the money.
6. The buyer sees one line under the price: "Ben gets a share of this sale." It is the label of a paid recommendation.
7. The affiliate sees numbers only: opened, bought, waiting, due, paid. Never a name.
8. **A system outside**: a community gives the name of the parameter that its system uses. The value goes to the provider with the checkout, where such systems read it, and later to the webhooks (#1426). The first system is chosen by a comparison in that slice. This is A2, and it is built before A1, because it is small and gives a community its affiliates at once.

The affiliates of an instance (for its plans) use the same tables later. They are not in the first version.

### 6.8 "Your purchases" and the messages (#1901)

`/purchases`, across all communities, in the menu of the account for a person who has or had one. Each purchase: the community, the offer, what it opens, the price, the sentence of its state, the payments with their link to the invoice, the seller with their address, and the acts of 6.5. A person who left a community finds "Go back to Writers Club" while days are left.

| Moment                                                         | Notification | Email |
| -------------------------------------------------------------- | ------------ | ----- |
| Bought                                                         | -            | yes   |
| A slow payment is done, or failed                              | yes          | yes   |
| A renewal failed: day 0, and day 10 when the 14 days are given | yes          | yes   |
| 30 days before a yearly renewal                                | -            | yes   |
| Cancelled, withdrawn, refunded                                 | -            | yes   |
| Ended by the seller or a wind-down                             | yes          | yes   |
| Access ended                                                   | yes          | -     |
| Contested, and its result                                      | yes          | yes   |

These emails belong to a contract, so they are account mail: no choice, no pause and no weekly budget holds them back ([ADR 0084](../../adr/0084-the-rules-of-the-notification-email.md), point 5). None of them sells anything.

**A person leaves a community, or deletes the account**, with a charging or a holding purchase. The question names it: "Writing club, EUR 12.00 each month: this ends it. The next payment on 3 April is not taken." The leave ends the access now, because that is the choice, and the page says until when the person can come back. A single payment stays with the account. Within its 14 days, the end of an account asks first: "You can still get EUR 49.00 back until 12 May. After the end of your account, you cannot ask for it here." With "Withdraw first". For the end of an account, the platform asks the provider first and waits 10 seconds at most. When there is no answer, a job goes on until the provider said yes: it keeps the identifier at the provider and nothing about the person.

**An owner or an admin removes a person who bought.** The dialog names what the person bought. The purchase ends, here and at the provider, and the access ends now. One choice: "Give the money back" (chosen) or "Give nothing back". For a subscription, it is the money for the days that are left. For a single payment, the whole amount is chosen, with no limit in time, and the manager can type less.

**A moderator cannot remove a person with a charging or a holding purchase**, and reads "Ask an admin to remove this person." One case is different: the decision about a report. The removal works, the purchase ends, and the owner and the admins get the question about the money. Until one of them answers it, it stays in "Sales". A statement of reasons of a moderation decision names it ([ADR 0081](../../adr/0081-a-report-opens-a-moderation-case-per-item.md)).

### 6.9 "Sales", and the record of a payment (#335)

"Sales" is for the owner and the admins: the purchases with filters, a search and a CSV, one purchase with its history and its acts, four numbers (active, new in 30 days, ended in 30 days, late), the state of each connection, and who changed an offer, a connection or a purchase.

`payments` keeps one row for each payment and refund: the day, the amount, the tax, the currency, the country of the buyer, the number at the provider, the name of what was sold, and the name, the address and the VAT number of the seller **as they were then**. It has a link to the purchase, null when that is gone. It never holds the name or the address of the buyer. It stays for `RETENTION_PAYMENT_RECORDS_YEARS` (10), also after the end of the account and of the community: an operator can have to answer who sold what, and when.

## 7. The screens

One rule for every hard moment: **what happened, until when it still works, and one thing to do.** No countdown, no red page, no word about "losing" something. No screen for a member names a plan.

| Screen                                      | Who                          | What it holds                                                                                                                                       |
| ------------------------------------------- | ---------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------- |
| "Members" of an access group                | Who sees groups today        | Each person with the reasons and the dates; "Change the end", "Remove"; the filter "Ends in the next 30 days"                                       |
| "Add people", an invitation, an invite link | As today                     | One more field, not in an import from a file: "For how long": "Without an end", "Until a date" (by hand), "For a number of days" (invitation, link) |
| "Your access", on "About"                   | The member                   | 4.3                                                                                                                                                 |
| "Storage"                                   | Owner, admins                | The use, the limit, the four kinds of files, the largest files with a link to their place                                                           |
| "Plan"                                      | Owner, admins                | The plan and its reason, one bar for each limit, what is on, the other plans, the packs, the payments, the acts of the operator                     |
| "Communities"                               | Everybody                    | 5.3                                                                                                                                                 |
| "Sell": the steps                           | Owner, admins                | Three steps with their state: who sells, the connection, the first offer. Each one can wait                                                         |
| "Offers", one offer                         | Owner, admins                | The prices, what it opens, the check, the people who have it, the codes. "Put on sale", "Stop selling"                                              |
| "Connection"                                | Owner, admins                | The guide with the exact rights to choose, "Test it" with one line for each right, the mode in large letters, the last message                      |
| "Sales", one purchase                       | Owner, admins                | 6.9                                                                                                                                                 |
| The page of an offer                        | A person who can buy         | 6.2                                                                                                                                                 |
| After the payment                           | The buyer                    | 6.2, point 8                                                                                                                                        |
| "Your purchases"                            | The buyer                    | 6.8                                                                                                                                                 |
| "Affiliates"; "Recommend"                   | Owner, admins; the affiliate | 6.7                                                                                                                                                 |

**The hard moments, in words**

| Moment                                                 | Who       | The words                                                                                                                                                              | The one button       |
| ------------------------------------------------------ | --------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------- |
| 80 % of a limit                                        | Managers  | "You use 8 of 10 spaces. Nothing changes until you need an eleventh."                                                                                                  | "See the plans"      |
| A limit is reached, on the first plan                  | Managers  | "You use all 10 spaces. The ones that you have stay as they are. For one more, you need a larger plan."                                                                | "See the plans"      |
| A limit is reached, on a paid plan                     | Managers  | "You use all 30 spaces. The ones that you have stay as they are. For one more: a larger plan, or 10 more spaces for EUR 10 a month without tax."                       | "See the plans"      |
| A limit is reached, a file                             | A member  | "This community has no room for new files. Your text can go without the picture."                                                                                      | "Post the text"      |
| A limit is reached, a join                             | A person  | "Writers Club is full at the moment. Your invitation works until 5 January 2027, 14:20. Open its link again when there is a place, or ask the person who invited you." | -                    |
| A feature that the plan does not have                  | Managers  | "Programs are in the plan Standard."                                                                                                                                   | "See the plans"      |
| A community opens, on a plan without `private`         | Managers  | "You cannot change it back on your plan."                                                                                                                              | "Open the community" |
| The plan was not paid                                  | Managers  | "The payment for Standard failed. Everything works until 14 March."                                                                                                    | "Pay now"            |
| Day 14, a community that is not open                   | Managers  | "Nobody new can join, and the sales stopped. Your members read and write as before. Pay to go on, or open the community to everybody."                                 | "Pay now"            |
| Day 14, not open, more members than the first plan has | Managers  | "You have 800 members, and Free has 500. Nobody new can join until you pay. The sales stopped. Your members read and write as before."                                 | "Pay now"            |
| Day 14, an open community                              | Managers  | "The sales stopped, and you cannot make new programs or offers. Your members read and write as before."                                                                | "Pay now"            |
| The seller stopped                                     | A buyer   | "Writers Club stops its paid offers. Your subscription ends on 3 May, and you pay nothing after it. Until then, everything stays open."                                | "Your purchases"     |
| The card failed                                        | The buyer | "The payment of 3 March failed. This happens when a card is replaced. You have everything until 17 March."                                                             | "Change the card"    |
| The access ends in 7 days                              | A member  | "You have Club until 28 January. What you wrote stays."                                                                                                                | The way in, if any   |
| The purchase ended, another reason stays               | The buyer | "Your purchase ended. You keep the access: it comes from your account at Example account."                                                                             | -                    |
| The payment is on its way                              | The buyer | "Your payment is on its way. You can close this page."                                                                                                                 | "Go to Writers Club" |
| The provider does not answer                           | The buyer | "Stripe does not answer. Nothing was taken. Your other purchases are not touched."                                                                                     | "Try again"          |
| The keys are refused                                   | Managers  | "Stripe refuses the key since 09:12, so nobody can buy. Your 42 buyers keep their access. Make a new key and put it here."                                             | "Replace the key"    |
| Payments are off, or nobody sells                      | Managers  | "New sales are stopped on this site. The purchases of before go on."                                                                                                   | -                    |

Each screen works with the keyboard and a screen reader, at 320 px, in both themes. A state is a word, never a color alone. An amount shows its currency, and "with tax" or "without tax".

## 8. API, messages, personal data and legal texts

### 8.1 The API

| Routes (under `/api/v1`)                                                                                                                             | Ability                              | Slice       |
| ---------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------ | ----------- |
| `GET /features`                                                                                                                                      | None: also for a visitor             | F1          |
| `GET /communities/{c}/access-groups/{g}/members` with `reasons`; `POST` with `starts_at`, `ends_at`                                                  | `groups:read`, `groups:write`        | G1, G2      |
| `PATCH`, `DELETE /communities/{c}/access-grants/{grant}`; `GET .../access-grants?ends_before=`                                                       | `groups:write`, `groups:read`        | G2          |
| `GET /communities/{c}/membership/access` (own reasons)                                                                                               | `communities:read`                   | G1, G2      |
| `GET /communities/{c}/storage`                                                                                                                       | `communities:read`, owner and admins | T1          |
| `GET /communities/{c}/plan`; `GET /plans`; `GET /public/communities`                                                                                 | `communities:read`; none; none       | P1, W1, P2c |
| `POST /communities` with `join_policy`: who can join a new shared community                                                                          | `communities:write`                  | P2a-3       |
| `GET`, `POST /instance/communities/{c}/plan-grants`, `DELETE .../plan-grants/{grant}`; `PUT /instance/communities/{c}/sales-stop`                    | `instance:read`, `instance:write`    | P1, S1      |
| `GET`, `POST`, `PATCH /communities/{c}/offers`; `PUT .../offers/{o}/prices`, `.../access-groups`; `GET .../check`                                    | `offers:read`, `offers:write`        | O1          |
| `GET`, `PUT /communities/{c}/seller`; `GET`, `POST`, `PATCH` (which one sells), `DELETE .../payment-connections`; `POST .../test`                    | `payment-connections:read`, `:write` | O1          |
| `POST /communities/{c}/offers/{o}/purchases` gives the address of the payment page                                                                   | `purchases:write`                    | O2          |
| `GET /user/purchases`; `POST .../cancellation`, `DELETE .../cancellation`, `POST .../withdrawal`, `POST .../membership` ("Go back to" the community) | `purchases:read`, `purchases:write`  | O3          |
| `GET /communities/{c}/purchases`; `POST .../cancellation`, `POST .../refunds` (a whole payment); `DELETE .../members/{m}` with `give_back`           | `sales:read`, `sales:write`          | O4          |
| `POST /communities/{c}/access-groups/{g}/replacement` (6.1, rule 4)                                                                                  | `offers:write` and `groups:write`    | O4          |
| `POST /communities/{c}/closing` (8.2, point 4); `DELETE /communities/{c}` with `give_back`                                                           | As the delete of today, the owner    | O4          |
| `GET`, `PUT .../offers/{o}/cohorts`                                                                                                                  | `offers:read`, `offers:write`        | C1          |
| `POST .../programs/{p}/sale-preview`; `PUT .../programs/{p}/sale`                                                                                    | `programs:write` and `offers:write`  | F2          |
| `GET`, `POST`, `PATCH .../discount-codes`; the affiliates of a community; `GET /user/affiliations`                                                   | `offers:*`; `affiliates:*`           | O6, A1      |
| `POST /communities/{c}/plan/purchases`, `PATCH`, `POST .../cancellation`, `.../withdrawal`                                                           | `plans:write`, the owner             | W1          |

1. None of the new abilities is in the default set of a token. `instance:*` is offered only to an administrator of the instance.
2. A connection asks for the proof of 0078, also with a token.
3. `POST /webhooks/payments/{connection}` is public and has no ability. The proof is the signature. It has its own limit of requests and of size.
4. The confirmation of a wish that touches buyers is a field (`confirm`), never a second route.

### 8.2 Personal data

| Data                                                                          | Who reads it                                                                     | How long                                                                   | In which export                                      |
| ----------------------------------------------------------------------------- | -------------------------------------------------------------------------------- | -------------------------------------------------------------------------- | ---------------------------------------------------- |
| The reasons, dates and notes of an access                                     | 4.5                                                                              | While they hold, then 365 days (`RETENTION_ENDED_GRANTS_DAYS`)             | Person; community                                    |
| A purchase: the offer, the price, the state, the dates, the words of the page | The buyer, the owner, the admins                                                 | With the community. The end of the account takes the person out of the row | Person; community                                    |
| The identifiers at the provider                                               | Nobody. The code only                                                            | With the purchase, or until the last cancel is confirmed                   | Person                                               |
| The record of a payment                                                       | The owner, the admins; an administrator of the instance                          | 10 years, without the buyer                                                | Community; without it for a person                   |
| A plan by hand: the plan, the days, the reasons, who gave and ended it        | The owner and the admins, without who did it; the administrators of the instance | With the community. The end of the account takes the person out of the row | Community, without who did it; the person who did it |
| The seller of a community                                                     | Everybody who sees an offer                                                      | With the community                                                         | Community                                            |
| The affiliate of an account and of a purchase                                 | The managers: numbers for each affiliate                                         | The days of the link; with the purchase                                    | Person; community                                    |

1. What a person pays for can say something private about them. So it is not in the member list, not in a filter for moderators, not in a live event and not in a webhook without the choice of the community.
2. The export of a community never holds a key, a secret or an identifier of a payment method.
3. `Retention` gets the two periods, and the policy reads them from there.
4. **A community is deleted**: with a charging or a holding purchase, the owner has two ways.
   - **"Give everything back and delete now" is always possible.** It gives back each payment in its 14 days, the money for the days that are left of each subscription, and the whole amount of each single payment that holds. It ends everything at the provider first.
   - "Stop the sales and end the subscriptions". The day is kept (`community_sellers.closing_on`), and every buyer gets an email with the last day of their access. The delete is possible after the last paid date, and not before the 14th day. A person who paid once reads that this day ends the access.
   - When the provider refuses the keys, the paid dates that are known count. The owner reads the last one, and the list of the subscriptions to end at the provider. The delete asks to confirm that this is done.
5. **The account of an owner is deleted**: it takes the communities with it, and the page names them before, with the way to give each one to a member. With a charging or a holding purchase in one of them, it has the same two ways, and "Give the community to a member who can own one".

### 8.3 The legal texts

Each change is made in the template and in the hosted text, inside a block of its feature. The block shows while the feature is on, and also while the instance still stores personal data of it: the data stays when a feature goes off, and a text has to name all the data that the instance holds.

| Text                              | What changes                                                                                                                                                  | Slice          |
| --------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------- |
| Privacy policy, sections 2, 4, 5  | The reasons and dates of an access; purchases; the record of a payment; affiliates; the provider of a community receives the data of a buyer; the two periods | G1, G2, O2, A1 |
| Privacy policy, section 2         | A plan by hand: which plan, the dates, the reason and which account did it, until the community is deleted                                                    | P1             |
| Terms, sections 3 and 6           | There is a free plan with limits, larger plans have a price, and a plan can limit who can join. Published before the first file of plans                      | P2b-3          |
| Terms, section 6 "Price"          | The renewal of a plan, its end day by day, the 14 days                                                                                                        | W1             |
| Terms, a new section              | Buying from a community: the community is the seller and sets the price, the terms and the refunds; the instance is not a party; the 14 days                  | O2             |
| Terms, a new section              | Selling: who can sell, what is not sold, the duty to say who sells, and the reasons and the notice before the operator stops the sales                        | O2             |
| Data processing agreement         | The community is the controller of its sales, and its provider is its own choice. The record of a payment is a duty of the operator                           | O2             |
| Sub-processors                    | The provider of the plans of the operator, never the provider of a community                                                                                  | W1             |
| `SELF_HOSTING.md`, `.env.example` | Every setting of this design; the start check; "Before you close an instance"; the guide for a seller of plans                                                | Each           |

Before other communities than the ones of the operator sell on an instance, its operator asks a tax adviser and a lawyer about: the platform and the VAT of an electronic service, the records of sales, the reports of sellers, the words on the button, and "service" or "content" for the 14 days. `SALES_BY=listed` exists for this time.

## 9. The hard cases

The last column names the rule of section 10.

### 9.1 Two parts that touch

| Pair                                     | What happens                                                                                                                                                                                                                                                                                                                           | Rule      |
| ---------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------- |
| Switch and plan                          | A plan that names a feature that is off: the feature is not shown in the plan, and nobody has it                                                                                                                                                                                                                                       | 4         |
| Switch and reading                       | Off hides the pages of a feature. Who reads a space stays the same                                                                                                                                                                                                                                                                     | 3, 4      |
| Switch "payments" and charging purchases | "No new sales" until the last one is done, then off                                                                                                                                                                                                                                                                                    | 4, 17     |
| Plan and role                            | The role is asked first. A moderator reads "Ask the owner or an admin"                                                                                                                                                                                                                                                                 | 8         |
| Plan and group                           | No relation. A group never knows a plan                                                                                                                                                                                                                                                                                                | 3         |
| Plan and offer                           | A plan is asked for a new offer, price or checkout. Never for a renewal, a cancel or a refund                                                                                                                                                                                                                                          | 5, 13     |
| Plan and program                         | No new program and no publication. The published ones stay. From day 14, only people who started or bought go on                                                                                                                                                                                                                       | 5         |
| Role and purchase                        | The owner and the admins see sales, the buyer sees their own, a moderator sees none                                                                                                                                                                                                                                                    | 9         |
| Group and space                          | As today. A space group that a group opens gives new spaces to the buyers too: the form of a new space says so. The owner and the admins read how many                                                                                                                                                                                 | 3, 9      |
| Group and reason                         | In the group while one reason is active                                                                                                                                                                                                                                                                                                | 2         |
| Entitlement and purchase                 | Two reasons. The nightly read of the entitlements never touches a purchase, and a purchase never touches a rule                                                                                                                                                                                                                        | 1, 2      |
| Invite link and sold group               | Allowed after a warning, with a length or without. The mark for new members: refused                                                                                                                                                                                                                                                   | 18        |
| Offer and group                          | A group that is added goes to the holding purchases. One that is taken away stays with them                                                                                                                                                                                                                                            | 19        |
| Offer and program                        | A program is paid when an offer on sale gives a group of its door. Computed, never stored                                                                                                                                                                                                                                              | 3         |
| Offer and lock page                      | The offers that open the space show first, then the links of the managers                                                                                                                                                                                                                                                              | 9         |
| Group and program                        | The check names each required step that a group of the door does not open. With a price, it stops the sale                                                                                                                                                                                                                             | 19        |
| Program and cohort                       | A cohort is one run of a program, with one enrolment for a person (programs design, 11)                                                                                                                                                                                                                                                | -         |
| Cohort and purchase                      | An offer can give a place in a cohort (`offer_cohorts`). The place is taken when the payment page opens and given back when it expires, under a lock on the cohort. A payment that arrives after that still gets its place, also when the cohort is one over. The reason starts when the person said yes to the notice about the hosts | 2, 6, 12  |
| End of an access and live connections    | They end at once, when no other reason is left                                                                                                                                                                                                                                                                                         | 2         |
| End of an access and notifications       | The lines of the closed spaces go                                                                                                                                                                                                                                                                                                      | 2         |
| End of an access and progress            | It stays while the person is a member. A leave deletes it, as today, and the question says it                                                                                                                                                                                                                                          | 5         |
| Removed member and purchase              | The access and the purchase end. The owner or an admin chooses about the money. A moderator asks an admin                                                                                                                                                                                                                              | 9, 12, 30 |
| Deleted account and purchase             | The renewal ends first                                                                                                                                                                                                                                                                                                                 | 17        |
| Deleted group and offer                  | Refused while an offer on sale or a holding purchase gives it, with the way out                                                                                                                                                                                                                                                        | 18        |
| New owner and connection                 | The new sales wait until the new owner confirms who sells. The old connection keeps its purchases                                                                                                                                                                                                                                      | 9, 17     |

### 9.2 The cases

| Case                                                                                              | What happens                                                                                                                                                                                                                             | Rule       |
| ------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------- |
| A community stops paying while its members pay it                                                 | 5.5: 14 days, then 60 days of renewals, then each subscription ends on its paid date. Single payments stay open. Refunds and withdrawals always work                                                                                     | 5, 13, 14  |
| An exemption ends, or its line goes by mistake                                                    | The same days. The operator writes the last day at least 30 days before (`plans:check` warns). The line put back stops it                                                                                                                | 5, 13      |
| The operator switches payments off, and subscriptions are not ended                               | 3.3                                                                                                                                                                                                                                      | 17         |
| One group from two reasons, and one ends                                                          | The person stays, and the message names the reason that is left                                                                                                                                                                          | 2          |
| Two offers give the same group                                                                    | Two purchases, two reasons, each with its end. Before the second payment: "You already have this." The same offer twice is refused                                                                                                       | 2, 11      |
| A person has it by an external account and wants to buy                                           | "You have this with your account at Example account", and the quiet link. When the entitlement ends, the page shows the offer                                                                                                            | 2          |
| A refund in the middle of a cohort                                                                | In full: the place and the access end. In part, made at the provider: nothing changes. What the person wrote stays with their name. The hosts read "left", never "refunded". A place that is free after the last day of entry stays free | 9, 13      |
| A member leaves                                                                                   | The question names the subscription. The leave ends its renewal and the access                                                                                                                                                           | 12, 17     |
| The same member comes back before the paid date                                                   | They join again, also without an approval, into a full community and after day 14, and get the groups back. The renewal stays ended until they press "Go on with it", or buy again with a provider that cannot take a cancel back        | 12, 26     |
| A manager removes a member who paid once, a year ago                                              | The access ends. The whole amount is chosen, and the owner or the admin can type less                                                                                                                                                    | 12, 13     |
| A member blocks another one                                                                       | It concerns direct messages only. No effect on a purchase                                                                                                                                                                                | -          |
| A member deletes the account                                                                      | The renewal ends first. The deletion waits 10 seconds at most, then a job goes on                                                                                                                                                        | 17         |
| An admin who pays becomes the owner                                                               | 6.4, point 1. The renewal ends, and the days stay                                                                                                                                                                                        | 12, 17     |
| The community gets a new owner                                                                    | 6.1. The former owner is an admin and still answers for their purchases, at their account                                                                                                                                                | 9, 17      |
| The owner deletes the account                                                                     | 8.2, point 5                                                                                                                                                                                                                             | 17         |
| A community is deleted                                                                            | 8.2, point 4                                                                                                                                                                                                                             | 17, 23     |
| An offer sells the way into the community                                                         | Account, payment, membership, in this order. When it ends, the person stays a member and reads the spaces for every member: the check of the offer names them. After a full refund, 6.4, point 6                                         | 12, 26, 32 |
| A personal community                                                                              | No offer, no plan. Its storage counts for the account                                                                                                                                                                                    | 7          |
| One program in two offers                                                                         | Both give the group. The page shows at most two offers. One start, one enrolment                                                                                                                                                         | 2          |
| A free lesson beside an offer                                                                     | It is free for every member. The page of the offer does not count it as something that the buyer gets                                                                                                                                    | 3          |
| A comment of a person whose access ended                                                          | It stays with the name. The person cannot open the space. Their export holds the comment. A page "My content" to delete it is a feature of its own, outside this design                                                                  | 5          |
| A dispute, which can take months                                                                  | 6.4, point 5, and 6.5, point 4. The renewal stops when it opens                                                                                                                                                                          | 10, 13, 30 |
| The card fails on 3 March, and works on 13 or on 20 March                                         | On 13 March: the purchase goes on. On 17 March it ended, here and at the provider, so a payment on 20 March goes back                                                                                                                    | 30         |
| A renewal by bank debit takes 8 days                                                              | It is not late, and the access goes on. When it fails on the 8th day, the days of a late payment count from the paid date                                                                                                                | 31         |
| The card fails again some months later                                                            | The access ends 2 days after the paid date. A new purchase works at once                                                                                                                                                                 | 31         |
| Two readings at the same moment, the older one arrives last                                       | The older one is dropped                                                                                                                                                                                                                 | 10         |
| The provider does not answer                                                                      | Nothing ends because of it. A new purchase waits                                                                                                                                                                                         | 16         |
| A price changes                                                                                   | For new buyers only                                                                                                                                                                                                                      | 19         |
| A key stops working                                                                               | 6.4, point 7                                                                                                                                                                                                                             | 13, 16     |
| Two people take the last use of a code, the last place in a cohort or the last place for a member | One after the other, under a lock. The second reads that it is not there any more, before any payment                                                                                                                                    | 6          |
| Two managers change one reason at the same moment                                                 | One after the other. The last one counts, and `changed_by_id` says who                                                                                                                                                                   | 1, 2       |
| Two browser tabs open the same offer                                                              | Both get the same page of the provider. If two payments still arrive, the second goes back                                                                                                                                               | 11         |
| A payment arrives after the page of the provider expired                                          | It counts: the person paid what they saw                                                                                                                                                                                                 | 28         |
| A payment arrives, and a manager removed the person meanwhile                                     | It goes back in full, and nobody joins                                                                                                                                                                                                   | 26         |
| A payment arrives, and the community is full meanwhile                                            | The person gets in                                                                                                                                                                                                                       | 28         |
| A renewal is taken on the day of a cancel                                                         | The reading says which came first. If the payment did, the paid date moves one period, and the buyer reads it. The 14 days do not start again, and the owner or an admin can give it back                                                | 10, 13     |
| A manager deletes a price or an offer at the provider                                             | The subscriptions go on there. The nightly reading finds what ended                                                                                                                                                                      | 10         |
| A refund is made at the provider, not here                                                        | The next reading finds it, with the same result                                                                                                                                                                                          | 10         |
| An admin buys, then is not an admin any more                                                      | The purchase was there all the time, so the access stays                                                                                                                                                                                 | 2, 12      |
| A person had 14 days by a link and buys on day 10                                                 | Two reasons. The first one ends without a message                                                                                                                                                                                        | 2          |
| A person changes the time zone, or a day has 23 hours                                             | All dates are moments in UTC. A period of one month from 31 January ends on the last day of February, as the provider computes it                                                                                                        | 10         |
| A smaller plan has fewer moderators than the community                                            | Everybody keeps the role. No new one until the number is lower                                                                                                                                                                           | 5          |
| An instance removes a plan from its file                                                          | Refused at the start while a community has it. The operator takes its prices away: nobody new buys it                                                                                                                                    | 13, 22     |
| An instance gets plans when communities exist                                                     | 5.3: the ones that are over a limit keep what they have and get nothing new of it; the ones that are private or joined by invitation, or that have a program, an offer or a coming event in a live room, start their 14 days             | 5          |
| A backup of last night is restored                                                                | The nightly reading corrects every purchase that has a row. A payment at the provider without a row here is listed in "Sales", and a manager gives the access or the money back. Grants by hand of that day are lost, as every other row | 10         |

## 10. The rules that hold, and their tests

| #   | Rule                                                                                                                                                                                                                                                                                                                                             | Test                                                                                                                                                                                                             |
| --- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | Only `AccessGroupMemberships` writes `access_group_members` and `access_group_grants`                                                                                                                                                                                                                                                            | An architecture test reads every file of `app/` for both tables and models                                                                                                                                       |
| 2   | A person is in a group exactly while one reason is active. The end of a reason changes no other                                                                                                                                                                                                                                                  | A table of every pair of kinds, with each order of start and end; the nightly comparison finds no difference after a random series                                                                               |
| 3   | No rule of reading names a reason, an offer, a purchase, a plan or a feature                                                                                                                                                                                                                                                                     | An architecture test on `SpacePolicy`, `PagePolicy`, `EventPolicy`, `ProgramPolicy::view`, `SpaceReaders`, `PreviewAccess`                                                                                       |
| 4   | A feature that is off has no page, route, job, message or word. Its data stays, and is in the exports                                                                                                                                                                                                                                            | A walk over `FeatureParts` with each switch off, then on again                                                                                                                                                   |
| 5   | A plan or a limit never deletes, hides or closes something that a member has                                                                                                                                                                                                                                                                     | The whole table of 5.5 with a clock: before and after, the same reads for every member. With it: a smaller paid plan, an exemption that ends beside a paid plan, a refund of a plan, and a plan that comes back  |
| 6   | A limit is asked in the transaction that writes, under the lock of the community                                                                                                                                                                                                                                                                 | Two connections at the same moment for each limit, as `StorageLimitTest` does                                                                                                                                    |
| 7   | The storage is the sum of the rows                                                                                                                                                                                                                                                                                                               | Upload, import, capture, delete a space, delete a community, restore: the sum is the size on the disk                                                                                                            |
| 8   | A refusal by a plan is a 403 with its code, after the check of the role, and names the plan to the owner and the admins only                                                                                                                                                                                                                     | Each gate, as owner, admin, moderator, member and outsider                                                                                                                                                       |
| 9   | Prices, purchases, connections and refunds are for the owner and the admins. A moderator reads "another way" or "Ask an admin", never that somebody bought                                                                                                                                                                                       | Each route and each refusal, for each role, with the name of an offer as a marker: "Remove", the delete of a group, a sold space, the removal of a person                                                        |
| 10  | The state of a purchase comes from a reading at the provider, with the connection of this purchase. The same reading gives the same state, and an older reading never replaces a newer one                                                                                                                                                       | Every order of the messages of one story, each one twice; two readings in both orders of arrival; the same end                                                                                                   |
| 11  | The price, the groups and the seller come from our data. The amount and the currency of a payment match before the access                                                                                                                                                                                                                        | A request with other values changes nothing; a reading with another amount waits                                                                                                                                 |
| 12  | A purchase belongs to an account, and opens something only while the account is a member. A person with a holding purchase can always come back, except one whom a manager removed                                                                                                                                                               | Leave, come back (also into a full community and after day 14), be removed, become the owner, delete the account                                                                                                 |
| 13  | The end of a plan, an offer, a connection, a feature or a community takes no paid day from a buyer without the money back. A removal asks the owner or an admin, and "give back" is chosen. One exception: when a community is deleted the second way (8.2, point 4), a single payment ends on a day that its buyer read at least 14 days before | Each end of 9.2 that the buyer did not choose, with a clock: the access lasts until the paid date, or the money goes back                                                                                        |
| 14  | A buyer cancels and withdraws alone, in two presses, whatever happened to the community, the plan or the access                                                                                                                                                                                                                                  | In each state of 5.5 and 6.4                                                                                                                                                                                     |
| 15  | A purchase in test mode never gives a reason                                                                                                                                                                                                                                                                                                     | The whole way with a test connection: no row                                                                                                                                                                     |
| 16  | A reading that fails changes nothing                                                                                                                                                                                                                                                                                                             | A timeout, a 401, a 500 and an answer without sense, in each state                                                                                                                                               |
| 17  | Nothing that is charging loses its row: account, community, connection, feature                                                                                                                                                                                                                                                                  | Each delete with a provider that does not answer, and with keys that are refused                                                                                                                                 |
| 18  | A sold group has no mark for new members. A group is not deleted while an offer on sale or a holding purchase gives it                                                                                                                                                                                                                           | Both orders: the mark first, the offer first; two requests at the same moment; a single payment of a year ago; the way out, then the delete                                                                      |
| 19  | A change of an offer never gives less to a holding purchase                                                                                                                                                                                                                                                                                      | Price, groups, stop, name, another group in place of a deleted one                                                                                                                                               |
| 20  | A key or a secret is in no answer, log, failed job, error report, export or event                                                                                                                                                                                                                                                                | A marker as the key, and a scan of all of them after each case                                                                                                                                                   |
| 21  | The payment is made on the page of the provider                                                                                                                                                                                                                                                                                                  | The test of the Content Security Policy: no host of a provider                                                                                                                                                   |
| 22  | No code, test, text or default names a plan or a real community                                                                                                                                                                                                                                                                                  | The guard for neutral names, with one more pattern                                                                                                                                                               |
| 23  | A person exports their purchases and reasons, a community its offers and sales                                                                                                                                                                                                                                                                   | `UserExportTest`, `CommunityExportTest`                                                                                                                                                                          |
| 24  | No answer to a member names a plan                                                                                                                                                                                                                                                                                                               | The scan of rule 9, with the names of the plans as markers                                                                                                                                                       |
| 25  | Each act on a screen has its route, its ability, its text and its request                                                                                                                                                                                                                                                                        | `OpenApiDocumentTest`, `BrunoCollectionTest`, `ApiTokenAbilitiesTest`                                                                                                                                            |
| 26  | A purchase passes an approval, "by invitation only", the limit of members and the end of a plan. It never passes the block of a removed person                                                                                                                                                                                                   | Each join, and the removal between the checkout and the payment                                                                                                                                                  |
| 27  | A sale of the instance is in no list of a community, and the other way round                                                                                                                                                                                                                                                                     | Two tables; a test of each list with both kinds                                                                                                                                                                  |
| 28  | A payment that is done gives what the person saw, or the money goes back                                                                                                                                                                                                                                                                         | A price, an offer, a limit and a plan that change, and a group that is deleted, between the checkout and the payment                                                                                             |
| 29  | An offer gives only groups of its own community, and its page names no space that its reader cannot see and no number of buyers                                                                                                                                                                                                                  | The keys of the database refuse the first; a scan of the page for each reader with a hidden space                                                                                                                |
| 30  | A purchase that becomes `ended` or `refunded` is ended at the provider, and this is tried until the provider said yes. A payment that arrives after it goes back                                                                                                                                                                                 | A payment that fails twice and works on day 10: the purchase goes on. On day 16: the money goes back. A refund by an admin: no renewal comes. A provider that does not answer for a day                          |
| 31  | The days of a late payment are given once in 12 months for one person and one offer                                                                                                                                                                                                                                                              | Late in March and in May: 14 days, then 2. Late again 13 months after the first: 14 days. The same with a new purchase of the offer. A bank debit that takes 8 days: never late, before and after a late payment |
| 32  | A membership that a purchase made ends with a full refund when the community is not open and nothing else holds the person                                                                                                                                                                                                                       | A private and an open community, each with and without a group for new members; a person with a reason by hand; a person with a second purchase                                                                  |
| 33  | "Free" to "Paid" gives the people who started the spaces of this program, and nothing of an offer                                                                                                                                                                                                                                                | An offer with a second group: the people who started do not get it                                                                                                                                               |
| 34  | One connection of a community sells at a time, and a purchase keeps its connection for its whole life                                                                                                                                                                                                                                            | A change to the other provider with an open payment page and with a subscription: the new sales go to the new one, the payment, the renewals and the refunds of before to the old one                            |

## 11. The slices

### 11.1 The order

**S** and **M** have the sizes of [section 12 of the programs design](../programs/design.md#12-the-slices). Each slice has its API, its tests, its documents, and the state line of this design.

| Slice                          | Size | Issue | What it gives                                                                                                                                     | Needs                                  |
| ------------------------------ | ---- | ----- | ------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------- |
| **F1, the switches**           | M    | #1908 | The enum, `Features::exists`, the middleware, `FeatureParts`, the block in the legal texts, `GET /features`, `programs`                           | -                                      |
| **G1, the reasons**            | M    | #1452 | The table with its note and the last change, the one writer, the kinds of today, the migration (4.6), who sees what, both exports                 | -                                      |
| **G2, the dates**              | M    | #1452 | `access:settle`, dates by hand, the length of an invitation and a link, the reminder, "Your access", the filter                                   | G1                                     |
| **T1, the storage**            | M    | #1909 | The two sizes, the sum, `Features::limit` with the limit of the instance, the page, the messages, the nightly comparison                          | F1                                     |
| **N1, one meaning of "offer"** | S    | #1915 | The link of a program gets the names `way_in_name`, `way_in_url` and `type: 'link'` (6.2)                                                         | -                                      |
| _The first community moves_    |      |       |                                                                                                                                                   |                                        |
| O1, the offers                 | M    | #869  | The seller, the offers, the prices, the check, the connections with one that sells, the provider for the tests, `SALES_BY`                        | F1, G2                                 |
| O2, the purchase               | M    | #869  | The checkout, the reading, the state, `PurchaseAccess`, the messages of a provider, the nightly reading, the payments                             | O1                                     |
| O3, "Your purchases"           | M    | #1901 | The page, cancel, withdraw, the emails, the leave and the end of an account                                                                       | O2                                     |
| O4, "Sales"                    | M    | #335  | The list, the refund, the end of a purchase, the removal of a person who bought, the delete of a community, `PaidPromise` (6.6, point 8), the log | O2                                     |
| O5, the places of an offer     | M    | #869  | The lock page, the program, the end of a free lesson, the public page, the way of a person without an account                                     | O2                                     |
| S1, Stripe                     | M    | #613  | The adapter, the guide, the test of the rights, the stop by the operator                                                                          | O3, O4                                 |
| O6, the codes                  | S    | #869  | 6.7                                                                                                                                               | S1                                     |
| C1, a place in a cohort        | S    | #1835 | `offer_cohorts`, `purchase_cohorts`, the place that a payment page holds (9.1)                                                                    | O2, and the first slice of the cohorts |
| F2, free or paid               | M    | #1912 | 6.6, without point 8                                                                                                                              | O4, O5                                 |
| Y1, PayPal                     | M    | #1900 | The adapter, with the tests of S1                                                                                                                 | S1                                     |
| P1, the plans                  | M    | #1910 | The file, `CommunityPlan`, the exemption, the plan by hand, "Plan", the commands and the routes of the operator                                   | F1, T1                                 |
| P2a-1, the gate, the programs  | M    | #1910 | `PlanGate` with its answer and its notice, and the programs. The kept plan works without an end until W2                                          | P1                                     |
| P2a-2, the live rooms          | M    | #1910 | An event that gets a room, a publication, a past event that moves to a new day, each opening, and what each reader of the event reads             | P2a-1                                  |
| P2a-3, a private community     | M    | #1910 | "Private", "by invitation", a new community on a plan without them, and the door of a public and open community                                   | P2a-1                                  |
| P2b-1, the spaces              | M    | #1910 | The limit of the spaces, the one of the storage under its lock, and `plans:check` with the communities that a file closes something for           | P2a-1                                  |
| P2b-2, the members, the team   | M    | #1910 | The two limits, in every way to join and to get a role                                                                                            | P2b-1                                  |
| P2b-3, the first file          | S    | #1910 | The messages about the members at 80 % and 100 %, and the guide: from here, an instance that people use can have plans                            | P2a-2, P2a-3, P2b-2                    |
| P2c, the list of communities   | M    | #1910 | `/communities`, with pictures of its own first                                                                                                    | P2a-3                                  |
| W1, to buy a plan              | M    | #1911 | `plan_purchases`, the packs, a larger and a smaller plan, the texts                                                                               | P2b-3, S1                              |
| W2, the end of a plan          | M    | #1911 | 5.5 day by day, with its messages and `takesNewMembers`                                                                                           | W1, O3                                 |
| A2, a system outside           | S    | #1907 | 6.7, point 8                                                                                                                                      | S1                                     |
| A1, affiliates                 | M    | #1907 | The program, the links, the shares, the list                                                                                                      | S1, A2                                 |

F1 to N1 come before the first community moves. All the others belong to the release 1.0, affiliates included. O3, O4 and O5 can be built side by side after O2. P1 and P2 need nothing of the sales, so they can come earlier. An operator who sells a plan before W2 is built has no end of it, so W1 and W2 go live together.

### 11.2 Why the base needs no second migration

F1, G1, G2, T1 and N1 come before the first community moves. After them, this is all that a later slice changes in how an access is stored:

| Later                               | What it adds                                                                                                                                                                                                    | What it does not touch                                              |
| ----------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------- |
| Purchases (O2)                      | A column `purchase_id`, null for every row of before, one more value of `kind`, and an index of its own. The index of 4.1 names its kinds, so it stays as it is. The check is added `NOT VALID`, then validated | No row changes. No reader changes: they read `access_group_members` |
| Cohorts (#1835)                     | A column `cohort_id`, the same way                                                                                                                                                                              | The same                                                            |
| An approval (#838)                  | Nothing: `new_member` and `manual`                                                                                                                                                                              | The same                                                            |
| A dispute, a late payment, a cancel | Nothing: a date and an end of a grant                                                                                                                                                                           | The same                                                            |
| Plans (P1)                          | Three columns of `communities`, null, and a table                                                                                                                                                               | No grant and no group: a plan gives no access                       |
| The limit of a plan (P2b-1, P2b-2)  | Another source for the number in `Features::limit`                                                                                                                                                              | The sum and its check                                               |
| Recordings (#1412)                  | Their table, as one more line of the sum                                                                                                                                                                        | The rows of today                                                   |
| A new switch                        | A name in the enum and its parts                                                                                                                                                                                | The stored data                                                     |

Five things are there from the start: the start of a grant (a cohort needs it), its note ("Kept: started while it was free" needs it), who changed it last, who ended it, and the full size of an image (a file of before could only be measured by reading it again).

## 12. The numbers and the prices of the plans

Decided on 2026-12-28 for the first instance with plans. The numbers are in the file of plans, never in the code, so an operator changes them without a new version. `deploy/plans.example.json` holds them as an example, and no instance has them by default. Prices are without tax.

1. **The free plan has no end date.** A community can stay on it for ever.
2. **There is no trial.** The free plan is the way to try, and a larger plan can be given by hand with a last day.
3. **The platform takes no fee**, on no plan and on no sale. The price of the plan is all that a community pays to the operator.

|                                                                              | Free | Standard                       | Plus      | Why this number                                                                                                                                                                             |
| ---------------------------------------------------------------------------- | ---- | ------------------------------ | --------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Members                                                                      | 500  | No limit                       | No limit  | Email is the real cost: 500 members with 4 emails a month are 2,000 emails, about EUR 1.50. Most communities stay far below                                                                 |
| Team (without the owner)                                                     | 3    | 10                             | 50        | It grows with the work of a community, not with its members. Comparable products give 2 to 13 places in a small plan and 5 to 20 in a middle one                                            |
| Spaces                                                                       | 10   | 30                             | 100       | A space costs nothing. It is the clearest sign of a community that grew. Comparable products: 20 to 100. The fixed ceiling is 200                                                           |
| Storage                                                                      | 2 GB | 200 GB                         | 500 GB    | About EUR 0.05 for 1 GB and month with the copies: EUR 0.10, 10 and 25 when it is full. 200 GB hold about 200 hours of recordings. Comparable products: 20 to 200 GB in the first paid plan |
| Programs, cohorts, rooms and recordings, payments, private, domain, branding | -    | yes                            | yes       | Decided. The rooms and their recordings are in the paid plans, because they are the one feature with a cost for each hour of use                                                            |
| Each month                                                                   | 0    | EUR 59                         | EUR 149   | Most comparable products ask USD 49 to 100 for the first plan of this kind, and several take 1 to 10 % of each sale on top. So this is at the low end, more so for a community that sells   |
| Each year                                                                    | 0    | EUR 590                        | EUR 1,490 | Two months free, the usual form                                                                                                                                                             |
| Pack: 10 more spaces                                                         | -    | EUR 10 a month, EUR 100 a year | The same  | Comparable products ask about USD 20                                                                                                                                                        |
| Pack: 100 GB more                                                            | -    | EUR 10 a month, EUR 100 a year | The same  | Twice the cost when it is full                                                                                                                                                              |

How the costs were computed, with public prices of 2026-12-27: object storage at about USD 0.02 for 1 GB and month, times 2.5 for the backups; a transactional email service at USD 0.50 to 0.90 for 1,000 emails. 4 emails for each member and month is an assumption, not a measure. With it, EUR 59 pays the emails of about 20,000 members and nothing else, so a slice of its own measures the emails of each community, before the first plan is sold (the delivery log names no community today). The cost of a room is not known before the measure of #1412, so the hours of rooms have no number here.

The prices of comparable products are the public prices of five hosted community products on 2026-12-27.

**For a self-hosted instance**: no file, no plans, no limits.

## 13. Choices

Decided here. The owner can overrule each one.

1. Reasons in their own table, and the row that everybody reads stays (4.1). Refused: more flags, which hold no date and no two purchases; one row for each reason that everybody reads, which changes each count and each reader.
2. "Remove" ends the reasons that people gave, and never a purchase or a rule (4.2).
3. The access of a subscription ends by its own date, not by a message (6.4). Refused: an access without an end that a message closes.
4. A purchase has no stored history of states that later code depends on. Its state is computed (6.4).
5. The storage is a sum, not a counter (5.1).
6. "No new sales" is one value of "who sells", not a setting of its own (3.3).
7. The switches and the plans are files of the deployment. Only "which community has which plan or exemption by hand" is data (5.3).
8. The end of a plan is one date and the plan of before (5.3, 5.5). Refused: a state for each step, with a job that moves it.
9. A purchase of a plan and a purchase of an offer are two tables with the same code for the states (5.6). Refused: the instance as a hidden community that sells, which mixes the lists of two sellers.
10. A withdrawal gives the money back without a manager (6.5).
11. A code lowers the first payment only (6.7).
12. A lesson does not move when a program becomes paid (6.6).
13. The seller types the price with tax, and every page shows it with tax.
14. The list of communities asks search engines not to list it until its first months showed how it is used.
15. No library for PayPal, because the text of its licence adds conditions beside the one of the platform. No Laravel Cashier, because it knows one key for a whole application.
16. Off means 404 from a middleware, and the routes stay registered, because the image caches them.

**Not in the first version, and why.** Each one attaches to a table of this design and changes none of the states.

| Left out                                                                | Why                                                                                          |
| ----------------------------------------------------------------------- | -------------------------------------------------------------------------------------------- |
| Gifts, payment in parts, a basket                                       | Decided                                                                                      |
| A free trial of an offer that then charges                              | A link with a length does it without a card. A charge that starts by itself needs more care  |
| A change between two offers with a computed difference                  | Cancel one, buy the other. The paid days stay                                                |
| A new price for the buyers of before                                    | It needs a new yes of each one                                                               |
| Several currencies in one offer, a price for each country               | One more number for each payment page                                                        |
| A connection with one press, a store as a seller of record              | The way to connect is stored. It comes when many communities connect                         |
| Events as a switch                                                      | 3.1, point 5                                                                                 |
| A waiting list for a full community                                     | Everybody who can invite reads that the community is full. A list needs the queue of #838    |
| A pack for the team                                                     | The packs are for spaces and storage. A community with a larger team takes the larger plan   |
| Progress that survives a leave                                          | The question before the leave says it. A purchase that is taken back starts the course again |
| Payouts to affiliates, affiliates of the instance                       | The platform never holds money; first see that communities use it                            |
| A refund in part, except at a removal or the delete of a community      | The seller does it at the provider, and the reading finds it                                 |
| Two connections that sell at the same time, with a choice for the buyer | 6.3, point 4. The tables are ready                                                           |
| A share of an affiliate as an amount                                    | A percentage is enough to begin                                                              |
| A paid event, a purchase for a group of people                          | #1413; one purchase has one person                                                           |
