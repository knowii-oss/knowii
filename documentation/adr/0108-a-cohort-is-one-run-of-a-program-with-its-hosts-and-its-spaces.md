# 0108. A cohort is one run of a program, with its hosts and its spaces

- Status: Accepted. Built: a cohort by the API (#2062), the entry with its pages (#2063), and by the API the messages, the closed steps and their spaces (#2064). The pages of the host and the spaces of a cohort are not built yet
- Date: 2027-01-01
- Issue: #1835
- Amends: [ADR 0042](0042-notifications.md) and [ADR 0084](0084-the-rules-of-the-notification-email.md), with three kinds of messages and one group of emails (#2064)
- Extends: [ADR 0085](0085-a-program-points-at-its-steps-and-opens-nothing.md), points 8 and 12, and [ADR 0088](0088-each-access-keeps-its-reasons-and-one-row-says-who-is-in-a-group.md), point 1
- Design: [Cohorts](../design/cohorts/design.md)

## Context

A program serves one person alone. A host wants to do it with a group: with a start, live sessions, spaces that only this group reads, and an end. The host also wants to see who needs help. Until now only the person reads their progress.

Each part exists already: the program, the access groups with their reasons, the spaces, the events with their rooms and replays. What is missing is the object that holds them together for one group and for some weeks.

## Decision

1. **A cohort is one run of a program, and not a copy of it.** It holds dates, people, hosts, spaces, sessions and a plan. Its people do the program with its newest content, with the one enrolment and the marks that they have alone.
2. **It opens its spaces through one access group of its own.** Only the cohort changes who is in this group, each time with a reason of the kind `cohort`. `SpacePolicy::view` stays the one reading rule and does not learn the word.
3. **Every person in a cohort said yes to the notice.** The row of a person has the date and the number of the text, and cannot exist without them. A place that is kept for somebody is another row, in another table, and opens nothing.
4. **The hosts of a cohort, and nobody else, read the steps and the results of its people.** Not the owner and the admins as such. They read them from the yes until the person leaves, or until 30 days after the last day. One class answers, and it starts from the row with the yes.
5. **A host has rights on one cohort only**: its people, its dates, its sessions and the moderation of its spaces. The program, its groups and who is a host stay with the managers.
6. **The plan is a week for each step, and never a lock.** While a cohort runs, "Continue" goes to the step of this week first.
7. **A cohort ends by its date.** Its people keep all of it to read. Nobody writes in its spaces any more. The program of each person goes on.
8. **The page of the program is the home of the person in a cohort.** There is no second home and no entry of its own in the navigation.
9. **No message says that a person did not come or did not do something.** The host can see who did no step of the last week, and writes as a person.
10. **A program with cohorts is not deleted.** The cohorts go first, or the community.

## Consequences

1. Every list of access groups leaves the groups of the cohorts out, through one scope, and every writer of groups refuses them.
2. The comments, the reactions, the chat and the answers of an event ask today if the person can read the space. They ask now also if the space is to read only.
3. The replays of a cohort open for its people only. The next cohort makes its own.
4. The notice has a number. A text that lets the hosts read more needs a new yes from each person.
5. `ProgramNext` has a second order, for a cohort that runs, on the server and in the page.
6. The policy on privacy gets a sentence on the hosts of a cohort.

## Alternatives considered

1. **A copy of the program for each cohort**: each cohort could have its own steps. But a repaired lesson is repaired in one copy, and a person has two progresses.
2. **A group that the managers make, and a tag on it**: nothing new to build. But then an invite link or a rule could put a person in without the notice.
3. **One table for the people and the kept places, with a state**: one table less. But the date of the notice could be null, and each reading of the progress would have to remember the state.
4. **The owner and the admins read the progress too.** They can name themselves a host in one press, and then the people read their name. This is the honest way to the same page.
5. **A page for the cohort beside the page of the program**: the same steps in two places, and the question which one to open.
6. **Steps that open week by week**: a person who has time on Sunday could not go on. The locks by date stay a matter of the course (#1441).
7. **"Continue" goes on where the person stopped, also three weeks ago**: right for a person alone. In a cohort the person would come to the session with another subject.
8. **A waiting list**: it asks for an order, a message, an answer and an end for each free place, for a cohort that runs for six weeks. A kept place that the host takes back does most of it.
9. **The progress for the hosts only when the person shares it, step by step**: more control, and the person in week 3 has one more thing to do. One clear yes at the start, and an end.
