# 0085. A program points at its steps and opens nothing

- Status: Accepted. Amended, not built yet, by [0091](0091-a-community-sells-through-an-offer-and-the-provider-is-read.md): paid access also comes from a purchase (the context), and a door for groups can be "people who buy it" (point 7). A program still opens nothing and has no price
- Date: 2026-12-25
- Amended: 2026-12-26, points 6 and 11 (#1881, [ADR 0086](0086-a-page-can-be-a-free-preview-by-its-own-reading-rule.md): a free lesson); point 11 (#1864: the undo of the last mark within one day, what moves the step that was open last, the order of the locks; #1865: the locks of every kind of item)
- Issue: #1835
- Design: [Programs and cohorts](../design/programs/design.md)
- Amends: [0083](0083-new-members-get-marked-access-groups-and-a-landing-space.md) (point 13: one more step on the card "Getting started", #1864) and [0014](0014-explicit-foreign-keys-instead-of-polymorphic-relations.md) (for `program_steps` only: its target columns are set to null with their target, with the check "at most one")

## Context

A community has courses, pages, events, resources and spaces. A new member sees all of them at once and does not know where to start. The owner decided on 2026-12-25 that a program guides them: an ordered path of stages and steps, with one next step at any time.

The design has to answer four questions. Where does a program live, when its steps are in many spaces? Does a program give access to its steps? Where is the progress stored, when a lesson has its own progress today ([ADR 0034](0034-course-progress-per-member.md)) and can be a step of several programs? What stays when the target of a step is deleted, often by a cascade of the database that no code sees?

One rule says who reads a space, `SpacePolicy::view` ([ADR 0025](0025-access-groups.md), [ADR 0041](0041-access-groups-open-space-groups.md), [ADR 0044](0044-public-spaces-for-visitors.md)), and paid access comes from access groups that the entitlements feed ([ADR 0047](0047-entitlement-rules-feed-access-groups.md)). A second way to open content would have to be checked in every place that reads content.

## Decision

### The object

1. A program is an object of a community, above the spaces (`programs`). It is not a type of space and it is not in a space. It has stages (`program_stages`), and a stage has steps (`program_steps`), in the order of `position`.
2. A step points at one target that exists: a space (a course is a space), a page (a lesson is a page of a course), an event, a community resource, or a web address. Nothing of the target is copied: its title, its text and its address are read live. A step can have its own title for the program.
3. One nullable foreign key per kind of target ([ADR 0014](0014-explicit-foreign-keys-instead-of-polymorphic-relations.md)). `kind` says which one, and it never changes. The finer words of the API and the screens (`course`, `lesson`) come from the type of the space.
4. The database checks that a program and its targets are of the same community: each key to a target holds the community, `(page_id, community_id)` to `pages (id, community_id)`. A step is in a stage of its own program by a key of the same form.
5. A deleted target sets its column to null (`ON DELETE SET NULL (page_id)`), and the step stays: "at most one" target in place of "exactly one". The members do not see such a step and it does not count. The managers see it as gone and repair it. A row is one step with one target: another target is a new row, so the date of a row says when the content of the step arrived.

### The access

6. A program opens nothing. Each read of a target asks the rule of the target, `SpacePolicy::view`, `PagePolicy::view` or `EventPolicy::view`, for that person at that moment. So a step to a free lesson is open for each member, and the step of its whole course stays closed. No policy of a space, a page, an event or a resource reads a program, a door or an enrolment.
7. The door of a program (`members` or `groups`) says who can start it. It is not an access to any target.
8. A step that a person cannot open is a line without its target: its place, its type, its minutes, "required" or "optional", and the words that the managers wrote for the program. The answer never holds the title, the address, the identifier or the state of the target, and never the reason. There are two exceptions, both known to this person already: what they did themselves, and the locked shape of a space that is shown locked to them ([ADR 0082](0082-a-space-for-access-groups-can-show-locked.md)). A closed step counts in the total, whatever happens to its target.
9. The people who manage the spaces write programs (`CommunityPolicy::manageSpaces`). They point only at what they can read. A program gives them no other read.

### The progress

10. The state of a step belongs to its target, so what is done once is done in every program. A lesson is done by its row of `lesson_progress`. A course is done when all its lessons are done now, and this is computed. A page, an event, a resource and a space are done by a mark of the person on the item, and a web address by a mark on its step (`program_marks`, exactly one item).
11. A member who starts a program has one row (`program_enrolments`): the start, the step and the lesson that were open last, and the day of the completion. A member marks a free lesson without a start (ADR 0086, point 8). For a person who reads a free lesson and not its course, a program is beside the lesson, and has a visit, only when the lesson itself is the step.
    - The completion is stored once, and a later change of the program or of a course does not take it away. One thing does: the person takes back the mark that completed the program, less than 24 hours after it. Without this, a wrong press on the last step could not be undone. Later, the mark goes and the day stays: the person completed the program then.
    - Only the redirect of "Continue" writes the step that was open last, and from slice S6 a visit of the page of a step. A mark does not, so to take a mark back gives the same next step as before it. A prefetch and a `HEAD` write nothing.
    - A start, a mark, "Continue" and a leave take their locks in one order: the community (`FOR KEY SHARE`), the person (`FOR NO KEY UPDATE`: the row of the membership, or the row of the account for the owner, who has no membership), the programs by their `id` (`FOR SHARE`), then the spaces, the pages, the events and the resources of the items, each by their `id` (`FOR KEY SHARE`). So the changes of one person come one after the other, two last marks at the same moment complete the program, an item that is deleted meanwhile is not marked, and a person who leaves the community leaves no row behind. The change starts again after a deadlock, 3 attempts in all: the end of an account and the delete of a space take their rows in another order.
    - A person who started a program can leave it whatever its state, also while it is a draft again. The other routes answer as for a program that does not exist, and so does the leave for everybody else.
12. Alone in a program, only the person reads their progress. No route, no resource and no export gives it for another account. A cohort changes this for its hosts, after a notice, in its own decision.

## Consequences

1. A new kind of target adds a column, a key and a value of `kind`, and its rule of reading in the one class that reads the steps.
2. `spaces`, `pages`, `events`, `community_resources` and `access_groups` get a unique index on `(id, community_id)`. It serves the keys of the programs only.
3. A page that moves to another space in a later feature needs no change in a program.
4. A person can start a program and find closed steps in it. The editor lists these steps before the publication, and the page of the program says what is not open.
5. A new way to read content never has to think about programs. A new list that shows steps goes through the class of the design (`ProgramPaths`), and never reads the targets by itself.
6. `Community::removeUser` deletes the enrolments and the marks, and the member export holds them.
7. Cohorts, their hosts, their spaces and their schedule get their own decision record, "A cohort is one run of a program, with its hosts and its spaces". Section 11 of the design shows that they need no change of this one.

## Alternatives considered

1. A program as a new type of space: its steps are in several spaces, and a space has one reading rule for all that it holds.
2. A program as a course with links in it: the lessons done, the marks and "next" would exist twice, and a course has one space and one access.
3. Copies of the lessons in the program: two texts to correct, and a lesson that a person did has to be done again.
4. A program that opens its steps for the people who started it: a second reading rule beside `SpacePolicy::view`, to check in the search, the exports, the live updates, the files and the notifications. The access groups give the same result with the rule that exists.
5. Refuse to publish a program that has a closed step: a program that shows what the next offer holds is a use that the owner wants.
6. A cascade that deletes the step with its target: the path gets shorter and nobody knows why.
7. A polymorphic target, or a JSON list of the steps: no foreign key, so a deleted target leaves a dead step.
8. The community of the targets checked by the actions only, as for the groups of ADR 0041: a program points at more kinds of items, from one save of a whole path, and a key costs one index.
9. A state per step and program: a lesson that was done in one program would be open in another.
