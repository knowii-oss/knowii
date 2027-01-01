# Programs and cohorts design for the Knowii Platform (2026-12-25)

Status: Accepted (2026-12-25). Built: slice 1, a program by the API (#1861), slice 2, the page of a program and the catalog (#1862), slice 3, the small editor (#1863), slice 4, start and "Continue" (#1864), slice 6, the program beside the step (#1866), slice 5, every kind of step and several stages with their results (#1865), slice 7, the check, the door and its link (#1867), and slice 8, "Your programs" and "What comes next" (#1868). Tracking issue: #1835. Decision record: [ADR 0085](../../adr/0085-a-program-points-at-its-steps-and-opens-nothing.md). Cohorts have their own [design](../cohorts/design.md) and [ADR 0108](../../adr/0108-a-cohort-is-one-run-of-a-program-with-its-hosts-and-its-spaces.md): not built.

A program is a guided path through what a community already has: an outcome, some stages, and in each stage a few steps that point at a course, a lesson, a page, an event, a resource, a space or a link. The first version serves one person: the member who does not know where to start. They open one page, they see the path, and there is always one next step.

Sections 1 to 10 are complete and ready to build. Section 11 has the model of cohorts and rooms only: the [design of the cohorts](../cohorts/design.md) has the rest, and decides where the two differ.

Two parts have their own design, [Free preview, and "Join" from a link](free-preview.md) (accepted 2026-12-26; built): some lessons that a person can try without access (#1881), and the way from a link to a program into an open community (#1883). A line that starts with "With the free preview" or "With #1883" below says what they change here.

Decided by the owner, and respected here:

1. The first version serves the member who does not know where to start. The managers get only the tools that this page needs. Cohorts come second.
2. A program is an object of a community, above the spaces. Its steps point at what exists. Nothing is copied. A lesson done once is done everywhere.
3. A program has stages, and a stage has steps. A stage has a short text and one result that proves it is done. Only the required steps count. A program with one stage shows no stage title.
4. Two doors: every member, or the members of access groups. A person outside the groups sees the page with its stages, and the link of the managers when there is one. The platform sold nothing when this was decided. The owner decided on 2026-12-27 that a community can sell: a door for groups can then be "people who buy it", and the program still has no price ([Access, plans and sales](../access-plans-sales/design.md), 6.6, approved and not built).
5. A cohort is one run of a program, with the newest content. When it ends, its people keep all of it to read, and its spaces close for new posts.
6. The live sessions of a cohort happen in rooms inside the platform (#1412). The order of the build is programs, rooms, cohorts.
7. The bar is a world class experience. The scope gets smaller before the quality gets lower.
8. Alone in a program, only the person reads their progress. In a cohort, its hosts read it too, after a clear notice. The managers see counts for each step, without names, above a minimum number of people.
9. A step can ask for a result, with the feedback of a host: built with the cohorts. The first version has the tick "I have the result".
10. The links between programs ("Start here", "What comes next") are advice, never a lock.

Every other point is decided here and listed in section 14.

## 1. Facts about `main` at `6b6b0456`

1. `SpacePolicy::view` is the one reading rule (`app/Policies/SpacePolicy.php:30`). `EventPolicy::view` adds the drafts (`app/Policies/EventPolicy.php:29`), and `viewReplay` keeps the replay for the members (line 104).
2. `NotificationAccess::viewableSpaces` asks this rule for every space of a community with a fixed number of queries (`app/Support/NotificationAccess.php:56`, `app/Support/CommunityRoles.php:38`).
3. A space without access is hidden, or shown locked to the members for whom `SpacePolicy::viewLocked` passes (line 105). They see `LockedSpaceResource` and the lock screen, and the space with its lock in the navigation ([ADR 0082](../../adr/0082-a-space-for-access-groups-can-show-locked.md)).
4. A lesson is a page of a course space, and a section is a page too (`pages.kind`). A page, an event and a resource never move to another space: only create actions and the duplicate of an event write `space_id` (`app/Actions/Pages/CreatePage.php:58`, `app/Actions/Events/CreateEvent.php:82`, `app/Actions/Events/DuplicateEvent.php:52`, `app/Actions/Resources/CreateCommunityResource.php:100`). The type of a space never changes. A slug stays after a rename.
5. `pages`, `events`, `community_resources` and `spaces` each have a `community_id` that is never null. "Past" comes from `ends_at` (`app/Models/Event.php:216`). A page has no draft state.
6. `DeleteSpace` deletes the row of the space, and the database deletes its content by cascade, without Eloquent events (`app/Actions/Spaces/DeleteSpace.php:30`).
7. The progress of a course is one row per lesson done, `lesson_progress` ([ADR 0034](../../adr/0034-course-progress-per-member.md)). `TrackLessonProgress` refuses a page that is not a lesson, and a passed quiz goes through it (`app/Actions/Quizzes/AttemptQuiz.php:75`). A lesson that arrives later opens a course that was done again.
8. The answers to an event are deleted 90 days after it (`config/retention.php:44`), so an answer cannot say that a step is done.
9. `Community::removeUser` deletes what a membership left behind, table by table (`app/Models/Community.php:436`).
10. The outline of a course is a column from 1600 px and a disclosure below (`apps/knowii/src/Components/SpacePages/CourseOutline.tsx:10`). "Next" marks the lesson as done first (`apps/knowii/src/Pages/SpacePages/Show.tsx:159`). The lesson page and the shell load parts of the page again after a live event and after a new connection.
11. The breakpoints are `lg` 1280, `xg` 1600 and `xl` 1920 px (`apps/knowii/src/styles.css:98`).
12. The community shell has links for the members above the spaces (`apps/knowii/src/Components/Spaces/CommunityShell.tsx:174`). `tests/Unit/SpaceNavigationCallersTest.php` lists every caller of `SpaceTree::forNavigation`.
13. A person who joins lands on the page that they came from, else on the landing space, else on the community home, and has a card "Getting started" on the home and on the dashboard. Its steps are computed in one place (`App\Support\GettingStarted::steps`), and they tick by themselves ([ADR 0083](../../adr/0083-new-members-get-marked-access-groups-and-a-landing-space.md)).
14. `CommunityPolicy::manageSpaces` is for the owner, the admins and the moderators with `manage_spaces`, off by default (`app/Policies/CommunityPolicy.php:62`).
15. A saved copy of a page counts its reading time at 200 words a minute (`app/Models/ResourceCapture.php:103`).
16. There is no search in the content of the platform (#123), and no service worker.
17. [ADR 0014](../../adr/0014-explicit-foreign-keys-instead-of-polymorphic-relations.md) asks for one nullable foreign key per kind of item, exactly one set. [ADR 0081](../../adr/0081-a-report-opens-a-moderation-case-per-item.md) has the one exception today, "at most one".
18. The database is PostgreSQL 18 everywhere ([ADR 0008](../../adr/0008-postgresql-only.md)). The tables of section 3 were built on the full schema, with rows, in a transaction that was rolled back: the refusals and the deletions gave the results of 3.6.

## 2. Words, and the rule

| Word on the screen   | Meaning                                                                      |
| -------------------- | ---------------------------------------------------------------------------- |
| Program              | A path to one outcome                                                        |
| Stage                | A part of a program, with one result that proves it is done                  |
| Step                 | One thing to do or to read: it points at something that exists               |
| Start here           | The mark on the programs for the people who do not know where to start       |
| Start this program   | The button that puts a program in "Your programs"                            |
| Continue             | The one button that leads to the next step                                   |
| What comes next      | The programs that the managers advise after this one                         |
| I have the result    | The tick on a stage                                                          |
| Not open for you yet | A step that the person cannot open, whatever the reason                      |
| Cohort, Host         | One run of a program with a group of people; the member who leads it (later) |

The code uses the same words. The row of a member who started a program is an enrolment in the code only. "Journey", "module" and "curriculum" are not words of the interface or of the code.

**A program points at things. It never opens them.**

1. Every read of a target asks its own rule: `EventPolicy::view` for an event, `SpacePolicy::view` for the rest. No code reads "is in the program" as a right to read.
2. The door says who can start a program. It gives no group, no space and no lesson.
3. The title, the text and the address of a target are read live.
4. The state of a step comes from its target, never from the program.
5. The server decides what a person sees of a step (section 5.2).
6. A member opens any open step in any order.

With the free preview, a page and a lesson get a reading rule of their own, `PagePolicy::view`: the rule of the space, or the mark "Free preview" on the page ([ADR 0086](../../adr/0086-a-page-can-be-a-free-preview-by-its-own-reading-rule.md)). Point 1 then asks this rule for a page. The rule "it never opens them" stays: the mark is on the lesson, not on the step.

## 3. The data model

Every table has `id`, `cuid`, `created_at` and `updated_at`, except where a line says "no cuid". The value lists of the checks are literals in the migrations. Constraints on tables that exist are added as in `2026_12_20_100000_create_space_lock_screens.php`. The last column of a table says the slice that brings the column.

**The same community, by the database.** Each foreign key to a target holds the community too: `(page_id, community_id)` to `pages (id, community_id)`. The same way, a step belongs to a stage of its own program. The tables that are pointed at get a unique `(id, community_id)`: `pages` in S1, `spaces`, `events` and `community_resources` in S5, `access_groups` in S7.

### 3.1 `programs`

| Column           | Type          | Rule                                                                                       | Slice |
| ---------------- | ------------- | ------------------------------------------------------------------------------------------ | ----- |
| `community_id`   | bigint        | Not null, to `communities`, cascade. Unique `(id, community_id)`                           | S1    |
| `title`          | varchar(100)  | Not null, 3 to 100 characters, one line                                                    | S1    |
| `slug`           | varchar(128)  | Not null, unique `(community_id, slug)`. It never changes                                  | S1    |
| `emoji`          | varchar(16)   | Null. The rule of the emoji of a space                                                     | S1    |
| `outcome`        | varchar(200)  | Null in a draft. One line: what the person has at the end. The screen writes "At the end:" | S1    |
| `description`    | varchar(1000) | Null. Several lines of plain text                                                          | S1    |
| `state`          | varchar(16)   | `draft`, `published` or `archived` (check), `draft` by default                             | S1    |
| `position`       | integer       | Not null: the order in the catalog                                                         | S1    |
| `version`        | integer       | Not null, 1 by default, one more at each change of the program, its path or its state      | S1    |
| `published_at`   | timestamp     | Null while the program was never published                                                 | S1    |
| `start_here_for` | varchar(160)  | Null: not marked "Start here". Else the line that says for whom ("You are new to notes")   | S4    |
| `door`           | varchar(16)   | `members` or `groups` (check), `members` by default                                        | S7    |
| `way_in_name`    | varchar(80)   | Null. The words of the link                                                                | S7    |
| `way_in_url`     | varchar(2048) | Null. `http` or `https` (`RULE_WEB_ADDRESS`)                                               | S7    |

Checks: `state = 'draft' OR (outcome IS NOT NULL AND published_at IS NOT NULL)`, and `(way_in_name IS NULL) = (way_in_url IS NULL)`.

### 3.2 `program_stages` (S1, several from S5)

`community_id` and `program_id`, `(program_id, community_id)` to `programs`, cascade. Unique `(id, program_id)` and `(id, community_id)`. `position`. `title` varchar(100), null while there is one stage: a save of one stage keeps no title. `text` varchar(500), null, several lines: why this stage. `result` varchar(200), null, one line: what the person has when the stage is done. With several stages, a published program has a title and a result in each of them, and a required step (S5). A save names a stage by its `cuid`: the stage keeps its row, and the marks on its result stay, whatever its place. A stage without `cuid` is new, and one that the save does not name goes.

### 3.3 `program_steps`

| Column                                          | Rule                                                                                                              | Slice |
| ----------------------------------------------- | ----------------------------------------------------------------------------------------------------------------- | ----- |
| `community_id`, `program_id`                    | Not null. `(program_id, community_id)` to `programs`, cascade. Unique `(id, program_id)` and `(id, community_id)` | S1    |
| `program_stage_id`                              | Not null. `(program_stage_id, program_id)` to `program_stages (id, program_id)`, cascade                          | S1    |
| `position`                                      | Not null: the place in the stage                                                                                  | S1    |
| `kind`                                          | `page` or `link` (check); `space`, `event` and `resource` from S5. It never changes                               | S1    |
| `page_id`                                       | Null. With the community, to `pages`, `ON DELETE SET NULL (page_id)`                                              | S1    |
| `url`                                           | varchar(2048), null. `http` or `https`                                                                            | S1    |
| `space_id`, `event_id`, `community_resource_id` | Null. With the community, to their table, `ON DELETE SET NULL` of the one column                                  | S5    |
| `title`                                         | varchar(120). Null: the title of the target. A link has one always                                                | S1    |
| `minutes`                                       | smallint, null, or 1 to 1440 (check)                                                                              | S1    |
| `required`                                      | Not null, true by default                                                                                         | S1    |
| `only_if`                                       | varchar(160), null: the line of an optional step, "Only if you use a tablet"                                      | S1    |

Checks: at most one target column is set; each target column is null unless `kind` is its kind; `(url IS NOT NULL) = (kind = 'link')`; `kind <> 'link' OR title IS NOT NULL`; `only_if IS NULL OR NOT required`. Unique `(program_id, <target column>)` for each target but the address. An index on each target column.

**One kind per table of targets.** A course is a space of the type `course`, and a lesson is a page of it. The API and the screens give the finer word in `type`: `course`, `lesson`, `page`, `event`, `resource`, `space` or `link`.

**The rules that the save checks** (422), because a constraint cannot see them:

1. A page is not a section heading. A link space is not a target: its address is a step of kind `link`.
2. A lesson is not a step when its course is a step of the same program. It would count twice, and have two places.
3. A new target is one that the caller can read (5.1). With a token, one that the token can read too: each kind has its own ability.
4. A program has 20 whole courses at most: the numbers of a course come from all its lessons.

**A row is one step with one target.** A change of target makes a new row in the same place. The words, the minutes, the order, the stage and "required" keep the row, and so does the correction of the address of a link. The save removes the rows that go before it adds the new ones, in one transaction, so two steps can exchange their targets. This keeps `created_at` true: it says when the content of the step arrived.

**A step that is gone.** When the target is deleted, the step stays with no target: "at most one" in place of "exactly one", and ADR 0085 amends ADR 0014 for this table. A step that is not a link and has no target is gone. Members do not see it. Managers see it in its place, and choose another target or remove it.

### 3.4 `program_enrolments` (S4, no cuid)

| Column                       | Rule                                                                                                                           |
| ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------ |
| `user_id`                    | Not null, to `users`, cascade                                                                                                  |
| `community_id`, `program_id` | Not null. The key to `programs` with the community, cascade. Unique `(user_id, program_id)`                                    |
| `started_at`                 | Not null                                                                                                                       |
| `last_step_id`               | Null. `(last_step_id, program_id)` to `program_steps (id, program_id)`, `ON DELETE SET NULL (last_step_id)`                    |
| `last_page_id`               | Null. The lesson that was open last in a course step (S5). With the community, to `pages`, `ON DELETE SET NULL (last_page_id)` |
| `last_activity_at`           | Not null: the order of "Your programs"                                                                                         |
| `completed_at`               | Null. Written once                                                                                                             |

Indexes on `(community_id, user_id)`, `(user_id, last_activity_at)` and `program_id`.

### 3.5 `program_marks`, `access_group_program`, `program_links`

- **`program_marks`** (S4, no cuid): what a member marked as done beside the lessons. `user_id`, `community_id`, `marked_at`, and exactly one of `page_id`, `program_step_id` (a link), and from S5 `program_stage_id` ("I have the result"), `space_id`, `event_id`, `community_resource_id`. Each key holds the community and cascades. Unique `(user_id, <column>)` for each. A mark belongs to the item, so a page that is in two programs is done in both. A lesson has no mark: `lesson_progress` is the one place for it. The action holds this rule, and a test reads every writer of the table.
- **`access_group_program`** (S7, no cuid, no timestamps): the groups of the door. `community_id`, `program_id`, `access_group_id`, both keys with the community, cascade. Unique `(program_id, access_group_id)`.
- **`program_links`** (S8, no cuid): "What comes next". `community_id`, `program_id`, `next_program_id`, `position`, `for_whom` varchar(160) not null. Both keys with the community, cascade. Unique `(program_id, next_program_id)`. Check: a program is not next to itself. A circle is allowed: no code follows the links by itself.

### 3.6 What happens when something changes

| Change                                                | The step, for the members                                                         | The managers                                                                                                       | What the member did                                                                            |
| ----------------------------------------------------- | --------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------- |
| The target is renamed                                 | The new title                                                                     | -                                                                                                                  | Kept                                                                                           |
| The space changes its access or its space group       | Open, or "Not open for you yet", by the new rule                                  | The check says for whom it is closed                                                                               | Kept                                                                                           |
| The event is a draft, or goes back to draft           | Not shown, does not count                                                         | "The event "Read it aloud" is a draft: members do not see this step." A closed step for the ones who cannot see it | Kept                                                                                           |
| The event is cancelled, or is over without a replay   | "Cancelled" or "Over". An open step does not count until a replay is there        | The check says it, with the title of the event                                                                     | Kept                                                                                           |
| A course gets a lesson                                | Open again. "1 new lesson" when every older lesson is done                        | -                                                                                                                  | A completed program stays completed                                                            |
| A course loses its last lesson                        | Does not count                                                                    | "The course "Note basics" has no lesson, so this step does not count."                                             | -                                                                                              |
| The target is deleted                                 | Not shown, does not count                                                         | Gone, in its place, until they repair it                                                                           | The progress on the item goes with it                                                          |
| A step is removed, or its stage                       | Not shown                                                                         | The editor asks what happens to the steps of a stage before it removes it: they stay by default                    | The mark on an item stays. The marks on a link and on a result go                              |
| A step is added, or has a new target                  | "New", for a person who started before and did not do it                          | -                                                                                                                  | A completed program stays completed                                                            |
| The last group of the door is deleted                 | Nobody new can start. "This program is not open for you yet."                     | "No group can start this program.", in the editor and the catalog. The delete of a group names its programs        | People who started go on                                                                       |
| The program is archived                               | Not in the catalog. The page says "This program is not kept up to date any more." | "Publish again"                                                                                                    | People who started go on                                                                       |
| The program is deleted                                | A missing page                                                                    | A question first                                                                                                   | The enrolment goes, with the marks on items that no other program holds. The lessons done stay |
| The member loses a group of the door                  | They keep the program. Each step follows its own space                            | -                                                                                                                  | Kept                                                                                           |
| The member leaves, is removed, or deletes the account | As a person outside                                                               | -                                                                                                                  | Everything goes (`Community::removeUser`, the cascades)                                        |

## 4. Done, the count, and "Continue"

### 4.1 When a step is done

| Type                                | Done when                                                                                                           |
| ----------------------------------- | ------------------------------------------------------------------------------------------------------------------- |
| `lesson`                            | It has a row in `lesson_progress`: marked from anywhere, or its quiz passed                                         |
| `course`                            | Every lesson is done now, and there is at least one. Computed. It has no mark of its own                            |
| `page`, `resource`, `space`, `link` | The person marked it                                                                                                |
| `event`                             | The person marked it, from its start on: they were there, or watched the replay. Knowii does not record who attends |

Three ways to mark, for a person who started the program:

1. **On the step.** "Mark as done" at the end of its page (S6), and at its number on the page of the program, for every open step but a course. The same place takes it back.
2. **"Next".** For a lesson, a page and a resource it marks the step and goes on, and its text says so: "Done, next: Your first ten notes". For an event and a space it never marks.
3. **"I know this already"**, on a stage. After one question that says how many ("Mark 5 steps as done?", with several stages "Mark 5 steps of this stage as done?"), one request marks every required step of the stage that is open, and every lesson of its courses. It leaves out the optional steps and the events that did not start. "5 steps marked as done." and "Undo" take the place of the button until the person leaves the page. It shows from two such steps on: one step has its number to press.

To open a step never marks it. To take a mark away asks for one thing: that it is the person's own. It works without an enrolment, and when the step is closed.

### 4.2 What counts

One class gives one total for one reader, and every number on every screen comes from it: the line of facts, "5 of 12 steps done", "Step 4 of 12".

1. A step counts when it is required and it is shown: its target exists, and its event is not a draft. A person who writes the programs and cannot see the draft has a closed step there (point 3), on the page of the program and where they follow it.
2. A step that is open for the reader and that they did not do does not count while it cannot be done: a cancelled event, an event that is over without a replay, a course without a lesson.
3. A step that is closed for the reader always counts. Its target decides nothing, so the total tells nothing about it, also not by a number that changes. The program is not complete with such a step. The page says how many are closed: a path with holes that are not named would promise too much.
4. A mark never makes the progress go back: a step that the person did counts, also when its event is cancelled or over since. So an event that is over without a replay counts only for a person who marked it: "Were you there?"

One table holds every case, for a required step. The tests of the count, of the completion, of "Continue" (4.3) and of "Next" (6.3) read it from one file, `apps/knowii/src/Components/Programs/step-cases.json`, and a test compares that file with this table.

| The step                                     | Shown | Counts | "Continue" opens it | "Next" leads to it | The person can mark it |
| -------------------------------------------- | ----- | ------ | ------------------- | ------------------ | ---------------------- |
| A page that is left                          | yes   | yes    | yes                 | yes                | yes                    |
| A page that is done                          | yes   | yes    | no                  | yes                | -                      |
| A resource that is left                      | yes   | yes    | yes                 | yes                | yes                    |
| A whole space that is left                   | yes   | yes    | yes                 | yes                | yes                    |
| A course with a lesson that is left          | yes   | yes    | yes                 | yes                | no                     |
| A course whose lessons are done              | yes   | yes    | no                  | yes                | -                      |
| A course without a lesson                    | yes   | no     | no                  | no                 | no                     |
| An event to come                             | yes   | yes    | no                  | yes                | no                     |
| An event that runs now                       | yes   | yes    | yes                 | yes                | yes                    |
| An event that is over, with a replay         | yes   | yes    | yes                 | yes                | yes                    |
| An event that is over without a replay       | yes   | no     | no                  | no                 | yes                    |
| The same, marked                             | yes   | yes    | no                  | yes                | -                      |
| A cancelled event                            | yes   | no     | no                  | no                 | no                     |
| The same, marked before                      | yes   | yes    | no                  | yes                | -                      |
| An event that is a draft                     | no    | no     | no                  | no                 | no                     |
| The same, marked before it was a draft again | no    | no     | no                  | no                 | -                      |
| A step whose target was deleted              | no    | no     | no                  | no                 | no                     |
| A closed page                                | yes   | yes    | no                  | no                 | no                     |
| A closed event to come                       | yes   | yes    | no                  | no                 | no                     |
| A closed event that is over without a replay | yes   | yes    | no                  | no                 | no                     |
| A closed event that is cancelled             | yes   | yes    | no                  | no                 | no                     |
| A closed event, marked before it closed      | yes   | yes    | no                  | no                 | -                      |
| A closed course                              | yes   | yes    | no                  | no                 | no                     |
| A closed course without a lesson             | yes   | yes    | no                  | no                 | no                     |

A closed course has no state for the person who did all its lessons: "done" would say how many lessons it has now. The page says "You did lessons here.", without a number.

A stage is done when its counting steps are done and it has one. The tick "I have the result" is the word of the person about the result. It does not decide on the stage. It asks for a start and for a stage with a result. The undo asks only that the mark is their own, as for a step.

A program is completed when all counting steps are done and there is one. `App\Support\ProgramCompletion::settle` writes the date once, `WHERE completed_at IS NULL`. It runs after a mark, a lesson done and a passed quiz, for the enrolments that hold the item, and at a page load of the program by a person who started it. A read through the API writes nothing. No later change of the program takes the date away. When the person takes back the mark that completed the program within 24 hours, the date goes with it: a wrong press on the last step can be undone. After a day, the mark goes and the date stays. An older mark never takes it away.

### 4.3 "Continue"

A step is a candidate when it is open, not done, and can be done now: it is not in rule 2 of 4.2, and its event has started. The first match wins:

1. The step that the person opened last, optional or not.
2. The first required candidate of the stage of that step, then of the later stages, then of the earlier ones.
3. Without a last step: the first required candidate of the path.

In a course step it opens the lesson that the person opened last in this program, when it is in this course and not done, else the first lesson that is not done. The last lesson is one pointer per program, not one per course.

A page can stay open while the managers take the program back to draft or delete it. The address of "Continue" then leads a member to the catalog, with "This program is not here now.": the same answer for a draft, a deleted program and one that never was there. A person outside the community gets the answer that they get for every program. "Your programs" and the dashboard have no live updates, so they load their list again when the person comes back to the tab, at most once in 10 seconds. The pages of "Load more" stay.

In a cohort that runs and has a plan, the step of this week comes first ([design of the cohorts](../cohorts/design.md), 3.2; not built).

When there is no candidate, the page says what is true:

| What is left      | The words                                                                                  |
| ----------------- | ------------------------------------------------------------------------------------------ |
| Nothing           | "You completed this program."                                                              |
| An event to come  | "You did everything that you can do now.", then "On 14 January, 18:00: First live session" |
| Closed steps only | "You did everything that is open for you: 10 of 12."                                       |

The last two are ends too: "What comes next" opens. The list of the results (6.2) comes when the program is complete.

**The address.** The button is a link to `/community/{communitySlug}/program/{programSlug}/continue`. The server computes the step at the click and redirects. So it is right on a page that is open since yesterday and in a bookmark, and the other pages do not compute the path. A press while a mark is on its way waits for it: the button is busy, then the step after it opens. It leads to the page of the program when there is nothing to open or when the program is not started. For a link step it leads to that row on the page of the program: the platform never redirects to another site.

**The last step** is one pointer per program, replaced each time. The redirect of "Continue" writes it, and a full visit of the page of a step with the program in its address (S6), after the answer. A mark does not write it, so to take a mark back gives the same next step as before. A partial reload (`X-Inertia-Partial-Component`) never writes it, so an old tab does not move the person. A prefetch of a browser or of the application, and a `HEAD`, write nothing either. There is no list of what the person opened, no time spent and no position in a video.

### 4.4 To start and to leave

1. "Start this program" makes the enrolment and opens the first step. What the person did before counts at once. Twice makes one enrolment.
2. The door is asked at the start only.
3. "Leave this program", at the end of its page, deletes the enrolment and keeps the marks: starting again finds them. One checkbox, off: "Also forget what I marked in this program". It removes the marks on the items of this program that are in no other program of the person, and the marks on items that no program holds any more. The lessons done stay.
4. Each change locks the community `FOR KEY SHARE`, then the person `FOR NO KEY UPDATE` in its transaction: the row of the membership, or the row of the account for the owner. So the changes of one person come one after the other, and `removeUser` leaves nothing behind.
5. The leave answers for a person who started, whatever the state of the program: a program that is a draft again is still theirs to leave. Everybody else gets the answer of a program that does not exist.

## 5. Who sees what

### 5.1 The rights: `ProgramPolicy`

| Ability                    | Rule                                                                                                               |
| -------------------------- | ------------------------------------------------------------------------------------------------------------------ |
| `viewAny(User, Community)` | A member of a shared community                                                                                     |
| `view(User, Program)`      | A member, for a published or archived program. With `manage`, for a draft too                                      |
| `manage(User, Community)`  | `CommunityPolicy::manageSpaces`, in a shared community                                                             |
| `start(User, Program)`     | A member, a published program, and: the door is `members`, or the person is in a group of the door, or `manage`    |
| `follow(User, Program)`    | `view`, and an enrolment of this person: "Continue" and the marks. A mark also asks the reading rule of the target |

A manager reads nothing more than before. They add only what they can read, and a target that they cannot read answers as one that does not exist. A step of another manager that they cannot open can be moved and removed.

A personal community has no programs: a path for one person belongs to the personal layer (#1524). The routes answer as for a missing program, and a create gives a 422.

Rows for `documentation/architecture/roles-and-permissions.md`:

| Ability                                    | Policy                                       | Owner | Admin | Moderator                       | Member                  | Outsider | Visitor |
| ------------------------------------------ | -------------------------------------------- | ----- | ----- | ------------------------------- | ----------------------- | -------- | ------- |
| See the programs and the page of a program | `ProgramPolicy::viewAny`, `::view`           | yes   | yes   | yes                             | yes                     | no       | no      |
| Write programs, see the drafts             | `ProgramPolicy::manage`                      | yes   | yes   | `manage_spaces`                 | no                      | no       | no      |
| Start a program                            | `ProgramPolicy::start`                       | yes   | yes   | as a member, or `manage_spaces` | when the door lets them | no       | no      |
| Mark a step of a started program           | `ProgramPolicy::follow` and the reading rule | own   | own   | own                             | own                     | no       | no      |
| Read the progress of a person in a program | the person only                              | own   | own   | own                             | own                     | no       | no      |

### 5.2 A closed step

A closed step gives: its place, its type, its minutes, whether it is required, its "only if" line, and the title that the managers wrote for the program. It gives nothing of its target: no title, no text, no address, no cuid, no reason. Without a title of the program, the line is "Lesson, not open for you yet".

Two exceptions, both already known to this person:

1. **Their own data.** A step that they did shows as done. A closed course shows no state and no number, only "You did lessons here.": one lesson or all of them give the same line.
2. **A space shown locked.** When `viewLocked` passes for the space, the answer holds `locked_space`, the shape of ADR 0082 and nothing more, and the row has "How to get access", a link to the lock screen. The row names the space: "It is in Writers circle", and the name of the link is "How to get access: Writers circle". The member sees that space with its lock in the navigation already.

A closed step without a title of the program always has the whole line, "Page, not open for you yet". With one, it has this title and its lock. Under it stands "It is in Writers circle" with "How to get access", or "Not open for you yet". This second line shows once for closed steps that follow each other in one stage and have the same one. A screen reader gets "not open for you yet" on each row.

**A token.** A token gets the facts of a target only with the ability to read its kind: `pages:read` for a page, a lesson and a course, `events:read`, `resources:read`, and `communities:read` for a space. The facts are the title, the address, the dates, the state, the replay, the lessons and the type of a resource. Without the ability, a step has its place, its type, its minutes, its own title from the program, and whether the person did it. The other fields are null. A web address is a part of the program, so it needs no other ability. The session of the application has every ability. `ProgramTargets::canRead` is the one place of this rule, and `ProgramStepResource` applies it to every answer that has steps.

The editor says beside the title of a step: "Everyone who sees this page reads this title, also people who cannot open the step."

### 5.3 Place by place

| Place                    | Member who can open the step                    | Member who cannot                             | Person who is not a member                                                  |
| ------------------------ | ----------------------------------------------- | --------------------------------------------- | --------------------------------------------------------------------------- |
| Page of a program        | Title, link, state                              | The line of 5.2                               | The answer of the member directory: the page without access, or the sign-in |
| Page of a draft          | Missing page (not a manager)                    | The same                                      | The same as above                                                           |
| Catalog, "Your programs" | The program, no step                            | The same                                      | None                                                                        |
| Outline beside a lesson  | The path                                        | The line of 5.2                               | None                                                                        |
| A page with `?program=`  | With the outline, when they started the program | The answer of the space                       | The page of today. The parameter gives nothing and makes no error           |
| API                      | The fields of the page                          | `can_open: false`, no field of the target     | 404, or 401 for a visitor                                                   |
| Search (#123), later     | A program by its own words                      | Never through the title of a closed target    | None                                                                        |
| Live events              | The cuid of the community                       | The same                                      | No channel                                                                  |
| Member export            | Their own rows                                  | The same, without the titles they cannot read | -                                                                           |
| Community export         | The programs, no progress of a member           | -                                             | -                                                                           |

With the free preview, a free lesson is an open step for every member, and `?program=` also gives the outline to a person who tries: a member who did not start the published program and whom its door does not let in. When a whole course is the step and it is closed, a free lesson in it does not open the step, and the program is not beside that lesson ([free-preview.md](free-preview.md), sections 2 and 5).

With #1883, a person who is not a member of an open community gets a page with the name of the community and "Join" at the address of a program, the same for a published program, a draft and an unknown one ([free-preview.md](free-preview.md), section 13).

The names of the groups of a door are never in an answer to a member: they are for the people with `viewAccessGroups` (`app/Policies/CommunityPolicy.php:183`).

## 6. The screens

The pages of a community sit in `CommunityShell`. The rules of the front-end hold: container queries, both themes, 44 px targets, no text in an image. Every text between quotes is a word of the screen.

### 6.1 "Programs", the catalog (`/community/{communitySlug}/programs`)

An entry "Programs" between Messages and Members, when the person can see a program, and always for the people who manage programs.

1. The title, under it "Guided paths through this community. Each one ends with something that you can use.", and for the managers "New program" (S3).
2. "Start here" (S4): the marked programs that the person can start, or that have a link for them, at most 3. A card starts with the line that says for whom. A program that the person completed is not in it any more: it is with the other programs, without this line, because "You are new to notes" advises them nothing. The order that the managers see does not change with what one of them did.
3. The other programs, in the order of the managers, without a title until S4. Under "Start here" the title is "More programs", without the marked ones: no program shows twice. A card has the emoji, the title as its one link, under it the facts ("3 stages, about 6 h", or "7 steps, about 1 h 30 min" with one stage), then the outcome with a capital, and one state when there is one: "Started", "Completed on 3 March", "Not open for you yet" for a member whom the door does not let in and who did not start. For the managers, a program for groups that has none says "No group can start this program." A member who cannot start a marked program and has no link finds it in the other programs.
4. For the managers, "Drafts" and "Archived" (S8), folded. The drafts are open when nothing is published. Without any program, one line shows the way that starts at a course: "You have a course? Make a program from it: Guitar basics", with a link to the course. It is there only when the community has a course that this person reads, with 1 to 100 lessons. The editor of a new program has the same line until it has a step.
5. For the managers, "Change the order" (S8), when there are two programs at least. The cards become one short row each, in the groups of the page, with "Move up" and "Move down". Each move is saved at once, and "Done" goes back to the cards. The drafts have a place too, with "Draft" beside the title, so a program comes out where the managers want it. The archived ones have none: "Publish again" puts a program at the end. When two managers change the order at the same time, the last save holds, and nobody gets a question: an order loses no text, and one press puts a program back.

No picture, no rating, no number of people, no bar. Empty for a member: "No programs yet. Programs are guided paths through this community. You will find them here." Empty for a manager: "A program is a guided path: a few steps, in order, that point at what this community already has." and "New program". One column at 360 px, two from `lg`.

**The pattern**: a short list picked by people before the long one. **Calmer**: a card answers "is this for me?" and stops.

### 6.2 The page of a program (`/community/{communitySlug}/program/{programSlug}`)

From top to bottom:

1. The emoji, large, and the title (`h1`). The outcome in large text: "At the end: a small set of notes that you use each day."
2. One line of facts: "3 stages, 12 steps, about 6 h". The time shows only when every counting step has its minutes: a sum with holes is wrong. The same for a stage. With one stage: "7 steps, about 1 h 30 min". The total is rounded: to 5 minutes under one hour, to 30 minutes under 5 hours, then to the hour. The time of one step is exact. Under it, "1 step is not open for you yet", for the required steps only.
3. The one action.
4. The description.
5. The stages. Each has its number, its title, its time ("1 of 4 done" once a step is done), "You will have: ten notes that link to each other", its text, "I know this already", its required steps, "Optional (2)" folded, and at its end "I have the result" with "Only you see this." for a person who started. The line of the result says "The result:" when the stage is done, and "You now have:" when the person said that they have it. The folded line of a stage that is done keeps the question until the person answers it.
6. "What comes next" (S8): each program with its line for whom, "If you want to publish what you write". Folded at the bottom, and open under the action at the end of the path (4.3), before "See the other programs". One that the person did already says "Started" or "Completed on 3 March". One that they cannot start has a lock and "Not open for you yet": a link never looks like an open door that is closed. A draft and an archived program are never in it for a member. The people who write the programs see the label "Draft" or "Archived" on them, with "Members do not see it here." When the managers chose nothing, or nothing that the person can start now, one line at the end says where to go on: "3 more programs are open for you." with "See the other programs", or "One more program is open for you: Letters." with "Open the program". These are the published programs whose door lets the person in and that they did not start. Without one, "See the other programs" stands alone.

With one stage there is no number, no stage title and no result: the outcome says it. Its text shows.

**The one action.** There is never more than one primary button. Until S4 it is "Open the first step", with the title and the time of the first required step that is open. When no required step is open, it is "How to get access", to the lock screen of the first closed step whose space shows locked, with "For the space Writers circle" under it. Without such a space it is "Ask the team", a link to the page "About". A person who can start gets the same way in, before and after a start, while no step at all is open for them. An optional step that is open is enough for "Start this program". A program without steps has no action. S4 replaces "Open the first step" with "Start this program".

| The person                    | The action                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| ----------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Can start                     | "Start this program", and under it: "The first step takes about 20 min. Only you see your progress." The list shows the steps that the person did already with their check, also after a leave                                                                                                                                                                                                                                                                                                             |
| Started                       | "Continue", "Next:" with the title, the type and the time of the next step (in a course, the lesson, the course and "3 of 8 lessons done"), "5 of 12 steps done", and "On 14 January: First live session" when an event is next in the path but did not start                                                                                                                                                                                                                                              |
| At an end without a candidate | The words of 4.3, then "What comes next"                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| Completed                     | "You completed this program on 3 March.", then the results of the stages as one list, each with its tick, when there are two at least, and "What comes next". Above the list: "You now have:", and "What do you have now?" while a box is empty. With new steps: "2 steps are new since then." and "Continue". Any other step to do, for example one that the person took back or one that a manager made required, is not new: "1 step is left." With both: "3 steps are left. 1 step is new since then." |
| Outside the door              | The table below                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| Archived                      | "This program is not kept up to date any more.", and "Continue" for a person who started. For another person "See the other programs" only: no way in, no "What comes next", and a closed step says "Lesson, not open for you", without "yet", because nothing opens there later                                                                                                                                                                                                                           |
| Manager                       | The action of a member, and above the title "Published" or "Draft" with "Only the team sees it.", and "Edit" (S3)                                                                                                                                                                                                                                                                                                                                                                                          |

The link never says that it opens the closed steps. Its words come from the managers.

**Outside the door of a published program** (S7), the page has the facts and one primary button. The way in is the link of the managers. Without a link, it is "How to get access" to the first space of the path that shows locked, and without such a space "Ask the team", a link to the page "About".

| The steps                                     | The line                                                                             | The primary button                                   | Beside it  |
| --------------------------------------------- | ------------------------------------------------------------------------------------ | ---------------------------------------------------- | ---------- |
| The first step is an open lesson or page      | "You can already open 4 of the 12 steps."                                            | "Try the first lesson", "Try the first page"         | The way in |
| The first open lesson or page is a later step | The same                                                                             | "Try a free lesson", "Try a free page"               | The way in |
| Some of the open lessons and pages are done   | The same                                                                             | "Go on with a free lesson", "Go on with a free page" | The way in |
| All of them are done                          | "You did every free lesson. What you did stays done." ("page", or "lesson and page") | The way in                                           | -          |
| Only another kind of step is open             | "You can already open 1 of the 12 steps."                                            | "Open the first step"                                | The way in |
| Only optional steps are open                  | "You can already open 1 optional step."                                              | As above                                             | The way in |
| No step is open                               | "This program is not open for you yet."                                              | The way in                                           | -          |

The link shows only with the door "groups" and only to a person outside it who did not start. The page never names a group. The label "Free preview" and the end of the last free lesson are in [free-preview.md](free-preview.md), 9.3 to 9.5.

**A step** is one row: a circle with its number, its title as a link, its type and time ("Lesson, 10 min"). A web address has its host in the place of the type ("example.com, 10 min"). An open row ends with a chevron, or with an arrow when it opens in a new tab: both are hidden from screen readers. An event that is a draft says "Draft, members do not see it" to a person who can see it. A closed step has a lock in the place of the number, and keeps its place in the count. An optional step has no number. From S4 the circle is the control "Mark as done" for a person who started: it shows a check when the pointer or the focus is on it, it is 44 px to touch with 8 px between it and the link, and its name is "Mark as done: Read the guide". "Undo" is the same control. After a web address opened in its new tab, its row says "Did it? Press its number." When a manager took the step out or closed it meanwhile, a press says so ("This step is not in the program any more."), the page loads the program again, and the focus goes to "Steps". A course adds "3 of 8 lessons done", an event its date in the time zone of the person, an optional step its "Only if ..." line. A link opens in a new tab and says so.

| State of a step | How it shows                                                                                                                        |
| --------------- | ----------------------------------------------------------------------------------------------------------------------------------- |
| Next            | The word "Next", a left border, `aria-current="step"`                                                                               |
| Done            | A check, the title stays a link                                                                                                     |
| Closed          | A lock, text and no link: 5.2                                                                                                       |
| New             | The word "New", until it is done                                                                                                    |
| Cancelled       | The word, no number, and no "Mark as done"                                                                                          |
| Over, no replay | "Over, no replay yet" while a replay is planned, else "Over, no replay" (#1936). No number, and "Were you there? Press the circle." |
| To come         | Its date, and no "Mark as done"                                                                                                     |
| Gone            | Not shown. A manager sees above the title: "1 step lost what it points at."                                                         |

A stage that is done is folded to its title and its result at the next load of the page, never after a press. The stage of the next step is open. When nothing is started, all are open. A stage without a step to show is not shown to a member. For closed steps that follow each other, the second line shows once (5.2, S7).

One column at 360 px, with the time under the title and the action in the flow: nothing sticks to the screen. On a large screen the text keeps its `readable-width`.

**The pattern**: the outcome before the content, one button that knows the next step, the current part open. **Calmer**: one thin bar with "5 of 12 steps done" as its name (S4), and no percentage, no ring, no streak, no badge and no "you are behind". A person who comes back after three months reads the same page as after one day.

### 6.3 A step with the program beside it (S6)

The links of a program, "Continue" and "Next" add `?program=<slug>` to the address of a page. For a person who started this program, and only then, the page changes. It is the same page: the text, the quiz and the files stay as they are. S6 built it for pages, lessons and links, and S5 adds its own kinds.

1. **The header.** The breadcrumb has the program in the place of the space. The line above the title says "Lesson, 10 min" in the place of "Lesson 3 of 4".
2. **The outline** takes the place of the outline of the course. There is one outline, never two. From 1600 px it is a column beside the text, on the page of each step. Below 1600 px it is a closed bar after the header and before the text, in the code too: "Step 4 of 8: Notes that work". So the title of the page is the first thing on a phone, at 130 px at most from the top of the screen, and the path above it is "..." and the program (`titleInContent`, #1873). It has the title of the program as a link to the page of the program, the count and every step. A closed step keeps its number, and gives what 5.2 allows: the title that the managers wrote for the program with "Not open for you yet", else "Lesson, not open for you yet". With several stages, each stage is a fold with its title and what is done in it ("2 of 4 done"), and the one of this step is open. The optional steps are in a fold, open when the page is one of them: "Optional step, after step 4". The person can go to any open step there, and this marks nothing.
3. **The end** has one large button: "Done, next:" with the title of the next step, its type, its time and its space when it is another one. A press marks this step, then opens the next one. When this step is done, it is a link: "Next:". Under it are "Mark as done", which stays on the page and takes it back at the same place, and "Previous". They take the place of the two links of the space. In a lesson with a quiz, "Check my answers" is the main button until the person passes, also after a mark by hand: "Next:" is then a quiet one that marks nothing and says "You did not do the quiz." or "You did not pass the quiz yet." "Mark as done" stays under it, because the person decides.
4. **The next step** is the next one of the path that is open, whether it is done or not, also in another space and in the next stage. An optional one comes only after an optional one. The end names the closed steps that it goes past: "Step 5 is not open for you yet.", "Steps 5 and 6 are not open for you yet.", with "How to get access" when a space of theirs shows locked.
5. **A web address** has no page here. "Next" is then a link of the browser to a new tab, and its press marks this step. The page stays, and its end becomes the end of the web address: "Step 7 of 8, open in another tab", "Did it? Then go on from here.", "Done, next: ..." and "Open it again". To open the address marks nothing: only "Done, next" does.
6. **The end of the program** is on the page where the person makes the last mark, wherever this step is in the path. When only this step is left, the end says it ("Only this step is left.", or "Only this step is left of the ones that are open for you."), and the button is "Mark as done". After the mark, the page says "You completed this program." with the outcome and "See the other programs" ("What comes next" from S8), or the words of 4.3 with the way to get access. "Next:" stays there as a quiet link, which marks nothing. An optional step that is left does not count. A passed quiz and the mark of a web address give the same end. The result of the quiz that ended it has one line with the words of the end and "Go to the end of this page", because the end is under the answers. The page does not move by itself. An "Undo" takes the end away. A step that the person reads again later has its usual end, except the last one. When the person opened another page before the answer, a step of this program that is open shows the end, and any other page gives it as a message.
7. **The last step.** When earlier steps are left: "This is the last step. 2 steps before it are not done yet.", and the button leads to the first of them: "Done, go back to:". When nothing is left, it has the end of point 6. An optional last step says that the program is complete too, and can still be marked. The way never leads back to this same page: after an "Undo", the end is the one of this step again.
8. **The end of a stage** (S5): when the way goes on in another stage, or ends, the end says "The end of stage 2: Connect", the result and "I have the result", above the button. It does not stop the way: "Done, next:" marks the step and says nothing of the result. The bar of a whole space shows it after "Mark as done". After a web address, it is the end of the stage of the address, on every page and in the bar too, and it waits while the open page is still to do in that stage. It is the same before and after a quiz. An optional step and a stage without a result do not have it.
9. **One mark at a time.** While a mark or an undo of this page runs, every press on the end waits for its answer. "Mark as done" and "Undo" show at once what the person asked, and for each step the last wish wins: a wish that the server has already sends nothing. "Done, next:" and "Next:" are busy until the marks are answered, and the page goes on only when none was refused. An "Undo" stops the way on, also while the next page loads. The second click of a double click is not an undo. On the last step that is left, "Mark as done" is busy until the answer: the end says only what is stored. A link to another tab, "Previous" and the outline open at once, and the marks still reach the server: the page that opens reads the program again, so its count is right after the answer.
10. **When a mark does not work**, a toast says what happened in the words of the application (6.6, point 2) and the person stays. The end says "Step 4 is not marked as done.", or "Step 4 is still marked as done." for an undo, with "Try again", also when a web address is open in the other tab. The button becomes "Next:", so a second press goes on without a mark. For a person who is signed out: "Step 4 is not marked as done: you are signed out." with "Sign in", which comes back to this step. Nothing is marked by itself after the sign-in: the person presses again. For a person who left the program in another tab: "You left this program." with "Open the program", and the page is the page of its space.
11. **What stays on the page keeps the program**: a live update, a passed quiz (the program is read again, because the quiz did the lesson), and the sign-in after a session that ended. When the program goes, the page is the page of its space, and a toast says the true reason, also before any press: "You are signed out." with "Sign in", "You left this program." with "Open the program", "This program is not open now." with "Open the programs" when the program is a draft again or gone, or "This page is not a step of your program any more." A person who tries the program has words of their own ([free-preview.md](free-preview.md), 9.4).

**The other kinds** (S5) use the same marks: one at a time, and each press waits (point 9). They have the same end of the program (point 6), the same words when a mark does not work (point 10) and the same reason when the program goes (point 11).

1. **An event and a resource** have the same bar under their title and the same end before the comments. At 320 and 360 px the title starts at most 130 px under the top of the window, also before the picture of a resource. On an event, "Mark as done" and "Next:" are two buttons, because "Next" never marks it. The line above them says what is true now: "It starts on 14 January at 18:00. You can mark it from then on.", "Mark it when you were there.", "Mark it when you were there, or when you watched the replay.", "It is over and has no replay yet. Were you there? Then mark it. If not, your program does not wait for it." or "This event is cancelled. Your program does not wait for it."
2. **A whole space** has everything in one bar above it, at each width, because a chat and a discussion have no end: the place, the words of the step, "Mark as done" and the way on. As the last step, the bar has the words and the button of the end of every other step (points 4 and 6): "This is the last step.", "Go back to:" with the first step that is left, or "You completed this program." with "See the other programs". The bar opens to the steps. The way on is an arrow, and from 600 px the arrow has the title of the next step beside it. Its name and its tooltip are complete at each width: "Next: The weekly review, live, Event, 14 January, 18:00, 1 h, in Live sessions". It never says "Done", because it marks nothing. After a press on a web address, the bar has the end of point 5: "Step 3 of 4, open in another tab", "Did it? Then go on from here.", "Done, next: ..." and "Open it again". The arrow then goes away, so there is one way on, and "Mark as done" of the space stays, as a quiet button. In a window lower than 800 px, the header of a chat under the bar is one row with "About this space", as on a phone, so the message field stays in the window.
3. **A lesson of a whole course** shows both places, "Step 4 of 12, lesson 3 of 8", and the lessons are in the outline under the step of the course. "Done, next:" leads to the next lesson of the course, and marks the lesson, not the step. From the last lesson it leads back to a lesson that is left, then to the next step. When that one is a web address, its press marks the lesson, and the end becomes the one of point 5. When no step follows the course, the end says "This is the last step.", as every other step does. The page of the course keeps the program in the address of each lesson.
4. **The end of the program** shows where the last mark was made, on each of them. An event has one button for its mark, under "Only this step is left.", and a quiet "Next:". A whole space shows the end in its bar, and what the person wrote in the chat stays. A lesson says "Only this step is left." when it is also the last lesson of the course that is left, and the end shows when the page has read the program after that lesson. An event to come is not left to do: the end then says "You did everything that you can do now." with its day. When it starts while the page is open, it is left again.
5. **A quiz in a lesson of a whole course** has the rule of point 3 of the end: "Next:" is quiet and marks nothing until the person passes.

**Without the parameter**, the page is the page of today, with one quiet line of text under the header when a program that the person follows holds it: "Step 4 of Notes that work. Go on there." An optional step, and one that nobody can do now, has no number: "A step of Notes that work." With several programs it is the one with the last activity, and a completed program gives no line. A long title is cut, so it takes two lines at most.

**The pattern**: the outline beside the text, and the end of one thing leads to the next. **Calmer**: nothing starts by itself, and there is no countdown.

### 6.4 "Getting started", the home, the dashboard and "Your programs"

**"Getting started"** (S4) gets one more step, after the landing space: "Start with Notes that work", with the line for whom. It is there when the community has a marked program that this member can start: the first one, in the order of the managers. It ticks when the member started any program of the community, marked or not: a member with a running program has chosen. With several marked programs, or when the member started another program than the marked one, it says "Choose where to start" and leads to the catalog. `GettingStarted::steps` is the one place for it, so the home, the dashboard and the API have it. A card that is finished stays finished.

**The home** (S4) has one card above the events, for a person who started a program here: its title, the next step, "4 of 7 steps done" and "Continue". It is the program that they used last, while a step is there to go on with. When every program waits for an event, the card shows the last one that does, with the day of the event that is first in time and no "Continue": "On 14 January, 18:00: First live session". A closed event gives no day. After a web address opened from the card, it asks "Did it?" with "Mark as done", and goes on to the next step. It is the first card, before "Getting started": the member came back for it. After "Back", the home reads both cards again. When no program runs, the first program of "What comes next" that the person can start and did not start takes its place (S8): "You completed One good page.", its line for whom, its title and "Open the program". When the managers chose none, the card has the one line and the one link of the end of the program (6.2, point 6). Without a program to offer, there is no card. It is there for 30 days after the completion, or until the person starts another program. An archived program that the person started keeps its card. A person who started none has the step above, the entry in the navigation and "Start here": the home has no second card about it.

**The dashboard**, "Home" (S8) has the 3 programs of the last activity that the person did not complete, with "Continue" and "See all your programs", under "Your communities". A person who started none has nothing of it.

**"Your programs"** (`/programs`, S8) is a page across communities, like "Your events", with an entry in the user menu for a person who started a program. The last activity comes first: the title, the community when there are several, "5 of 12 steps done", the next step, "Continue". A program that is a draft again shows here with "This program is not here now." and "Leave" only, without a word of its content: it is the one place to leave it. Its row says "You started it on 3 October.", never the title. When it was deleted before the press on "Leave", the row goes with "This program is not in your list any more." An archived program goes on, with "This program is not kept up to date any more." Then "Completed", folded. More than 20 programs come with "Load more". Empty: "You did not start a program yet. A program is a guided path through a community.", and the communities of the person that have a published one. When none has one: "See your communities", which leads to the dashboard. A person who only tries a program did not start it: it is not in the list. One column at each width.

**The pattern**: the newest first, one press to go on. **Calmer**: no "overdue" and no word about a pause.

### 6.5 The editor (`/community/{communitySlug}/programs/new`, `.../program/{programSlug}/edit`)

"New program" opens the editor, empty, with the focus in the title. The first save makes the draft, and the address becomes the one of the program. One page, no tabs, in the look that the members see: **the promise** (emoji, title, outcome, description), **the path**, **who can start it** (S7) with the link for the others, and later what comes next (S8). "As a member" shows the page of the program with the words of now, saved or not, as a member sees it who did not start: "Start this program" is there and does nothing. An event that is a draft is not in it.

**Add steps** opens one field that searches by title in what the manager can read, with the type, the space and the time of each result. An event that is a draft says "Draft". Without a word it shows the courses, the pages that changed last, the next events, the newest resources and the spaces, each kind under its own title. Each result has a checkbox: "Add 6 steps". A choice stays while the person searches again. The checkbox of a course adds the whole course as one step. "Lessons" opens it to its sections and lessons, and one checkbox takes a section or all of them, in the order of the course. A lesson and its whole course are never both in a program: the picker says which one is there. A web address asks for its title only. The address of a page, a course, an event, a resource or a space of this community gives that item, so the step keeps its lock and its progress; an address of another community stays a link. For something that the manager cannot open and for something that does not exist, the picker says the same: "Nothing that you can open matches". A title with a dot ("Node.js") is searched, and one row makes an address of it. What is in the program already says so. A program holds 100 steps, and the picker says how many are too many before the choice is added. A course that the manager cannot open answers like one that does not exist.

**"Make a program from this course"** (S5), under the lessons of a course, for the people who write the programs, makes a draft and opens it: one stage for each section with its title, one step for each lesson, with the minutes from the text. The draft takes the name, the emoji and the description of the course. The lessons before the first section are a stage without a title. A section without a lesson makes no stage. A course with one section, or with more than 12, becomes one stage. A course with more than 100 lessons is refused, and the answer says to add the whole course as one step. The course does not change, and a later change of the course does not change the program.

**A step** is a row that opens in place: its title in the program, minutes, place, optional, "for whom". The title of the page is the example in the empty field. The minutes start with a value from the text, at the rate of fact 15. A lesson with a video starts empty, also when the video is a link alone on its line in the text: `ProgramTargets` asks the saved HTML, which is what the reader gets, so a link in a sentence or in a code block is no video. The sum of a course is empty then too. "Choose another target" keeps the words of the step. The row says when members do not wait for a step: a cancelled event, an event without a replay, a course without a lesson.

**A stage** (S5) has its title, its result, its text behind "Add a text", and its steps with "Add steps" below them. With one stage there is no field for its title and its result, only "Add a second stage". The text of the only stage has its field when there is one, because the members read it. "Start a new stage here", in an open step, takes this step and the ones after it in its stage. "Delete the stage" asks what happens to its steps: "Keep them, in stage 1, Collect" is chosen, and "Remove them from the program too" is the other choice. The steps that stay keep their row and what the members did in them. For a published program the question says that the members lose the mark on the result. A stage without a step goes at once. A program has 12 stages at most.

**Order**: "Move up", "Move down" and "Place", a list with "First" and "After: 3. ..." for each other step, with the number that the members see, so a step goes far in one choice. With several stages, "Move down" on the last step of a stage puts it in the next one, and "Stage" is a list beside "Place": the step goes to the end of the stage that the person chooses. A stage has "Move up" and "Move down" too, and moves with its steps. The focus follows the row, and a live region says "Now step 3 of 40, after: Link two notes". Numbers are computed: "Write names, not numbers: the order can change." These are the full way to change the order, with the keyboard and on a phone. A move with the pointer (drag) is a possible addition after S5, beside them and never in their place.

**Undo.** A step goes without a question. "Undo" in the bar, or Ctrl+Z outside a field, brings it back to its place, and takes back a move too, of a step or of a stage, a new stage and the delete of a stage. It also works for what a save already stored: the next save stores it again.

**Save** sends the words and the path in one request (`PATCH` with `stages`), so the members see a change in one moment. `LeaveGuard` protects the rest, and the tab keeps the changes that are not saved: after "Back", a crash or a reload, the editor says "You have changes that are not saved.", with "Take them back" and "Throw them away". The question has the focus and stays in view along the whole editor, also when the browser goes back to the end of the page after the reload, and the rest of the page waits for the answer. The changes are for the same account only, and go after a save. Changes of an older version go through the window of the next paragraph. The bar with the state and the buttons stays on the screen when the window is 600 px high or more, and stands at the end of the page below that. Its missing lines never take more than a third of the height.

**A save in another place came first** (409): from another manager, or from this person in another tab. The server does not say who, so the words name nobody: "This program was changed in another place". The page keeps what the person wrote, and a dialog says what changed: a changed text with its old words ("Before: ..."), the stages and the steps that were added, removed, moved and changed, and "Yours: ..." where both changed the same part. For a changed order, it names what this person moved: "Yours: you moved Write one note after Link two notes". A step that the person cannot open is "A step that you cannot open" there too. "See the new version" opens it in a new tab. "Publish" sends the version of the page too: a change that comes between the save and the publication opens the same dialog, and nothing is published.

1. Other parts changed (the title, the outcome, the emoji, the description, the steps): "Save mine too" is the main button, and both stay.
2. The same part changed in both places: "Go on editing" is the calm button with the focus, and "Replace with mine" has the look of an action that removes, because it takes away what was saved there. The dialog says what goes, and only what really happened there: a step that was added goes, a step that was removed comes back as a new one, and the words and the order of there go.

After "Go on editing", "See what changed" stays in the bar until the next save that works, whatever the bar says. When the person takes back all that they changed, nothing is left to choose: the page shows the version of now and says it.

**The state** goes up in the version too: a save that began with a draft never lands in a published program without a question. The first line of the window is then "This program was published in another place." or "This program was set back to draft in another place." With a live connection the state on the page changes at once, also for a person who writes. After a delete by another manager, "Save as a new program" keeps the work.

**What is missing** (S3) is in the bar after a press on "Publish": each line goes to its field or its step. **The check** (S7) is beside the path when the editor is 56rem wide or more, so at 1280 px too, and below that a closed box above the path with its number of lines.

**"Who can start it"** (S7) is under the path: "Every member", or "Only the people of these access groups", with the groups of the community and their number of members. "One of the groups is enough. This opens no step: each space keeps its own access." Under the groups is "A link for the others (optional)": its words and its web address, both or none. With "Every member", the link is not in the editor, and a save clears the groups and the link. Before that save, the groups and the words come back with a press on the other choice. A list of groups that did not load says so and keeps the chosen groups. A chosen group that was deleted meanwhile says "deleted" on its row.

1. A published program keeps a group, or is for every member. When its last group was deleted, the other changes still save: only a save that itself takes the last group away is refused.
2. The question before the delete of a group names the programs that its people can start, with "Draft" on a draft. Each row says "The people of its other groups can still start it." or "It has no other group. After the delete, nobody new can start it." Only the people who write the programs get these names, and a token with `programs:read`.

| Kind                             | Lines                                                                                                                                                                                                                                                                                                                                                                                                                                                |
| -------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Stops the publication (S3, S5)   | "Say what the person has at the end." "Add a step." "Write the title of stage 2." "Write the result of stage 2." "Choose a required step in stage 2." "Add a step to stage 2, or delete it." "1 step lost its page." "Choose at least one group, or open the program to every member."                                                                                                                                                               |
| Stops nothing (S7)               | "Step 8 is not open for the people of Silver: it is in Review table, a space for other groups." "Step 8 is not open for every member: it is in Review table, a space for some groups." "You cannot open steps 2 to 4, so this check says nothing about them." "3 steps have no minutes, so the page shows no total." "The first step takes 90 min. A first step of 30 min or less gets more people going." The lines of 3.6 about events and courses |
| Asks before the publication (S7) | "Nobody who starts by these groups can complete this program: step 12 is closed for them." When each group misses other steps: "Nobody who is in only one of these groups can complete this program: step 12 is closed for Gold, and steps 5 to 11 are closed for Editors."                                                                                                                                                                          |

With the free preview, the row of a lesson has the switch "Free preview", the editor changes several steps at once ("Make the first 3 steps free") and has the view "Without access", and the check has three more lines ([free-preview.md](free-preview.md), 9.1 and 9.2). S7 asks one method whether a step is open for a group, so that a free lesson is open for each of them.

The access is computed for each group of the door alone: a step is open for a group when its space is public or for the members, or when the space or its space group has this group. For the required steps that the manager cannot open there is one line and no reason, and these steps change no other line, no number and no question. A change of the groups does not change that line.

1. **The version.** The check reads the version that is saved: at each opening of the editor and after each save. With changes that are not saved, it says "This is about the version that is saved. Save, and the check runs again."
2. **A line leads to its place**: the step, its minutes, or the groups. Under the lines: "None of this stops you."
3. **The question.** "Publish" saves, checks, asks when nobody could complete the program, then publishes. The question is "Publish it with closed steps?" with that line, "Publish it" and "Go back to the steps", which leaves a saved draft and goes to the first of these steps. A save of a published program asks nothing.
4. **A program for every member** with closed steps has lines and no question: to show what the next offer holds is a wanted use.
5. **A check that did not load** says "The check did not load", never that it found nothing, and stops no save and no publication.

**A published program** changes at once with a save. The save is refused when it takes away what the publication needs, except the line about a step that lost its target. "Back to draft" and "Delete the program" are in the menu beside the state. Both ask first, with the same words for each program (14, point 21). "Back to draft": "The members do not see it any more. People who started it cannot open it until you publish it again. Their progress stays." The delete: "The pages and the lessons stay. People who started it lose it, and the lessons that they did stay done."

**"What comes next"** (S8) is under "Who can start it": 3 programs at most, each with its line for whom, "Move up", "Move down" and "Remove", with the title of the program in the name of each button. After a move, a live region says "Letters is now 1 of 2". A draft can be chosen, and the row says "Members see this program here when it is published." A program that was archived later stays in the list with "This program is archived: members do not see it here. Choose another one." A program for access groups says that the others see "Not open for you yet". The refusals are at the row and the field that they are about.

**"Archive the program"** (S8) is in the menu of a published program, and asks first: "It goes out of the catalog, and nobody new can start it. People who started it go on. You can publish it again.", with "Its mark "Start here" goes." when it has one. An archived program is changed and saved as before, for the people who started it. Its bar has "Publish again" beside "Save". It never goes back to draft: people are in it. It has no "Start here" until it is published again.

**"Start here"** (S4) is a field after the description, behind a button of its own. It holds the line that says for whom, and an empty field takes the program out. The refusal of a fourth program is at the field.

| State                         | The screen                                                                                    |
| ----------------------------- | --------------------------------------------------------------------------------------------- |
| First visit                   | The focus in "Title", and one line of example under each field                                |
| Nothing to point at           | "This community has no course, page, event or resource yet. Write one first, or add a link."  |
| A step gone                   | "The page of this step was deleted. Members do not see the step.", "Choose another", "Remove" |
| A step closed for the manager | "A step that you cannot open", with its own words, the moves and "Remove"                     |
| Refused                       | The message at its field, the focus on the first one, and what was typed stays                |

The whole editor works at 360 px. **The pattern**: one field that finds everything, and a list of what is missing. **Calmer**: it saves when the manager says so, and has no settings page and no status per step.

### 6.6 Slow, error and offline, on every screen

1. **Slow**: a page is one answer, so there is no half state and no skeleton. A button that waits is busy (`aria-busy`), keeps the focus and ignores a second press.
2. **Error**: the page `Error` for a page. For an action, a toast in the words of the application, and the control goes back: signed out (with "Sign in"), closed or gone, and for all other cases the shared words of the application (`REFUSAL_WORDS` and `couldNot()`, #1595): "This page was open for too long. Reload it, then try again.", "Too many tries. Wait a minute, then try again.", "We could not mark the step as done. Try again." The message of the server shows only for a rule that the server alone knows.
3. **Offline**: a page that is open stays, and can be read to its end. A press on a link, and an action without words of its own, show the words of the application, "Could not reach the server. Check your connection, then try again." (`LostConnection`). In the editor: "Not saved: no connection. Your changes are still here." In the order of the catalog: "The order did not change: no connection. Try again." Nothing is kept to be sent later.
4. **Access lost while a page is open**: the shell does what it does for every page: "You no longer have access to this page.", or "This page is not here any more." when the server answers that the page does not exist (404).
5. **A manager changes the program**: the page loads it again after the live event. The scroll and the open stages stay. A change of a target alone (the hours of an event, a new replay) shows at the next load of the page: the live event is about the programs and the spaces.
6. **A manager deletes the program, or puts it back to draft, while a member reads it** (S8): "This program is not here now.", then the catalog. It is not the sentence of point 4: the person lost no access.

### 6.7 Keyboard, screen reader, forced colors, zoom

1. `h1` is the program, `h2` is "Steps", `h3` is each stage of several, and the stages and the steps are an `ol`. The title of a stage is a `button` with `aria-expanded` in its heading, and its name says "Stage 2:" and "(done)".
2. The link of a step is its title, with its state as text: "(done)", "(next)". A closed step is text, not a disabled button.
3. A control that repeats has the title of its step or stage in its name, after the visible word: "Mark as done: Read the guide", "Move up: Read the guide".
4. After "Mark as done" the focus stays on the control, whose name changes. After a removal, `useFocusAfterRemoval` gives the next row.
5. "5 of 12 steps done" is a `role="status"` that speaks after a mark, not at the load.
6. Each state has a shape and a word, also in forced colors. A border is a border, not a shadow.
7. At 400 % zoom (320 px): one column, no sideways scroll, nothing sticky over the text.
8. Folds open without a movement when the person asks for reduced motion. A title of one line has `dir="auto"` on its words, not on its row: a title in Arabic stays beside its number or its emoji. A text of several lines has it on its block. Times come from `Intl`.

Each slice with a screen adds its lines to `documentation/design/programs/release-test.md`.

### 6.8 The queries

`App\Support\ProgramPaths` reads one or many programs in one pass, and is the only class that reads steps for a reader. `ReadableSpaces::among(?User, Collection $spaces)` asks `SpacePolicy::view` for a set of spaces with the groups loaded and the roles read once. `NotificationAccess::viewableSpaces` becomes a caller of it.

| What                                                                                          | Queries |
| --------------------------------------------------------------------------------------------- | ------- |
| The stages, the steps                                                                         | 2       |
| The pages, the events, the community resources and their resources                            | 4       |
| The replays of the events (#1936)                                                             | 1       |
| Their spaces with their groups, space groups and the groups of these                          | 4       |
| The roles of the reader                                                                       | 1       |
| For the course steps: the lessons, the lessons done and the new ones, counted by the database | 1       |
| The lessons done among the lesson steps, the marks, the enrolment                             | 3       |
| **`ProgramPaths`**                                                                            | **16**  |

| Page (on top of its shell)         | Queries at most                                                                                                                                                                                                |
| ---------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Every page of a community          | 1 for the role of a member who is not the owner, and 1 for the entry "Programs" of a person who does not write the programs. The right to read the reports uses the same read of the role                      |
| The catalog                        | 5; 2 more at most when a step is on hold (4.2, point 2); 6 more at most for the line about a course, in an empty catalog and for the managers only: the spaces with the groups that open them, and the lessons |
| The page of a program              | 19: the path, the program, its door, its links                                                                                                                                                                 |
| A step with the program            | 20: the path, the program, the titles and the state of the lessons of the one open course (S5), the write of the pointer after the answer. `CourseProgress` is not read then (2 less)                          |
| A page without the parameter       | 1, also with several programs; 0 for a visitor                                                                                                                                                                 |
| "Your programs", 10 programs       | 20                                                                                                                                                                                                             |
| The editor; a search of the picker | 21; 11                                                                                                                                                                                                         |
| The card of the home               | 17 with a program; 1 for a person who started none                                                                                                                                                             |
| The dashboard, 3 programs          | 18; none for a person who started none: the user menu asks with the number of the communities, in one query                                                                                                    |

The numbers do not grow with the steps, and not with the programs: "Your programs", the dashboard and the home take the same number for 1 program and for 10 (#1868). They were first planned as 2 for the home and the dashboard. A card says the next step of this person, so it reads the whole path with the reading rule, in one pass for all its programs. Each event gets its space and its community set before its policy is asked, as `SpaceController` does. The programs to go on with after the end take one query more on the page of a program and on the home, and the numbers above hold with it. The list that loads again at the return to the tab costs what the page costs. The editor of a new program reads no program, so its line about a course stays inside the number of the editor. A test counts the queries for 3 steps and for 60.

The catalog counts the steps with one grouped query. The total depends on the reader (4.2, point 2), so one query more finds the event and course steps that nobody can do now and that the reader did not do (`App\Support\StepsOnHold`). The same query brings what the reading rule needs of them: the event, the space and the access groups that open it. With such a step, it reads the role and the groups of the reader too, once for the whole page. So a card never shows a number that differs from the page.

## 7. The API

Paths are under `/api/v1/communities/{community}`, with cuids.

| Route                                                            | Ability          | What                                                                                                                                                  | Slice |
| ---------------------------------------------------------------- | ---------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------- | ----- |
| `GET /programs`                                                  | `programs:read`  | The programs that the caller sees, paginated, without steps                                                                                           | S1    |
| `POST /programs`                                                 | `programs:write` | 201. The title is enough. `stages` optional (S3)                                                                                                      | S1    |
| `GET /programs/{program}`                                        | `programs:read`  | The program with its path, as the caller sees it                                                                                                      | S1    |
| `PATCH /programs/{program}`                                      | `programs:write` | The fields, and with `stages` the whole path (S3). `expected_version` optional                                                                        | S1    |
| `PUT /programs/{program}/path`                                   | `programs:write` | The whole path (3.3). An entry with a `cuid` keeps its row. `expected_version` optional                                                               | S1    |
| `POST /programs/{program}/publish`, `DELETE /programs/{program}` | `programs:write` | 422 with the lines that stop it, 409 for another version; 204                                                                                         | S1    |
| `POST /programs/{program}/unpublish`                             | `programs:write` | Back to draft. Like `publish`, it raises the version                                                                                                  | S3    |
| `GET /program-targets?search=`                                   | `programs:write` | The picker: at most 20 items that the caller reads (8 of them courses), with the minutes from the text                                                | S3    |
| `GET /program-targets/at?space=&page=`                           | `programs:write` | The page, the lesson or the course behind an address of the community                                                                                 | S3    |
| `GET /program-targets/course/{space}`                            | `programs:write` | The sections and lessons of a course                                                                                                                  | S3    |
| `PUT`, `DELETE /programs/{program}/enrolment`                    | `programs:read`  | Start; leave, with `forget`                                                                                                                           | S4    |
| `PUT`, `DELETE /programs/{program}/steps/{step}/mark`            | `programs:read`  | 422 before a start, 403 for a closed step. For a lesson, the server marks the lesson. For a course, 422: "A course is done when its lessons are done" | S4    |
| `PUT`, `DELETE /programs/{program}/stages/{stage}/marks`         | `programs:read`  | "I know this already". The answer lists what it marked, and the `DELETE` takes this list                                                              | S4    |
| `PUT`, `DELETE /programs/{program}/stages/{stage}/result`        | `programs:read`  | "I have the result". The `PUT` answers 422 before a start and for a stage without a result                                                            | S5    |
| `POST /programs/from-course/{course}`                            | `programs:write` | 201, a draft. A token needs `pages:read` too. 422 for a course without a lesson and for one with more than 100                                        | S5    |
| `GET /programs/{program}/check`                                  | `programs:write` | The lines, each with a code, a text, the step that it leads to, and whether the editor asks. A token needs `groups:read` too                          | S7    |
| `POST /programs/{program}/archive`, `POST /programs/reorder`     | `programs:write` | The archive; the order of the catalog                                                                                                                 | S8    |
| `GET /api/v1/user/programs`                                      | `programs:read`  | "Your programs"                                                                                                                                       | S8    |

1. **Abilities.** `programs:read` is in the default set of a token, `programs:write` is not. The own progress needs the read ability only (ADR 0034, point 5). The facts of a target, and the mark of a lesson and of an event, also need the ability to read the kind (5.2). The picker needs `programs:write`, and gives a kind with the ability to read it only.
2. **Status codes.** 404 for a program that the caller cannot see, 403 for a member without `manage`, 400 for the shape of a body, 422 for a rule, 409 for a version. A target that the caller cannot read and one that does not exist get the same 422.
3. **A target** is `{ "type": "page", "cuid": "..." }` or `{ "type": "link", "url": "..." }`. An entry with its `cuid` and without `target` keeps its target, so a manager can save a path with a step that they cannot open. A `cuid` that is not in the program gives a 422. In an entry with its `cuid`, each missing field keeps the stored value, and null clears it. An entry with a new target takes only the words of the request.
4. **`ProgramStepResource`**: `cuid`, `type`, `title`, `minutes`, `required`, `only_if`, `can_open`, and for a person who started `done`, `is_new`. With `can_open`: `target` (cuid and slugs), the dates and the state of an event, the two numbers of a course. Without: `locked_space` or nothing, and `did_lessons` for a closed course where the person did a lesson. For a token without the ability of the kind, the fields of the target are null (5.2). For a manager: `gone`, and `own_title`, the title of the program alone (null: the title of the target shows). To keep the title of the target, a client sends `own_title` back as `title`, or no `title`. For a manager: `own_title`, `gone`, and with `can_open` also `target_title`, the title of the page (S3).
5. **`ProgramResource`**: the fields that the page shows, `can_start`, `counts`, and `progress` of the caller or null. Each stage has its own `counts` (`steps`, `minutes`, `done`) and `has_result` (S5). For every reader: `way_in`, the way to get access for a person outside the door who did not start (`link`, `locked_space` or `team`), else null; a list has the link only. For a person who completed the program, when nothing of `next_programs` is left to start: `other_programs`, with the `count` of the others that they can start and the title and the slug of the only one. For a manager: `state`, `door`, `access_groups` (null for a token without `groups:read`), `way_in_name`, `way_in_url`, `version`. A save takes `door`, `access_groups` (the whole list, 20 at most), `way_in_name` and `way_in_url`: 422 for a group that is not of the community and for half a link. The export of the community holds the four.
6. Each route has its OpenAPI text, its Bruno request, its mirror in `libs/common/src/lib/constants.ts` and its row in `ApiTokenAbilitiesTest`, in its slice. The parameters `program`, `step` and `stage` go in the list of `SecretAddressesTest`.

**Live updates** (S2). `ProgramsChanged`, `community.programs.changed`, on the channel of the community, with the cuid of the community only. It is sent after the commit of a change that the members can see. A draft sends nothing. The pages also load the program again at `community.space_tree.changed`.

**Notifications.** None. A new lesson already tells the members who started its course (`KnowiiNotificationKind::LessonNew`). For a new program the managers write a post: a person says it better.

**Limits**, constants in `App\Constants`: 50 programs in a community, 12 stages, 100 steps and 20 course steps in a program, 20 groups in a door, 3 programs marked "Start here", 3 links to next programs. The write and its count are in one transaction that locks the row of the community, and the save of a path locks its program. The requests have the limits of every route.

## 8. Personal data

| Data                                                          | Why                                | Until when                                                                     |
| ------------------------------------------------------------- | ---------------------------------- | ------------------------------------------------------------------------------ |
| The programs that a person started, and when                  | "Your programs"                    | They remove the program, leave the community or delete the account             |
| The step and the lesson that were open last in each, and when | "Continue"                         | The same. One value, replaced each time                                        |
| The steps and results marked as done, and when                | The state of the path              | They take the mark away, the item is deleted, they leave or delete the account |
| The day a program was completed                               | A later step does not take it away | As the first line                                                              |

Only the person reads it. `config/retention.php` gets a comment: this data lives with the membership and has no period of its own. The words of a program are content of the community, and their author is not stored.

1. **Before S4**, the progress of the lessons and the results of the quizzes leave the community export (a branch of its own, amends ADR 0034 and ADR 0038). A member finds them in the export of their own data, as today. "Only you see your progress" is then true for the whole program.
2. **The member export** gets `programs` in `activity.json` (the community, the program, the three dates, the step and the lesson that were open last) and `program_marks` (the item, the date). A title that the person cannot read any more is left out, and the cuid stays.
3. **The community export** gets `programs.json` in S2: the programs with their path, drafts included. Its readme says that the progress of the members is not in it.
4. **The privacy policy**, in S4, `resources/legal-templates/policy.md` and `deploy/knowii.net/legal/policy.md` together with the date:
   - Section 2, point 3, after "the lessons of a course that you marked as done": "the programs that you started, the step and the lesson that you opened last in each, the steps and the results that you marked as done, and the day you completed a program, which only you can read,".
   - Section 5: "The programs that you started and what you marked as done in them: while you are a member of the community, or until you remove them."
   - The list of data of the DPA, after the quizzes: "the programs that they started and what they marked as done in them".

## 9. The rules that hold, and their tests

| #   | The rule                                                                         | The test                                                                                                                                                                          |
| --- | -------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | A program gives no right to read                                                 | A member of the door without the group of the space gets the answer of the space, with and without `?program=`. An architecture test: only `ProgramPolicy` reads a program        |
| 2   | A closed step gives the fields of 5.2 only, in the page, the API and the outline | For each type, with a hidden space and with a space shown locked: the full answer has no word of the page, the event or the resource, and nothing of the space but `locked_space` |
| 3   | The total says nothing about a closed target                                     | A closed event that is cancelled, or over, gives the answer of a closed event to come                                                                                             |
| 4   | A manager adds only what they read                                               | A moderator outside a group: no result in the picker, and the 422 of an unknown cuid                                                                                              |
| 5   | A draft is known to the managers only                                            | The 404 of an unknown slug for a member, no entry in the navigation, no live event                                                                                                |
| 6   | The items of a program are of its community                                      | The database refuses each kind of another community                                                                                                                               |
| 7   | A person reads and changes their own progress only                               | No route has a user in it. A second account, the owner and a token of an operator get nothing of the first                                                                        |
| 8   | A web address opens outside the application, and "Continue" stays on the host    | Each other scheme is refused. The redirect for a link step is the page of the program                                                                                             |
| 9   | The words of a program are text                                                  | `PlainTextFieldsTest`, the nested fields too                                                                                                                                      |
| 10  | A person who leaves takes their progress with them                               | No row after a leave, also when a start or a mark runs at the same moment                                                                                                         |
| 11  | `?program=` gives nothing to a person who did not start the program              | The page with an unknown program, a draft and one of another community is the page without it                                                                                     |
| 12  | A request that is repeated gives one result                                      | Two starts, one enrolment. Two saves of one version, one 200 and one 409                                                                                                          |
| 13  | A program has a known cost                                                       | The limits, and the count of 6.8                                                                                                                                                  |
| 14  | "Continue" moves only when the person moves                                      | A partial reload of step 2 leaves the pointer at step 9. An event to come is passed                                                                                               |
| 15  | A mark is the person's own to take away                                          | After they leave the program, and when the step is closed                                                                                                                         |

The free preview has its own rules and tests ([free-preview.md](free-preview.md), section 12), and so has "Join" from a link (13.5). Rule 11 also lets a person who tries see the outline (5.3).

## 10. The people, step by step

The release test of the first version walks these, at 360 px and at 1920 px.

| Person                                    | What happens                                                                                                    |
| ----------------------------------------- | --------------------------------------------------------------------------------------------------------------- |
| A new member                              | "Getting started" has "Start with Notes that work". One press, "Start this program", and the first step is open |
| A member who comes back after three weeks | One press on "Continue", from the dashboard                                                                     |
| A member who knows half of it             | "I know this already" on two stages. "Continue" opens the first step that is new for them                       |
| A member outside the door                 | The stages with their results, "You can already open 4 of the 12 steps.", the link or "Ask the team"            |
| A manager with a course of 40 lessons     | "Make a program from this course", the results of the stages, the minutes of the videos, "Publish"              |

## 11. Cohorts and rooms: the model

The screens, the columns, the rights and the slices are in the [design of the cohorts](../cohorts/design.md), with [ADR 0108](../../adr/0108-a-cohort-is-one-run-of-a-program-with-its-hosts-and-its-spaces.md). This section is the model that they started from. The rooms have their [design](../rooms/design.md) (#1412).

### 11.1 The tables

| Table               | What it holds                                                                                                                                   |
| ------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| `cohorts`           | The program (with the community in the key), a title, the first and the last day, a time zone, the places or null, the state, and who can enter |
| `cohort_hosts`      | A cohort and a member. A host is any member that the managers name                                                                              |
| `cohort_members`    | A cohort and a member, unique. The date of the entry, and the date of the notice that they accepted (not null)                                  |
| `cohort_places`     | A cohort and a named person who did not say yes yet. It opens nothing                                                                           |
| `cohort_spaces`     | A cohort and a space of the community. A space is in one cohort at most                                                                         |
| `cohort_events`     | A cohort and an event of the community: a live session                                                                                          |
| `cohort_step_dates` | A cohort and a step, with the day it is planned for. A plan, never a lock. The locks by date stay a matter of the course (#1441)                |

Stored states: `draft`, `open` (people can enter), `closed` (nobody new). "Starts on", "Running" and "Ended" come from the dates.

### 11.2 Access

1. The cohort owns one access group (`access_groups.cohort_id`, unique, null for the groups of today), and only the cohort changes its members. Its spaces are spaces for this group. `SpacePolicy::view` stays the one reading rule and does not learn the word "cohort". The program still opens nothing.
2. At the end the people stay in the group, so they read everything. `SpacePolicy::contribute` gets one condition: the space is not in a cohort that ended. An end date for the access is the end date of a membership (#1452): off, and not in the first versions.
3. A person of an older cohort enters a newer one like everybody else.
4. A host has rights on their cohort only: its people, its sessions, the moderation of its spaces, the progress, the feedback. `CohortPolicy` asks for the row in `cohort_hosts` and the membership. The program, the groups and the settings of the community stay with the managers. The documentation says "host of a cohort" and "host of an event".

### 11.3 The path and the progress

1. One enrolment for a person and a program, alone or in a cohort. Nothing is lost when they enter a cohort later, and leaving a cohort does not end the program.
2. A step that arrived after the first day (`program_steps.created_at`) is "new" and optional for this cohort. The rows of 3.3 make this date true.
3. Before the entry, one page says: "The hosts of this cohort see which steps of this program you did, also before today, and the results that you send. Nobody else does. They do not see when you did a step, your quizzes, the pages that you open, or anything from other programs. The people of this cohort see your name and that you are in it. It ends when you leave the cohort, and 30 days after its last day." The entry needs a yes, and its date is stored. Hosts read through one class that asks for this row.
4. A result (a text with links) and the feedback of a host live in a table of their own, on a stage. A result on a step can come later. Alone, a result is private.

### 11.4 Sessions and rooms

1. A live session is an event, with its date, answers, calendar file, notes and replay (ADR 0053). A cohort makes its sessions in one batch, without the series of #1443.
2. A room belongs to an event or to a space, never to a cohort: `rooms` with `event_id` or `space_id`, exactly one (ADR 0014). The [rooms design](../rooms/design.md) (approved on 2026-12-27) needs no table `rooms`: a room is the place of an event, and one of a space comes later (its section 5).
3. Who enters a room asks `EventPolicy` or `SpacePolicy`. The end of an access ends the place in the room, where `LiveConnections` ends the live connections today (ADR 0075).
4. An instance without a media server has no rooms, and an event keeps its meeting address.
5. Who was in a room is not stored. The design of the rooms decides the words of the privacy policy on recordings before any build.

### 11.5 What the first version does for it now

| A cohort needs                             | The first version has                                                                |
| ------------------------------------------ | ------------------------------------------------------------------------------------ |
| To point at a program and at a step        | Unique `(id, community_id)` on both, `(id, program_id)` on the steps                 |
| To know when a step arrived                | A row per target, and its `created_at`                                               |
| One progress, alone or in a cohort         | One enrolment, and marks on the items                                                |
| The newest content                         | No copy                                                                              |
| Spaces for its people                      | Nothing to undo: the groups open, the program does not                               |
| Hosts who read the progress after a notice | One class reads the progress, for one person                                         |
| A result on a stage or on a step           | A tick on a stage. The step has a row and a cuid, and gets its tick with the results |

## 12. The slices

One branch each, in this order: S1, S2, S3, S4, S6, S5, S7, S8. S6 comes before S5: the program beside a step is what a member feels at each step, and it works with the kinds of step that exist then (pages, lessons and links). S5 adds its own kinds to the bar. The names of the slices stay. **S** is about one part of a day for one builder, **M** one full day. Each has its OpenAPI, its Bruno requests, its rows in the roles and in `documentation/architecture/`, its limits, and the update of the state line of this design.

0. **The prerequisite** (S), before S4: the progress of the lessons and the results of the quizzes leave the community export (section 8, point 1). Files: `ExportCommunity`, its readme, the runbook, `backend.md`, ADR 0034 and ADR 0038. Tests: `CommunityExportTest`, `UserExportTest`.
1. **S1, a program by the API** (M): create, save the path, publish, delete and read, with pages, lessons and links, in one stage. Files: one migration, the enums, three models, `ProgramPolicy`, `ReadableSpaces`, `ProgramPaths`, five actions, `ProgramApiController`, three resources, the client library. Tests: rules 1, 2, 4 to 6, 8, 9, 12, 13.
2. **S2, the page of a program** (S): the page and the catalog, read only, the entry in the navigation, the live event, `programs.json`. Files: `ProgramController`, `Pages/Programs/Index.tsx` and `Show.tsx`, the components of a stage and a step, `CommunityShell`, `ExportCommunity`. Tests: 5.3, `SpaceNavigationCallersTest`, `LiveUpdatePayloadsTest`, `CommunityExportTest`, the stories.
3. **S3, the small editor** (M): the promise, the path, the picker with several choices, the minutes from the text, the order, publish and back to draft, 409. Files: `Pages/Programs/Edit.tsx`, `PathEditor`, `StepPicker`, the picker routes. Tests: a path of 40 lessons with the keyboard alone, rule 4, the leave guard.
4. **S4, start and "Continue"** (M): the enrolment, the marks, "I know this already", "Continue", the completion, "Start here", the step in "Getting started", the export of the person, the privacy policy. Files: one migration, the actions, `ProgramCompletion`, `NextStep`, `GettingStarted`, `Community::removeUser`, `ExportUser`, the legal texts. Tests: 4.1 to 4.4 as tables of cases, rules 7, 10, 14 (without the page visit), 15, `HostedLegalTextsTest`, `LegalTemplatesTest`.
5. **S6, the program beside the step** (M): `ProgramContext`, the outline, the bar, "Next", the line without the parameter, the pointer at a visit, for the kinds of step that exist (pages, lessons, links). Files: the page controllers and their pages. Tests: rules 11 and 14, the next step in another space, the page without the parameter.
6. **S5, every kind of step, and stages** (M): the new kinds, also in the bar of S6: courses, events, resources, spaces, several stages, the results, "Make a program from this course". Tests: 3.6 and 4.2 for each kind, rules 2, 3, 6 and 13 again, and two that one stage cannot reach: a stage that is in the body twice (422), and a step that moves to another stage and keeps its row, also when its old stage goes.
7. **S7, the check, the door and its link** (M): `ProgramCheck`, `access_group_program`, the page of the person outside. Tests: each line of the check, the names of the groups, the last group of a door.
8. **S8, "Your programs" and "What comes next"** (S): the page, the card of the home, the start page, the user menu, the links, the archive, the order of the catalog. The words for a program that goes while its page is open (6.6, point 6). Tests: two communities, a link to a draft is not shown, the queries.

The free preview and "Join" from a link have their slices in [free-preview.md](free-preview.md), section 14: J (S, #1883) goes with S7 or alone, P1 (M, a free lesson) after S5, then P2a (M, the member who tries) and P2b (M, the tools of the creator) after S7 and P1.

After S4, a team can give one real path to one real member, and after S6 the program goes with them from step to step. S1 to S8 are the first version.

## 13. Later, and where each attaches

1. **A program as the landing after a join.** The setting "New members" names a program beside a space, and `Landing::afterJoin` sends the member to its page when they can start it.
2. **Visitors.** A switch on each program, `shown_to_visitors`, off by default, in a community with a public page (`PublicCommunity::exists`, asked at each read). A visitor sees the promise, the stages, the results and the link, with the steps in public spaces open and the others as in 5.2, without a lock screen. An event that is over shows its date and counts, so the page says nothing about a replay. The action is "Join to start this program", and the join comes back to it: the page joins the group `auth.optional`, `Landing::ROUTES` and the target rule of `Landing`. The page follows the setting for search engines. #1811 decides the locked spaces for visitors. The free lessons for visitors come at the same time, as a second choice on the lesson ([free-preview.md](free-preview.md), section 15).
3. **Counts for the managers.** How many people started, completed, and did each step. From 10 people, rounded down to a multiple of 5, computed once a day. No name, list, filter, export or date. They hold only the people who started after the page said, under "Start this program": "The team sees rounded numbers, without names." The privacy policy says the same.
4. **"Ask for access"**, with a queue: with #838, one queue and two doors. It is the first design after this one.
5. **An archived program with a link to the new one**: `replaced_by_id`, cleared by "Publish again".
6. **The change list, corrections first.** A lesson that was corrected shows nothing today to a person who did it, and "New" does not cover this. A table of changes, written by the managers, and a block on the page.
7. **"Trial" on a step, and an archived step with a link to the new way**: a state on `program_steps`.
8. **A section as a step.** The picker adds the lessons of a section at once. A step that follows a section needs a rule for what is in it.
9. **A way to leave the view of a program on a lesson.** The space of the lesson has it already.
10. **A map of the programs**: `program_links` holds the graph.
11. **A post, or a member, as a step**: a column and a kind each. A step to the space does it today.
12. **A cover image and a rich text**: `upload_usages.program_id` and a Markdown field.
13. **A program as files** (#1837), **copies of programs** (#1450), **a personal path** (#1524).
14. **Tools and events for other programs**: the MCP server (#1189) gets "list my programs", "my next step" and "mark a step" from section 7. The webhooks (#1426) can say "program published" and "program completed".

Not planned: certificates, points, streaks, badges, reminders about a pause, locks in a program, a price on a program. An offer sells the group of its door ([Access, plans and sales](../access-plans-sales/design.md), 6.6, approved and not built).

## 14. Choices

Decided here. The owner can overrule each one.

1. A closed step counts in the total, and the page has an end for the person who did all that is open (4.2, 4.3). Refused: a total of the open steps only, which calls a part of the path complete.
2. The managers write the title of a closed step, or the line shows its type only (5.2). Refused: the title of the target for everyone.
3. One save for the whole path (6.5). Refused: each row by itself, which shows a path that is half changed.
4. No notification (section 7).
5. No cover and no rich text (13, point 12). The outcome in large text does more.
6. "I have the result" does not decide on a stage (4.2).
7. The door is asked at the start only (4.4).
8. A step whose target is deleted stays for the managers (3.3), an exception to ADR 0014.
9. The database checks the community of a target (section 3).
10. The progress of the members is in no export but their own (section 8).
11. The program is in the address of a step (6.3). Refused: guess it from the enrolments, because a lesson can be in two programs. A line points at it.
12. "Next" marks a lesson, a page and a resource, and says so. It never marks an event or a space (4.1).
13. "I know this already" is a mark like any other: the person decides what they know (4.1).
    So its lessons count as lessons done for the notifications of a new lesson too, as a mark on the page of the lesson does.
14. An event that is a draft is not shown at all (3.6). Refused: a closed step that no offer can open.
15. A change of target is a new step (3.3).
16. At most 3 programs are marked "Start here" (section 7). The home has no card for the people who started none (6.4).
17. No programs in a personal community (5.1).
18. No new right: the people who manage the spaces write the programs (5.1).
19. Visitors and counts come after the first version (section 13).
20. The time shows only when every counting step has one (6.2).
21. "Back to draft" is possible when people started. The question always has the same words, so it tells nobody that somebody did: "People who started it cannot open it until you publish it again. Their progress stays." (3.6, #1864)
22. The window says the end one time. The top of the page says it with the day. When the top is out of the window at the last mark, a line under the list says it too: "You completed this program. You now have: ..." with "See the other programs", or "You did everything that is open for you." with "How to get access". When both are out of the window, a message says it. A screen reader always gets the line. The page does not scroll, and the focus stays on the number (6.2, #1864).
23. An undo takes the day of the completion back within 24 hours only (4.2, #1864). Refused: at any time, because a person who takes a mark back a year later would lose the day.
24. The link is for a person outside a door with groups only (6.2, 6.5, #1867). Refused: a link on a program for every member, because nobody is outside it.
25. The check asks one question at most, and only before a publication (6.5, #1867). Refused: a question at each save.
26. The check is beside the path at 1280 px, where the path is 600 px wide (6.5, #1867). Refused: a closed box above the path at that width, because nobody would see it change after a save.

The choices about the free preview and about "Join" from a link are in [free-preview.md](free-preview.md), section 16.

## 15. The existing issues

| Issue | Title in short                                     | What happens                                                                                                                                                  |
| ----- | -------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| #1835 | Epic: programs and cohorts                         | Stays the epic, with one issue for each slice                                                                                                                 |
| #335  | Manage community billing                           | Changed on 2026-12-27: the sales of a community and the record of its payments ([Access, plans and sales](../access-plans-sales/design.md), 6.8 and 6.9)      |
| #613  | Integrate Stripe                                   | Changed on 2026-12-27: the first provider for the offers of a community (the same design, 6.3)                                                                |
| #869  | Selling access to a community                      | Changed on 2026-12-27: offers and purchases, which give access groups. The program keeps its door (the same design, 6.1 to 6.6)                               |
| #838  | Request to join a public community                 | Changed: one queue for "ask to join" and "ask for access to a program"                                                                                        |
| #1189 | MCP server                                         | Linked: the routes of section 7                                                                                                                               |
| #1334 | Uploaded lesson videos                             | Linked, not needed                                                                                                                                            |
| #1410 | Courses overview                                   | Changed: a list of the courses. It takes "Continue", the closed line and the counts of this design                                                            |
| #1412 | Live rooms                                         | Linked: the design after this one (11.4)                                                                                                                      |
| #1413 | Events: places, waitlist, public page, paid events | Changed: the paid events go, and the waitlist shares the queue of #838. A paid event is not in the first version of the sales (section 13 of the same design) |
| #1418 | AI agents for a community                          | Linked: an agent reads a path through `ProgramPaths`, with the rights of the person who asks                                                                  |
| #1426 | Webhooks                                           | Linked: two events of programs, later                                                                                                                         |
| #1440 | Comments on lessons                                | Linked: the same comments with and without a program (ADR 0097)                                                                                               |
| #1441 | Courses: drip, order, video completion             | Changed: the watching of a video goes. The dates and the locks stay a matter of the course                                                                    |
| #1443 | Recurring events, calendar                         | Linked: the sessions of a cohort are events                                                                                                                   |
| #1450 | Duplicate a space                                  | Changed: a cohort needs no copy of a course. The use that stays is a space of the same shape for a new cohort                                                 |
| #1452 | End date of a group membership                     | Linked: the end date of the access of a cohort                                                                                                                |
| #1453 | Captions and transcripts                           | Linked, no change                                                                                                                                             |
| #1459 | Course dashboard, with names                       | Changed: counts without names. Names exist only for the hosts of a cohort, after the notice                                                                   |
| #1460 | Quiz options                                       | Changed: the free text with feedback becomes the result of a stage or a step (11.3). The rest stays                                                           |
| #1461 | Course spaces: draft state, publish step           | Linked: a draft course is one more closed step. The waitlist goes to #838                                                                                     |
| #1482 | Notifications of events                            | Linked: a session has the reminders of its event                                                                                                              |
| #1524 | Personal knowledge layer                           | Linked: a personal path                                                                                                                                       |
| #1810 | Lock screen with the outline of a course           | Linked: it stays, for a course alone                                                                                                                          |
| #1811 | Lock screen for visitors                           | Linked: it decides the rule for visitors for both                                                                                                             |
| #1837 | Take a course along                                | Linked: a program uses the same export, for the steps that the person reads                                                                                   |
| #1838 | Library of templates by the members                | Linked: an item can become a kind of step later                                                                                                               |
| #1881 | Free preview lessons                               | Its own design: [free-preview.md](free-preview.md)                                                                                                            |
| #1883 | "Join" from a link to a program                    | The same design, section 13                                                                                                                                   |
