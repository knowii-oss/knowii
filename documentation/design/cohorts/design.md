# Cohorts design for the Knowii Platform (2027-01-01)

Status: Accepted (2027-01-01). Built: Co1, a cohort by the API (#2062), and Co2, the entry, with its pages (#2063). Built of Co3 (#2064): its server, with the messages, the closed steps and "Open these spaces". The pages of the host and the rest are not built. Tracking issue: #1835. Decision record: [ADR 0108](../../adr/0108-a-cohort-is-one-run-of-a-program-with-its-hosts-and-its-spaces.md). Extends section 11 of [Programs and cohorts](../programs/design.md).

A cohort is a group of people who do a program together. It has a start, a rhythm, live sessions, spaces of its own and an end. It works for 8 people and for 60, with one host or with several, in every community and on every self-hosted instance, also on one without live rooms.

What holds from before, and is not repeated here: the eight decisions in #1835, the program that opens nothing ([ADR 0085](../../adr/0085-a-program-points-at-its-steps-and-opens-nothing.md)), the reasons of an access ([ADR 0088](../../adr/0088-each-access-keeps-its-reasons-and-one-row-says-who-is-in-a-group.md)), the events (ADR 0053), the rooms and their replays (ADR 0092, 0095, 0096, 0104) and the levels and the budget of the messages (ADR 0084).

## 1. The ten answers

| Question                | Answer                                                                                                                                       | Why                                                                                                                                      |
| ----------------------- | -------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| 1. The person in week 3 | The page of the program is the one place. It shows the cohort above the path: the week, "Continue", the steps of this week, the next session | The person knows this page already. A page of the cohort beside it would be a second home with the same steps                            |
| 2. Behind, or late      | "Continue" goes to this week. What is left from before is one closed line with its time. No word and no message about it                     | The group meets on Thursday: who starts with week 1 never meets the group again                                                          |
| 3. The host alone       | One form makes the cohort, its spaces and its sessions. One page runs it. One action moves every date. The next cohort starts from this one  | Six sessions, two spaces and a group by hand are an evening of work, and the second time they are not done                               |
| 4. The entry            | Named people, or everybody who can start the program. One page with the notice, and a yes. No waiting list                                   | Access groups and buyers come by the door that the program has. A waiting list promises something that nobody keeps when the cohort runs |
| 5. The end              | By the date. People keep all to read, the spaces close for writing, and a space for former members can open                                  | The end is a moment of the group. The program of the person goes on                                                                      |
| 6. Results              | One text for each stage, and one answer of a host. Only the person and the hosts read it                                                     | It is the part of a cohort that a person cannot get alone. Everything else can be a post                                                 |
| 7. Sessions             | Events in a space of the cohort. Their replays open for the people of the cohort only                                                        | No new object, and "who can open this event" in the notice of a recording stays true                                                     |
| 8. Spaces               | Made with the cohort: one to talk, one for the sessions, a chat when the host wants it                                                       | A space that had other readers before is not a space of the cohort                                                                       |
| 9. Numbers              | At most 7 queries more on the page of the program, a fixed number for the host, at most 5 emails in a week                                   | Section 10                                                                                                                               |
| 10. The first version   | Three slices, then a community runs a cohort. Seven more, each useful alone                                                                  | Section 14. One slice of 1,700 lines cannot hold it, and this says so                                                                    |

## 2. The words

| Word                     | Meaning                                                                                                |
| ------------------------ | ------------------------------------------------------------------------------------------------------ |
| Cohort                   | One run of a program with a group of people. In a text to people, its name comes first: "January 2027" |
| Host of a cohort         | A member who leads it. Never "host" alone in the documentation: an event has a host too                |
| Place                    | A seat that is kept for a named person who did not say yes yet                                         |
| The people of a cohort   | The persons who said yes, without the hosts                                                            |
| Plan                     | The week of each step. It never locks a step                                                           |
| This week, earlier weeks | Weeks of 7 days from the first day, in the time zone of the cohort                                     |
| Former member            | A person who was in the cohort on its last day                                                         |

Never in a text of the product: late, behind, missed, overdue, absent, failed, "catch up". A test reads the words of the cohorts for them.

A cohort has three stored states: `draft` (only the managers and its hosts see it), `open` (people can enter) and `closed` (nobody new). A draft cannot be closed, and nothing goes back to a draft. A cohort is made and opened for a published program only. "Starts on", "Running" and "Ended" come from the dates. It ended when its last day is over in its time zone.

## 3. The person

### 3.1 One home

`/community/{c}/program/{p}` stays the page of the program. For a person in a cohort it shows, from the top:

1. The title and the outcome of the program.
2. **The cohort**: its name, "Week 3 of 6", the dates of the week.
3. **"Continue"**, the one main action, with the name and the time of the step.
4. The steps of this week, with their marks.
5. The next session: the time in the zone of the person, the answer, "I come to all of them" while one has no "I come", "Add all to my calendar".
6. "From the earlier weeks", closed, only when something is left.
7. "People, spaces and replays", closed.
8. The whole path, as today. Each stage says its weeks. "Everything is open. The weeks are a plan, not a lock."

Which cohort: the one that runs, else the next one, else the last one that ended. When two are possible, the one with the latest entry. `/community/{c}/program/{p}/cohort/{slug}` shows a given one, so a former cohort stays reachable. Before the yes, the same address is the page of the entry (section 5.2). There is no entry "Cohorts" in the navigation. The spaces of the cohort are in the navigation like every space that the person can open, under the name of the cohort.

| Place                                | What changes                                                                                                                                                                                                                                      |
| ------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Home card                            | The running program, with one line more: "January 2027, week 3 of 6", and the next session. Still one card for all programs. While the cohort runs it has no "2 of 12 steps done": beside "week 3 of 6" it is a mark for a person who had a pause |
| Home card, with a kept place         | "Ben keeps a place for you", the name, the first day, "See what it is". It comes before the card of a running program, until the person answers or the entry ends                                                                                 |
| Dashboard and "Your programs"        | The same line in the row of the program                                                                                                                                                                                                           |
| "Getting started"                    | Nothing. The entry makes the enrolment, so its step about programs is done                                                                                                                                                                        |
| Page of the program, not in a cohort | An open cohort that the person can enter: name, dates, hosts, "See what it is". It is the main action, and "Start alone, at your own pace" stays beside it                                                                                        |

### 3.2 "Continue" in a cohort

While a cohort runs and has a plan, `ProgramNext` looks in this order, and takes the first required step that is a candidate (4.3: open for the person, not done, and possible now):

1. the step that the person opened last, when it is a step of this week;
2. this week, in the order of the path;
3. the earlier weeks, in the order of the path;
4. the weeks that come.

Without a plan, before the first day, after the end and alone, the rule of the programs design (4.3) holds as it is. The bar beside a step goes to the next step of the path, as today: a person who works through an earlier week is not sent away from it. The server and the page use one rule each, with one shared list of test cases.

This changes one thing of 4.3 for a cohort: a step that was opened three weeks ago is not the next one any more.

### 3.3 A pause, and a late entry

Both read the same page: this week first, and one closed line, "From the earlier weeks: 2 steps, 25 min, and the last replay". Open, it says: "You can go on with this week without them. Everything stays open, also after the cohort."

Rules:

1. The line counts required steps with a week before this one, not done and open for the person. It has the replay of the last session when there is one.
2. A person who enters in week 3 gets the same line. Nothing says "new" or "late" to the others.
3. No message, no badge and no count says that somebody did not come or did not do a step. The reminder of a session goes to the people who said "I come", as for every event.
4. A step that was added to the program after the first day has no week. It has the mark "New", it is not required for the people of this cohort, and it does not count in "7 of 9" for the host.

### 3.4 Before the start

"It starts on Monday 4 January." The spaces are open from the entry, so the main action is "Say hello" when the cohort has a space to talk. Each step is open, and "Open the first step" is beside it.

## 4. The host

### 4.1 Make

"New cohort" is on the page of the program, for who can manage the program. One page, in this order:

| Part          | Fields                                                                                                     | Given                                                                                                       |
| ------------- | ---------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------- |
| When          | Name, first day, weeks, time zone                                                                          | The month of the first day, next Monday, 6, the zone of the host                                            |
| Live sessions | On or off, weekday, time, length, where (the live room, another address, "I say it later"), "We record it" | On, 60 minutes, the live room when the instance has one                                                     |
| Spaces        | Talk, Live sessions, Chat                                                                                  | The first two                                                                                               |
| People        | Places (empty: no limit), who can enter, named people, hosts                                               | The places that the live room has beside the hosts (11), else no limit. Named people, the maker as the host |

1. The page says the result while the host types: the last day, and "6 sessions: Thursday 7 January, 18:00, then each week until 11 February".
2. The steps are spread over the weeks in the order of the path, the same number in each week, the rest in the first weeks.
3. Three checks, which stop nothing. Steps that the cohort does not open: "4 of the 12 steps are closed for some people", with "Open Note basics for this cohort" (6.3). A live room that is smaller than the places. Sessions when the rooms are not free, with the next free times.
4. "Make the cohort" writes a draft in one transaction: the cohort, its group, its spaces, the sessions, the plan and the kept places. Nobody gets a message. When one part is refused, nothing is made, and the page keeps every word.
5. "Open the cohort" asks first and says who gets a message: "The 3 people whom you named get a message and an email now."

### 4.2 Run

One page for the hosts at the address of the cohort. Its main action is "Write to everybody".

| Part   | What it shows                                                                                     |
| ------ | ------------------------------------------------------------------------------------------------- |
| Now    | The next session and its answers. "A word from you could help". The results that wait             |
| People | Each person with "3 of 6" planned steps, in the order of the names. The kept places. "Add people" |
| Dates  | The weeks with their sessions and steps. "Put a free week in". Change one week                    |
| More   | The spaces, the hosts, the settings, the end                                                      |

1. **"A word from you could help"** names the people who did no planned step of the last full week, and entered before it. It says: "You do not know why: ask, do not guess." Nobody is in it before the end of week 1. A person who did those steps is not in it, whatever is left from before.
2. A press on a person shows the steps until this week with their marks, the later ones that are done, and the results that they sent. Not the day of a mark, a quiz, a last visit, or a tick that they did not send.
3. **"Write to everybody"** makes a post in the space to talk. Each person gets one line and one email, and the answers stay under the post. At most 2 in 7 days for a cohort: the third is a post without the message, and the window says so before.
4. **"Put a free week in"** moves everything after a week: the sessions, the plan and the last day, in one transaction. The host picks the week after which the free week comes, and the window counts: "3 sessions and 6 steps move." Each person gets one message, not one for each session. The same action moves a cohort that did not start.
5. A session keeps its clock time in the zone of the cohort when the clocks change. `EventTimes::daysLaterInZone` does this already.
6. A session that fits in no free room is named before the move. The host moves without it and gives it another time or address.

### 4.3 The next one

"Make the next cohort from this one" opens the form with the same weeks, plan, sessions, hosts, places, way of entry and names of the spaces, with a new first day on the same weekday. The form asks the day and the people. Everything else is one short list, "As in January 2027", with "Change the rest". It copies no person, no post, no event of its own and no answer. The plan is matched by step: a step that left the program is not there, and a new step gets the last week of its stage.

## 5. The entry

### 5.1 Who

| `entry` | Who can enter                                                                                           | What others see                                                                |
| ------- | ------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------ |
| `named` | The people with a kept place                                                                            | Nothing. The address answers 404                                               |
| `door`  | Who can start the program (its door, [programs design](../programs/design.md), 7), and the named people | The name, the dates, the hosts and the free places, on the page of the program |

1. **A purchase** gives a kept place, like a name (#1916). The person reads the notice after the payment. A purchase of an access group comes in by the door.
2. **To ask for a place** comes with the requests of #838, in its queue and with its words. Until then a person writes to the host.
3. `entry_until` is the last day of the entry by the door: 7 days after the first day at first. A named person can enter until the last day of the cohort. `closed` stops both, and an editor can change it back.
4. **Full**: kept places and people together. The page says "All 12 places are taken." There is no waiting list. A kept place does not expire: the host sees it, and takes it back with one press. The person gets no message about it. The same place, kept again, is the same message: one line and one email.
5. A person from an older cohort is a person like the others.
6. To name a person who is not in the community: invite them first. An invitation with a place comes later.

### 5.2 The page with the notice

It says the outcome, the dates, the time for each week, the sessions in the zone of the person, the hosts by name, and the number of places. Then **"Who sees what you do"**:

> - **The hosts of this cohort** see which steps of this program you did, also before today. No other member sees them.
> - **They do not see** when you did a step, your quizzes, the pages that you open, or anything from other programs.
> - **The people of this cohort** and the people who manage the programs of this community see your name, your username and your picture, and that you are in it, also after its last day.
> - **The hosts stop seeing your steps** when you leave the cohort, when a host takes you out, and 30 days after its last day.
> - **When you leave** you are not in the list of its people any more. Until 30 days after its last day, the hosts still see that you left or that a host took you out, and on which day.
> - **The hosts and the days** can change later. The page of the cohort always shows the ones of now.

The server has the text (`CohortNotice`), and the page shows what the API gives. Each number of the text keeps its words for ever.

"Yes, I take my place", "Not now" and, for a kept place, "No, thank you". Below: "You can also do the program alone: then only you see your progress."

1. "No, thank you" gives the place back. The host reads "No, thank you", and no reason is asked. The person can enter again when the host names them again. They read that on the page, and get at most one line and one email about a place in the same cohort in 14 days.
2. The results (Co10) are not in the text of number 1. The text has a number, and the number is stored with the yes. The API gives a key with the text, and the yes sends it back. The key has the number, the hosts, the two days and the time zone: when one of them changed since the person read it, the yes is refused with `notice_changed` and the cohort of now. Another name, other places and another entry change nothing that the text says. A text that lets hosts read more needs a new yes: until then the hosts read what the older text says. The form of a result says at the field who reads it, so the results need no new yes.
3. When a host comes during the cohort, the people get a line: "Dana Novak is a host of January 2027 now, and sees which steps of its program you did." The same host who goes and comes back is one line and one email in 14 days. The names of the hosts are always on the page.

### 5.3 The transaction of an entry

In this order, the same for the yes of a person, the yes after a purchase and a new yes of a person who left:

1. Lock the community (shared), the account, the cohort `FOR UPDATE`, then the membership: the order of section 9.
2. Refuse when it is a draft, ended or closed, when the person is one of its hosts, or when the key of the notice is not the one of now.
3. Without a kept place: refuse when it is not `door`, when its entry is over, when the person was taken out, when `ProgramPolicy::start` refuses, or when the places are taken. `CohortSeat` has these rules, for the page and for the yes.
4. Write the row of `cohort_members`, and delete the kept place.
5. Give the reason `cohort` through `AccessGroupMemberships`, with the start now and no end.
6. Make the enrolment when there is none. The door of the program is not asked for a named person: the host let them in, also when the program is archived. It is asked at the entry only: a person who loses the group of the door later stays in the cohort.

Two people and one place: the second waits for the lock and reads "All places are taken". A second press of the same person answers with the same row.

## 6. Spaces, sessions and the group

### 6.1 The group

A cohort owns one access group. It is in no list of groups, no form of a space, no invite link, no rule, no import and no export: one scope, `AccessGroup::ofPeople()`, takes it out, and the writers refuse it with `cohort_group`. Only the actions of the cohorts change its members. A host is in the group too, with a reason of the same kind.

1. The group takes the reason `cohort` of its own cohort only, and no other group takes that reason. `AccessGroupMemberships::give` checks both under the lock of the group.
2. A save of the groups of a space or of a space group keeps the group of a cohort that is there. The form does not show it, so its absence in a request says nothing.
3. The group does not count for the limit of the groups of a community, and a new member never gets it.
4. The address of the group is a 404 for a read. A person who can manage the groups and tries to change it gets the 409 with its words.

### 6.2 The spaces

1. They are made with the cohort, in a space group with its name, with the visibility of groups, and for its group only. The form of such a space does not offer another group, and `cohort_spaces` says to which cohort it belongs.
2. Nobody else sees them: not in the navigation, the search, the feed or the list of spaces. The owner and the admins can open every space of the community, as today. Moderators who are not its hosts cannot.
3. A host has the rights of a moderator in these spaces, on what members write. A host does not act on the team or on another host. Reports go to the queue of the team, as today.
4. A space that exists is not taken into a cohort. Its former readers would stay in its history, and the next cohort would read it.
5. The member list of the community says nothing about cohorts. The people of a cohort see each other on its page, also when they are not in that list: the notice says it.

### 6.3 Closed steps

"Open these spaces for this cohort" adds the group of the cohort to the closed spaces that the program points at. Only who can manage the access groups can do it, and the others read whom to ask. These spaces are not in `cohort_spaces`: they do not close at the end, and they stay readable for its people. A delete of the cohort takes the group away, and so this access.

Who lets a person in gives only what they can open themself: a person who cannot open one of these spaces names no host, keeps no place, and opens neither the cohort nor its door (`cohort_spaces`).

### 6.4 The sessions

1. A session is an event in the events space of the cohort, with a row in `cohort_events`. The batch makes ordinary events, so #1443 is not needed. At most 52.
2. They are published at once, in a space that nobody reads yet, so the slots of the live rooms are booked together or not at all. No message `event_new` goes out for the events of a batch. The place, the first day and the page say it.
3. Each host of the cohort can change a session, open its room, record it and care for its replay. `EventTeam` learns this one rule.
4. "I come to all of them" writes the answer for each session that comes and has room. Each can be changed.
5. "Add all to my calendar" gives one file with an entry for each session. An address in it is there under the same rule as in the file of one event.
6. **Replays**: who can open the event can watch. These are the people of this cohort, its hosts, the owner and the admins. The next cohort does not get them. "Take me out of this replay" works as in every event (ADR 0104). After the end of the cohort it still works.
7. **Small groups** are the ones of the session (#2046). Groups that stay for the whole cohort are not in the first versions.
8. **A live room holds 12 people** when the operator changed nothing, so 11 and a host. The form says it, and offers another address or each session two times. The platform does not hide that a cohort of 60 needs another address or a larger room.
9. Without live rooms, the form offers the address and "I say it later". Nothing else changes.

## 7. The end, and who leaves

| What happens                   | The rule                                                                                                                                                                                                                                             |
| ------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| The last day is over           | The spaces are to read: no post, comment, reaction, chat message or event, for everybody. The replays, the search and the files stay. The spaces leave the navigation and are on the page of the program                                             |
| The program of the person      | Goes on. "The cohort is over. Your program goes on." "Continue" is the rule of a person alone                                                                                                                                                        |
| 30 days later                  | The hosts read no progress and no results any more                                                                                                                                                                                                   |
| What comes next                | The space for former members, when there is one, and "What comes next" of the program                                                                                                                                                                |
| "End it today"                 | The last day is today. Sessions that come are cancelled, and the window counts them                                                                                                                                                                  |
| "Make it longer"               | A later last day, also after the end, when the plan has cohorts. The spaces open again                                                                                                                                                               |
| A person leaves                | The access ends, the hosts read nothing from this moment, the place is free. The marks, the results and the enrolment stay with the person, and what they wrote stays with their name. "Left" stays readable for the hosts for 30 days after the end |
| A person is taken out          | The same. They cannot enter again alone: a host names them. They get one message, without a reason                                                                                                                                                   |
| A person leaves the community  | `removeUser` deletes their rows of cohorts, but for "taken out": a new join is no way around it. The hosts do not read the name any more. The reasons end as today                                                                                   |
| A person deletes the account   | Every row goes with the account. The hosts see one person fewer                                                                                                                                                                                      |
| A refund (#1916)               | The place ends. The hosts read "left", never why                                                                                                                                                                                                     |
| A host leaves or is taken away | The row and the access go. The sessions of this host go to another host of the cohort, else the managers read "January 2027 has no host" on the page of the program. Nothing stops                                                                   |
| The program                    | It cannot be deleted or go back to a draft while it has a cohort, in any state. It can be archived. So a program with a cohort is never a draft                                                                                                      |
| The cohort is deleted          | By who can manage the program. The people lose the access, and the spaces stay for the owner and the admins, or go with it: the question asks                                                                                                        |

**The space for former members** is an ordinary space. The host opens one of the spaces of the community for the group of this cohort, with the action of 6.3. Nothing is made, and nobody is added later by itself: each cohort is opened one time. "Make the next one" remembers the choice and proposes it at the end.

The last day cannot be before the last session. An end date of the access (#1452) is off, and not in the first versions.

## 8. Results and feedback

1. One result for a person and a stage: a text of at most 4,000 characters, with links. No files: a person links a page or a file that they have. A program with one stage uses it, with the outcome of the program as its title.
2. One answer of a host, of the same length. Each can be changed, and the other reads the last text.
3. The person and the hosts of the cohort read it. The owner and the admins do not, when they are no host. It is in no search, no feed and no count.
4. "Show it in Talk" opens a new post with the text in it. The person sends it or not.
5. A person who sends nothing reads no word about it. The tick "I have the result" stays what it is, and the hosts do not see it.
6. A result stays with the person after a leave and after the end. The hosts do not read it then.

## 9. The tables

Made and tried on PostgreSQL 18 with the tables of today: each rule in the last column was tried with a row that breaks it.

| Table               | Columns                                                                                                                                                                                                                                                                                        | Keys and indexes                                                                                                                                                                                                                                                         | Rules                                                                                                   |
| ------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------- |
| `cohorts`           | `id`, `cuid`, `community_id`, `program_id`, `title` (100), `slug` (128), `state` (16, `draft`), `entry` (16, `named`), `starts_on` date, `ends_on` date, `entry_until` date null, `time_zone` (64), `places` integer null, `space_group_id` null, `opened_at` null, `created_at`, `updated_at` | Unique `cuid`, `(id, community_id)`, `(id, program_id)`, `(program_id, slug)`. Index `(community_id, ends_on)`, and `starts_on` where the state is not `draft`. `(program_id, community_id)` to `programs`, no action. The community cascades. `space_group_id` set null | `state` and `entry` are known words. `ends_on >= starts_on`. `places` from 1 to 500                     |
| `cohort_hosts`      | `cohort_id`, `community_id`, `user_id`, `added_at`                                                                                                                                                                                                                                             | Primary `(cohort_id, user_id)`. Index `(user_id, community_id)`                                                                                                                                                                                                          | At most 10, in the action                                                                               |
| `cohort_places`     | `id`, `cohort_id`, `community_id`, `user_id`, `given_by_id` null, `given_at`, `declined_at` null                                                                                                                                                                                               | Unique `(cohort_id, user_id)`. Index `(user_id, community_id)`, and `given_by_id` where it is there                                                                                                                                                                      | #1916 adds `purchase_id`                                                                                |
| `cohort_members`    | `id`, `cohort_id`, `community_id`, `user_id`, `notice_at`, `notice_version` smallint, `entered_at`, `ended_at` null, `end_reason` (16) null                                                                                                                                                    | Unique `(cohort_id, user_id)`. Index `(user_id, community_id)`, and `ended_at` where it is there                                                                                                                                                                         | `notice_at` is not null. `end_reason` is `left` or `taken_out`, and is there exactly when `ended_at` is |
| `cohort_spaces`     | `space_id`, `cohort_id`, `community_id`                                                                                                                                                                                                                                                        | Primary `space_id`. Index `cohort_id`                                                                                                                                                                                                                                    | A space is in one cohort at most                                                                        |
| `cohort_events`     | `event_id`, `cohort_id`, `community_id`                                                                                                                                                                                                                                                        | Primary `event_id`. Index `cohort_id`                                                                                                                                                                                                                                    | An event is in one cohort at most                                                                       |
| `cohort_step_dates` | `cohort_id`, `program_step_id`, `program_id`, `planned_on` date                                                                                                                                                                                                                                | Primary `(cohort_id, program_step_id)`. Index `program_step_id`. `(cohort_id, program_id)` to `cohorts`, `(program_step_id, program_id)` to `program_steps`, both cascade                                                                                                | The step is one of this program. `planned_on` is the first day of a week of the cohort                  |
| `cohort_messages`   | `id`, `cohort_id`, `community_id`, `post_id`, `sent_by_id` null, `sent_at`                                                                                                                                                                                                                     | Unique `post_id`. Index `(cohort_id, sent_at)`, and `sent_by_id` where it is there                                                                                                                                                                                       | At most 2 in 7 days, under the lock of the cohort                                                       |
| `cohort_results`    | `id`, `cuid`, `cohort_id`, `community_id`, `user_id`, `program_id`, `program_stage_id`, `text`, `sent_at`, `feedback` null, `feedback_by_id` null, `feedback_at` null                                                                                                                          | Unique `cuid`, `(cohort_id, user_id, program_stage_id)`. Index `user_id`, `program_stage_id`, and `feedback_by_id` where it is there                                                                                                                                     | The stage is one of this program. A feedback has its date                                               |

Columns on tables of today:

| Table                 | Column                                                                          | Rule                                                                                                                                                             |
| --------------------- | ------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `access_groups`       | `cohort_id` null, unique, `(cohort_id, community_id)` to `cohorts`, cascade     | One group for a cohort                                                                                                                                           |
| `access_group_grants` | `cohort_id` null, to `cohorts`, cascade. The kind `cohort` in the check         | `kind = 'cohort'` exactly when `cohort_id` is there. Both checks are added `NOT VALID` and validated after that, so the table is not locked for its whole length |
| `access_group_grants` | Unique `(cohort_id, user_id)` where `ended_at` is null and `cohort_id` is there | One open reason of a cohort for a person                                                                                                                         |

Every key of a person cascades with the account, except `given_by_id`, `sent_by_id` and `feedback_by_id` (set null). Every other key goes to the cohort or the community with both columns and cascades. A delete of the community works with cohorts in it: tried.

Order of the locks: community, program, account, cohort, membership, group, room slots. An action that changes many people takes the accounts in the order of their ids.

## 10. The numbers

Measured on the machine of the builder, with PostgreSQL 18, 30 cohorts of 60 people, 40 steps and 48,000 marks. The times say that nothing grows, and not how fast a server is.

| What                              | Queries                                                                                                                                                        | Measured                                                          |
| --------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------- |
| Page of the program, in a cohort  | At most 7 more than the 19 of today: the cohort and its kept place, the hosts, the people, the plan, the sessions with the answer, the spaces, the last replay | The cohort of a person 0.1 ms, the plan 0.1 ms                    |
| Home card and dashboard           | 2 more: the cohorts of the person, and the next session of each in one query                                                                                   |                                                                   |
| Page of the host                  | At most 26, the same for 8 and for 60 people                                                                                                                   | The 2,400 pairs of a person and a step: one query, 60 rows, 23 ms |
| An entry                          | The count of the places is one query, under the lock                                                                                                           | 0.1 ms                                                            |
| Free week, 52 sessions, 60 people | One statement for the plan, one for each session, and the messages in one batch on a queue                                                                     | Not measured                                                      |

One class, `CohortProgress`, makes the count of the host in SQL. It starts from `cohort_members` with an open row, so who did not say yes, and who left, cannot be in an answer. It gives nothing 30 days after the end. No other class reads the progress of another person, and a test of the architecture holds this. Each budget has a test with 8 and with 60 people.

**Emails.** A week has at most 7 for a person, and one of them is kept for the summary.

| A week with                          | From the cohort              | Left for the rest |
| ------------------------------------ | ---------------------------- | ----------------- |
| One session, one message of the host | 2 reminders and 1 message: 3 | 3                 |
| Two sessions, one message            | 5                            | 1                 |
| Two sessions, two messages           | 6                            | 0                 |

When the budget is used, the line in the application is there and the email is not. The form says it from three sessions a week on: "People get at most 7 emails in a week. Not every reminder comes by email."

## 11. Who can do what

`manage` is `ProgramPolicy::manage` (owner, admins, and moderators who can manage spaces). "Host" is a row in `cohort_hosts` and the membership. One new class, `CohortPolicy`.

| Action                                        | Owner, admin       | Moderator with `manage` | Host                                | Person in it | Other member                |
| --------------------------------------------- | ------------------ | ----------------------- | ----------------------------------- | ------------ | --------------------------- |
| Make, copy, delete a cohort. Name the hosts   | Yes                | Yes                     | No                                  | No           | No                          |
| See a draft                                   | Yes                | Yes                     | Yes                                 | No           | No                          |
| Change, open, close, move, end                | Yes                | Yes                     | Yes                                 | No           | No                          |
| Keep and take back a place, take a person out | Yes                | Yes                     | Yes                                 | No           | No                          |
| See who is in it                              | Yes                | Yes                     | Yes                                 | Yes          | No                          |
| Read the steps and the results of a person    | No, only as a host | No, only as a host      | Yes, until 30 days after the end    | Their own    | No                          |
| Write to everybody                            | No, only as a host | No, only as a host      | Yes                                 | No           | No                          |
| Write in its spaces                           | Yes                | No                      | Yes                                 | Yes          | No                          |
| Moderate its spaces                           | Yes                | No                      | What members write                  | No           | No                          |
| Open a closed space for it                    | Yes                | No                      | No                                  | No           | No                          |
| See it on the page of the program             | Yes                | Yes                     | Yes                                 | Yes          | When it is open with `door` |
| Enter                                         | By the entry       | By the entry            | No: a host is not one of its people |              | By the entry                |

After the end, "Write in its spaces" is no for everybody, the owner too. Who manages the program and is no host sees the people and not their steps: the notice names the hosts.

**The end of the writing** is one question, `SpacePolicy::isToRead`, asked by `contribute`, and by the comment, the reaction, the chat and the answer to an event, which ask `view` today. A list of routes in a test names each way to write in a space.

**Plans**: the feature `cohorts` is asked when a cohort is made, copied or opened. One that is open goes on after a change of the plan, with everything in it, **to the last day that it had**. Without the plan, a cohort that was opened gets no later last day and no more days in all, also by another first day, and one that is over does not run again. An earlier last day, a shorter entry and another name stay possible. The last day that it had is the stored one: after an earlier day, the day of before is a later one. A draft gets any days, because its opening asks the plan. There is no limit on the number of cohorts.

## 12. The API

Under `/api/v1/communities/{community}/programs/{program}/cohorts`, with the scopes of the programs for a token. A token of a person never gets the progress of other people: these routes need the session of a host.

| Route                                                                                              | What                                                                                                                      | Slice |
| -------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- | ----- |
| `GET /`, `POST /`                                                                                  | The cohorts that the person can see. Make one                                                                             | Co1   |
| `GET`, `PATCH`, `DELETE /{cohort}`                                                                 | One cohort. From Co4, `DELETE` takes `spaces`: `keep` or `delete`                                                         | Co1   |
| `POST /{cohort}/open`, `/close`                                                                    | The state                                                                                                                 | Co1   |
| `PUT /{cohort}/hosts`                                                                              | The hosts                                                                                                                 | Co1   |
| `GET /{cohort}/people`, `POST /{cohort}/places`, `DELETE /{cohort}/places/{user}`                  | Who is in it, the kept places. `state` of the people: `in`, `kept` or `ended`                                             | Co2   |
| `POST /{cohort}/entry` with `notice_key`, `DELETE /{cohort}/entry`, `POST /{cohort}/place/decline` | Yes, leave, "No, thank you"                                                                                               | Co2   |
| `DELETE /{cohort}/people/{user}`                                                                   | Take out                                                                                                                  | Co2   |
| `GET /api/v1/user/cohorts`                                                                         | The cohorts of the person in all their communities, and the kept places without an answer: for the home and the dashboard | Co2   |
| `GET /{cohort}/check`, `POST /{cohort}/open-spaces`                                                | Closed steps                                                                                                              | Co3   |
| `POST /{cohort}/sessions`, `POST /{cohort}/sessions/answer`, `GET /{cohort}/calendar`              | The batch, "all of them", the file                                                                                        | Co5   |
| `PUT /{cohort}/plan`                                                                               | The week of each step                                                                                                     | Co6   |
| `GET /{cohort}/progress`, `GET /{cohort}/progress/{user}`                                          | For the hosts                                                                                                             | Co7   |
| `POST /{cohort}/messages`, `POST /{cohort}/move` (`from_week`, `days`, `dry_run`)                  | Write to everybody, move                                                                                                  | Co8   |
| `PUT /{cohort}/stages/{stage}/result`, `PUT /{cohort}/people/{user}/stages/{stage}/feedback`       | Results                                                                                                                   | Co10  |

Refusals, each with its words: 404 for who may not know of it, 403 `plan_required`, `not_available`, 409 `cohort_full`, `cohort_closed`, `cohort_entry_over`, `cohort_named`, `taken_out`, `not_in_cohort` (there is nobody to take out), `cohort_spaces`, `program_door`, `cohort_ended`, `cohort_draft`, `cohort_no_host`, `cohort_changed` (with the cohort of now), `cohort_group`, `is_host`, `notice_changed` (with the new text), `program_not_published`, `program_has_cohorts`, 422 `errors.places` for fewer places than people and kept places, `last_day_before_session`, `too_many_messages`, `rooms_not_free` (with the free times).

`PATCH`, `plan` and `move` take `version_at`, the `updated_at` that the page knows. Two hosts at the same time: the second reads what the first one changed. Each change makes `updated_at` at least one second later, so two changes in one second are two versions. Without `version_at`, a request replaces what is stored.

The days of a cohort: at most 731 in all. Without `time_zone`, a new cohort takes the zone of the person who makes it. Without `entry_until`, the entry by the door ends 7 days after the first day, and it moves with the first day. It is never after the last day. Null means the last day. Without `hosts`, the person who makes the cohort is its host. A cohort has 1 to 10 hosts when somebody names them, and can lose the last one when this person leaves.

Live changes: a cohort with `door` uses the message of the programs that exists. Everything else goes to the private channel of each person in the cohort and of each host, with the cuid and no name. A page reads again what it may see. The channel of the community never says that a cohort with `named` exists.

The yes, the leave and the "No, thank you" need `programs:write` from a token: a yes lets other people read what the person does, so a token that only reads does not say it. A block between two people changes nothing in the lists of a cohort, as in the member list.

## 13. The messages and the personal data

### 13.1 The messages

| Kind               | To                                                                | When                                                                                                                   | Level | Email                                                                                    |
| ------------------ | ----------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------- | ----- | ---------------------------------------------------------------------------------------- |
| `cohort_place`     | The named person. The line can come without a name                | The cohort opens, or the name is added to an open one. One time in 14 days                                             | 1     | Yes                                                                                      |
| `cohort_starts`    | The people                                                        | 08:00 in their zone, the day before. Not for who said "I come" to a session in the next 48 hours: the reminder says it | 1     | Yes                                                                                      |
| `cohort_message`   | The people                                                        | The host writes to everybody                                                                                           | 1     | Yes                                                                                      |
| `cohort_changed`   | The people                                                        | Moved, longer, ended early or cancelled. One for each action                                                           | 1     | Yes, outside of the budget when a session in the next 7 days changes, as `event_changed` |
| `cohort_host`      | The people                                                        | A host comes after the entry of the first person. It cannot be turned off. One time in 14 days for the same host       | 1     | In the budget                                                                            |
| `cohort_result`    | The hosts, in one line for the cohort. The person, for the answer | A result, an answer                                                                                                    | 2     | In the summary                                                                           |
| `cohort_taken_out` | The person                                                        | Taken out                                                                                                              | 1     | No                                                                                       |
| `cohort_no_host`   | Who manages the program                                           | The last host is gone                                                                                                  | 1     | Yes                                                                                      |

There is no weekly message that the platform writes by itself, and none about a person who did not come or did not do something. A person can turn off the emails of cohorts in one group of their settings, and gets the lines in the application. A mute of the space "Talk" does not mute `cohort_message`, and the setting says so.

### 13.2 The personal data

| Data                                         | Who reads it                                                          | Until                                                                            |
| -------------------------------------------- | --------------------------------------------------------------------- | -------------------------------------------------------------------------------- |
| Being in a cohort                            | Its people, its hosts, who manages the program                        | The leave. After the end, with the cohort                                        |
| The yes: its date and the number of the text | The person, in the export                                             | As the row                                                                       |
| `left`, `taken_out` and the date             | The hosts, and the person in the export                               | 30 days after the end of the cohort, then the row is deleted                     |
| A kept place and "No, thank you"             | The hosts and who manages. The person, when the cohort is not a draft | 30 days after the end, then deleted                                              |
| The steps done                               | The hosts                                                             | The leave, or 30 days after the end. The marks stay with the person              |
| A result and its answer                      | The person and the hosts                                              | For the hosts as above. For the person until they delete it, or with the account |

`retention:prune` deletes these rows each night. The export of a person has their cohorts, the yes and the results. The export of a community has the cohorts and their people, and no progress and no results.

**Words for the privacy policy**, in the template and behind `{{#feature cohorts}}`: "When you enter a cohort, its hosts see which steps of its program you did and the results that you send, until you leave it or until 30 days after its last day. You say yes to this before you enter. We keep the date of your yes." The slice Co2 adds it, and Co10 adds the results.

## 14. The slices

An estimate counts the code with its tests. **No slice of 1,700 lines lets a community run a cohort.** The smallest whole is about 4,600 lines, and it is the first three tickets. After Co3 a host makes the spaces and the events with the tools of today, and the cohort gives the people, the notice and the access.

| Slice                                 | What a person gets                                                                                                        | Lines | Needs         |
| ------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- | ----- | ------------- |
| Co1, a cohort by the API              | Make, change, open and close a cohort with its hosts, its group and the reason `cohort`                                   | 1,600 |               |
| Co2, the entry                        | The kept place, the page with the notice, the yes, the home card, the week on the page of the program, leave and take out | 1,700 | Co1           |
| Co3, the host                         | The form without sessions and spaces, the page with "People", "Open these spaces", the message about a place              | 1,300 | Co2           |
| **A community runs its first cohort** |                                                                                                                           |       |               |
| Co4, spaces of their own              | Made with the cohort, moderated by the hosts, to read after the end                                                       | 1,600 | Co3           |
| Co5, the sessions                     | The batch, the hosts of a session, "I come to all of them", one calendar file, the next session                           | 1,600 | Co4           |
| Co6, the weeks                        | The plan, "This week", "From the earlier weeks", "Continue"                                                               | 1,500 | Co3           |
| Co7, who needs a word                 | The steps of each person for the hosts                                                                                    | 1,000 | Co6           |
| Co8, write and move                   | "Write to everybody", "Put a free week in", the start and the changes                                                     | 1,500 | Co4, Co5, Co6 |
| Co9, the end and the next one         | The page after the end, end today, longer, the former members, the next cohort from this one                              | 1,400 | Co8           |
| Co10, results                         | A result for each stage, and the answer                                                                                   | 1,600 | Co7           |
| #1916, a place with a purchase        | `offer_cohorts`, `purchase_cohorts`                                                                                       |       | Co2           |

Co1 alone is useful for an instance that makes its cohorts from another tool. Before Co4 the spaces do not close at the end, and the page of the host says it. Before Co7 the notice says what the hosts will see, and they see it only later: a yes before is a yes to the same text.

**Not in any slice**: a waiting list, a request for a place (#838), an invitation with a place, groups that stay for the whole cohort, a partner, a list of who came, points and ranks, certificates, a file as a result, several answers to a result, a step that opens by date (#1441), a program without weeks, a template of a cohort apart from "the next one", messages that are planned for later, an end date of the access.

## 15. The hard cases, each with a test

| Case                                                    | What happens                                                                                                                 |
| ------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------- |
| Two people and the last place                           | One row. The second reads "All places are taken"                                                                             |
| A yes in the second in which the host closes the entry  | The lock decides. Never a person in the group without a row, or the reverse                                                  |
| The notice changed while the page was open              | 409 with the new text. No row                                                                                                |
| The fewer places                                        | Not under the number of people and kept places: 422 with the number                                                          |
| A person with a mark from before the entry              | The host reads it: the notice says "also before today"                                                                       |
| A person is in two cohorts of one program               | Each has its page, its group and its hosts. The marks are the same                                                           |
| A host is taken away while their page is open           | The next request answers 404, the live connection ends with the access                                                       |
| A host enters as a person, or a person becomes a host   | Refused with `is_host`. A person who becomes a host leaves the people first, in the same transaction, and the window says so |
| The clocks change in week 5                             | The session stays at 18:00 in the zone of the cohort. A person in a zone without the change reads another time               |
| The person is in Auckland, the cohort in Brussels       | The week follows the cohort, the time of a session follows the person                                                        |
| A step of week 2 leaves the program                     | Its row of the plan goes with it. Nobody has less than before                                                                |
| A step moves to another stage                           | It keeps its week. A page that comes back as a new row has no week: "New"                                                    |
| A step is closed for one person                         | It counts in no number of this person. The host reads "closed for this person"                                               |
| The program changes its door                            | People who are in stay. Who was not in reads the new door                                                                    |
| The plan of the community ends in week 3                | The cohort runs to its end. A new one is refused                                                                             |
| The account of the only host is suspended               | The access and the rights stop at once, and who manages gets `cohort_no_host`                                                |
| A session has answers, and the host puts a free week in | The answers stay, as for an event that moves today. The one message says the new days and leads to the answers               |
| The rooms are not free for one of six sessions          | Nothing is made. The page names the session and the free times                                                               |
| The last day is made earlier than the last session      | 422, with the session                                                                                                        |
| The cohort ends while somebody writes                   | The post is refused with the words, and the text stays in the field                                                          |
| A block between two people of a cohort                  | It changes nothing in the lists of the cohort, as in the member list. In the spaces, a block does what it does everywhere    |
| Two hosts change the dates                              | The second reads what changed                                                                                                |
| A cohort of 60 in a community of 60                     | The batch of 60 places is one action and one job for the messages                                                            |

## 16. What the readings changed

The builder went through the prototype five times, each time with another role and another task. **These were not five real people.** The builder knew where each thing is, so the readings find words and steps that do not fit, and not what a person does not find. The first real cohort after Co3 is the real test.

| Role and task                                                                                | What was found                                                                                                                                                                                                                 | What changed                                                                                                                                                         |
| -------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1. A person who comes back in week 3 after two weeks, on a phone, with 20 minutes: what now? | One press from the home to this week, one more to the step. But the home said "2 of 12 steps done" under "week 3 of 6". The next step stood two times, one under the other. "I come to all of them" stood there after "I come" | No count on the home card while the cohort runs. The line "Next" only when the next step is not in the list below it. The button goes away when it has nothing to do |
| 2. A person who does not like to be watched, with the keyboard only: do I say yes?           | The notice did not answer two questions: do they see **when** I did it, and does the owner see it too?                                                                                                                         | "They do not see when you did a step", and "Nobody else does"                                                                                                        |
| 3. A host who is alone, on a phone: a cohort for January in some minutes                     | The form opened with a warning about the live room, for a number that the host did not write. The time zone could not be changed. The choice to record was missing. After "Open Note basics" the focus was lost                | 11 places at first, the time zone and "Record them" in the form, the focus goes to the line that says that it is done                                                |
| 4. The same host in week 3: who needs me, and there is no session next week                  | The window of a person had the steps of weeks 4 to 6 as "not done". The free week was after this week only. The limit of two messages was said after the first one                                                             | The steps until this week. The host picks the week. The window says the limit before                                                                                 |
| 5. A person at the end with 8 of 12 steps, then the host who wants the next cohort           | "You sent no result here" at each stage. "The weeks are a plan" after the last week. "You only choose the day", and then a form of 2,300 px                                                                                    | Nothing about a result that was not sent. The line about the weeks only while they run. The form of the next cohort asks the day and the people                      |

Checked with a browser after the changes: each screen at 360 px (dark) and 1280 px (light), with no error and no page that is wider than the screen. The entry was done with the keyboard from the home to the yes, and the focus goes to the title of each new page.

## 17. What this design changes elsewhere

1. [Programs design](../programs/design.md), section 11: the tables, the states of a person, the notice and the order of the build point here. Three things are new there: kept places have a table of their own, the hosts stop reading 30 days after the end, and a result is a text without a file.
2. Programs design, 4.3: "Continue" follows the week while a cohort runs (3.2).
3. Access, plans and sales, 9.1: a purchase gives a kept place, and the reason starts with the yes. Nothing else changes.
4. Rooms design, 17: "More hosts come with the cohorts" is Co5.
