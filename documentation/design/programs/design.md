# Programs and cohorts design for the Knowii Platform (2026-12-25)

Status: Proposed (2026-12-25), not approved. Tracking issue: #1835. Decision record: [ADR 0085](../../adr/0085-a-program-points-at-its-steps-and-opens-nothing.md), proposed too. Cohorts get their own decision record before their build (section 13).

A program is a guided path through what a community already has: an outcome, some stages, and in each stage a few steps that point at a course, a lesson, a page, an event, a resource, a space or a link. The first version serves one person: the member who does not know where to start. They open one page, they see the path, and there is always one next step.

This design has two depths. Programs (sections 2 to 12) are complete and ready to build. Cohorts and rooms (section 13) have a model only, deep enough to show that the first version blocks nothing of them.

Decided by the owner on 2026-12-25, and respected here:

1. The first version serves the member who does not know where to start. The managers get only the tools that this page needs. Cohorts come second.
2. A program is an object of a community, above the spaces: an ordered list of steps that point at what exists. Nothing is copied. A lesson done once is done everywhere.
3. A program has stages, and a stage has steps. A stage has a short text and one result that proves it is done. A step is required or optional, and only the required steps count. A program with one stage shows no stage title.
4. Two doors: every member, or the members of access groups. A person outside the groups sees the page with its stages, and the link to the offer when there is one. The platform sells nothing.
5. A cohort is one run of a program. It shows the newest content. A step that arrives during the run shows as "new" and is optional for that cohort.
6. When a cohort ends, its people keep all of it to read, and its spaces close for new posts.
7. The live sessions of a cohort happen in rooms inside the platform (#1412). The order of the build is programs, rooms, cohorts.
8. The bar is a world class experience. What is not excellent does not ship: the scope gets smaller before the quality gets lower.
9. Alone in a program, only the person reads their progress. In a cohort, its hosts read it too, after a clear notice. The managers of a program see counts for each step, without names, above a minimum number of people.
10. A step can ask for a result, with the feedback of a host: built with the cohorts. The first version has the tick "I have the result".
11. The links between programs ("Start here", "What comes next") are advice, never a lock.

Every other point is decided here and listed in section 16, "Choices", so that the owner can overrule it.

## 1. Facts about `main` at `6b6b0456`

Read in the repository, not run, except the last point.

1. `SpacePolicy::view` is the one reading rule (`app/Policies/SpacePolicy.php:30`): a public space for everyone (a chat space only for signed-in people), a members space for the members, a groups space for its groups, the owner and the admins. `EventPolicy::view` adds the drafts (`app/Policies/EventPolicy.php:29`), `viewReplay` keeps the replay for the members (line 104).
2. `NotificationAccess::viewableSpaces` already asks `SpacePolicy::view` for every space of a community with a fixed number of queries: the spaces, their groups and their space groups are loaded at once, and the roles are read once (`app/Support/NotificationAccess.php:56`, `app/Support/CommunityRoles.php:38`).
3. A space without access is either hidden or shown locked. A locked space shows `LockedSpaceResource` and its lock screen only, to the members for whom `SpacePolicy::viewLocked` passes (`app/Policies/SpacePolicy.php:105`, [ADR 0082](../../adr/0082-a-space-for-access-groups-can-show-locked.md)).
4. A lesson is a page of a course space, and a section is a page too (`pages.kind`). A page, an event and a resource never move to another space: only the create actions and the duplicate of an event write `space_id` (`app/Actions/Pages/CreatePage.php:58`, `app/Actions/Events/CreateEvent.php:82`, `app/Actions/Events/DuplicateEvent.php:52`, `app/Actions/Resources/CreateCommunityResource.php:100`). A space moves between space groups and changes its access (`UpdateSpace`), and its type never changes. A slug stays after a rename.
5. `pages`, `events`, `community_resources` and `spaces` each have a `community_id` that is never null. An event is a draft, published or cancelled, and "past" comes from `ends_at` (`app/Models/Event.php:216`). A page has no draft state.
6. `DeleteSpace` deletes the row of the space, and the database deletes its content by cascade, without Eloquent events (`app/Actions/Spaces/DeleteSpace.php:30`).
7. The progress of a course is one row per lesson done, in `lesson_progress`, unique on the member and the page ([ADR 0034](../../adr/0034-course-progress-per-member.md)). `TrackLessonProgress` refuses a page that is not a lesson. A quiz that is passed marks its lesson through the same action (`app/Actions/Quizzes/AttemptQuiz.php:75`). `CourseProgress::for` reads one course with two queries (`app/Support/CourseProgress.php:19`).
8. A lesson that arrives later counts in the course, so a course that was done is not done any more (ADR 0034, consequence 1).
9. The answers to an event are deleted 90 days after it (`config/retention.php:44`), so an answer cannot say that a step is done.
10. `Community::removeUser` deletes what a membership left behind, table by table (`app/Models/Community.php:436`): the groups, the lesson progress, the quiz results, the answers to events.
11. The page of a lesson has the outline of its course: a column from 1600 px, a disclosure on a smaller screen (`apps/knowii/src/Components/SpacePages/CourseOutline.tsx:10`). "Next" marks the lesson as done first (`apps/knowii/src/Pages/SpacePages/Show.tsx:159`).
12. The members have links above the spaces in the community shell: Messages, Members, Reports (`apps/knowii/src/Components/Spaces/CommunityShell.tsx:174`). A page in this shell needs the navigation, and `tests/Unit/SpaceNavigationCallersTest.php` lists every caller of `SpaceTree::forNavigation`.
13. The pages that a visitor may open are the named GET routes of the group `auth.optional` in `routes/web.php`, and `Landing::ROUTES` holds the same list (`app/Support/Landing.php:37`, compared by `tests/Feature/LandingTest.php`).
14. `CommunityPolicy::manageSpaces` is for the owner, the admins and the moderators with `manage_spaces`, a right that is off by default (`app/Policies/CommunityPolicy.php:62`).
15. There is no search in the content of the platform (#123), and no service worker: a page needs the network.
16. [ADR 0014](../../adr/0014-explicit-foreign-keys-instead-of-polymorphic-relations.md): one nullable foreign key per kind of item, and a check that exactly one is set. [ADR 0081](../../adr/0081-a-report-opens-a-moderation-case-per-item.md) has the one exception today: a case outlives its item, so its columns are `nullOnDelete` with "at most one".
17. The database is PostgreSQL 18 everywhere ([ADR 0008](../../adr/0008-postgresql-only.md)). The form of the keys and of the target checks of section 4 was run on it, on temporary tables with fewer columns, in a transaction that was rolled back: an item of another community, a stage of another program, two targets and a wrong kind are refused, and the deletion of a page, a space, a step, a program and a community gives the results of 4.9.

## 2. People, tasks and words

### 2.1 Who comes here, and for what

| Person                                  | Their question                               | What answers it                                                                     |
| --------------------------------------- | -------------------------------------------- | ----------------------------------------------------------------------------------- |
| A new member                            | "There is so much here. Where do I start?"   | One program marked "Start here", with one line that says for whom                   |
| A member who comes back after two weeks | "Where was I?"                               | One button, "Continue"                                                              |
| A member in the middle of a lesson      | "Where am I in the whole, and what is next?" | The outline of the program beside the lesson, and the next step, in any space       |
| A member who knows a part of it already | "Do I need this one?"                        | "Only if ..." on an optional step, and any step can be opened in any order          |
| A member without access to some steps   | "What would I get, and how?"                 | The stages with their results, the closed steps, and the link to the offer          |
| A manager who wants to guide people     | "How do I turn what we have into a path?"    | The editor: pick what exists, put it in order, check, publish                       |
| A manager of a program that lives       | "Does the path still work?"                  | The check, always up to date: closed steps, steps that are gone, steps without time |

### 2.2 The words on the screen

| Word                 | Meaning                                                                                  |
| -------------------- | ---------------------------------------------------------------------------------------- |
| Program              | A path to one outcome                                                                    |
| Stage                | A part of a program, with one result that proves it is done                              |
| Step                 | One thing to do or to read: it points at something that exists                           |
| Start here           | The mark on the programs for the people who do not know where to start                   |
| Start this program   | The button that puts a program in "Your programs"                                        |
| Continue             | The one button that leads to the next step                                               |
| Your programs        | The programs that the person started                                                     |
| What comes next      | The programs that the managers advise after this one                                     |
| I have the result    | The tick on a stage                                                                      |
| Not open for you yet | A step that the person cannot open, whatever the reason                                  |
| Cohort, Host         | One run of a program with a group of people; the member who leads it (later, section 13) |

The code uses the same words: `Program`, `ProgramStage`, `ProgramStep`. The row of a member who started a program is an enrolment in the code (`ProgramEnrolment`), and the screens never say "enrolment". The rule that says who can start is the door (`programs.door`), and the screens say "Who can start this program". "Journey", "module" and "curriculum" are not words of the interface or of the code.

## 3. The rule and its consequences

**A program points at things. It never opens them.**

1. Every read of a target asks its own rule: `SpacePolicy::view` for a space, a page, a lesson and a resource, `EventPolicy::view` for an event. No code reads "is in the program" as a right to read.
2. The door says who can start a program. It gives no group, no space and no lesson. To start is a choice, not an access.
3. Nothing is copied. A step holds the place of its target in the path, and the title, the text and the address of the target are read live.
4. A lesson done once is done everywhere: the state of a step comes from its target, never from the program.
5. The server decides what a person sees of a step. A step that they cannot open leaves the server without the title, the address or the state of its target.
6. The advice never locks: a member opens any open step in any order, the optional ones too.

## 4. The data model

Names follow [the naming conventions](../../conventions/naming.md). Every table has `id`, `cuid`, `created_at` and `updated_at`, except where a line says "no cuid". The value lists of the checks are literals in the migrations. The new unique indexes on tables that exist (4.8) and the new column checks follow the steps of `2026_12_20_100000_create_space_lock_screens.php`.

**The same community, by the database.** Today the actions check that two items belong to the same community, and the database does not ([ADR 0041](../../adr/0041-access-groups-open-space-groups.md)). A program points at many items of other people, so here the database checks it: each foreign key to a target holds the community too, `(page_id, community_id)` to `pages (id, community_id)`. The same way, a step belongs to a stage of its own program: `(program_stage_id, program_id)` to `program_stages (id, program_id)`.

### 4.1 Table `programs`

| Column              | Type          | Rule                                                                                                           |
| ------------------- | ------------- | -------------------------------------------------------------------------------------------------------------- |
| `community_id`      | bigint        | Not null, to `communities`, cascade. Unique `(id, community_id)`, for the keys that point here                 |
| `title`             | varchar(100)  | Not null, 3 to 100 characters, one line of plain text                                                          |
| `slug`              | varchar(128)  | Not null, unique `(community_id, slug)`. It never changes after a rename                                       |
| `emoji`             | varchar(16)   | Null: no emoji. The rule of the emoji of a space                                                               |
| `outcome`           | varchar(200)  | Null in a draft. "At the end, you have ...": one line of plain text                                            |
| `description`       | varchar(1000) | Null. Plain text of several lines: for whom, how it works                                                      |
| `state`             | varchar(16)   | Not null, `draft`, `published` or `archived` (check), `draft` by default                                       |
| `door`              | varchar(16)   | Not null, `members` or `groups` (check), `members` by default                                                  |
| `offer_name`        | varchar(80)   | Null. The words of the link to the offer                                                                       |
| `offer_text`        | varchar(200)  | Null. One line under it                                                                                        |
| `offer_url`         | varchar(2048) | Null. `http` or `https` (the rule `RULE_WEB_ADDRESS`)                                                          |
| `start_here_for`    | varchar(160)  | Null: the program is not marked. Else the line that says for whom ("You are new to notes")                     |
| `shown_to_visitors` | boolean       | Not null, false by default (slice P9)                                                                          |
| `position`          | integer       | Not null: the order in the catalog                                                                             |
| `version`           | integer       | Not null, 1 by default: one more at each save of the program or of its path, for the 409 of section 8          |
| `published_at`      | timestamp     | Null while the program was never published                                                                     |
| `replaced_by_id`    | bigint        | Null. `(replaced_by_id, community_id)` to `programs (id, community_id)`, `ON DELETE SET NULL (replaced_by_id)` |

Checks:

1. `programs_offer_check`: `(offer_name IS NULL) = (offer_url IS NULL) AND (offer_text IS NULL OR offer_url IS NOT NULL)`.
2. `programs_published_check`: `state = 'draft' OR (outcome IS NOT NULL AND published_at IS NOT NULL)`.
3. `programs_replaced_by_check`: `replaced_by_id IS NULL OR (replaced_by_id <> id AND state = 'archived')`.

The mark and its line are one column, so a marked program always says for whom.

### 4.2 Table `access_group_program` (the groups of the door)

`community_id`, `program_id`, `access_group_id`, unique `(program_id, access_group_id)`, index on `access_group_id`. Two keys with the community: to `programs` and to `access_groups`, both cascade. No cuid and no timestamps, like `access_group_space`. The rows stay when the door goes back to `members`, so that a manager who changes their mind types nothing again.

### 4.3 Table `program_stages`

| Column         | Type         | Rule                                                                                                                     |
| -------------- | ------------ | ------------------------------------------------------------------------------------------------------------------------ |
| `community_id` | bigint       | Not null                                                                                                                 |
| `program_id`   | bigint       | Not null. `(program_id, community_id)` to `programs`, cascade. Unique `(id, program_id)` and unique `(id, community_id)` |
| `position`     | integer      | Not null                                                                                                                 |
| `title`        | varchar(100) | Null: allowed while the program has one stage, or is a draft                                                             |
| `text`         | varchar(500) | Null. Plain text of several lines: why this stage                                                                        |
| `result`       | varchar(200) | Null in a draft. One line: what the person has when the stage is done ("Ten notes that link to each other")              |

### 4.4 Table `program_steps`

| Column                  | Type          | Rule                                                                                                                     |
| ----------------------- | ------------- | ------------------------------------------------------------------------------------------------------------------------ |
| `community_id`          | bigint        | Not null                                                                                                                 |
| `program_id`            | bigint        | Not null. `(program_id, community_id)` to `programs`, cascade. Unique `(id, program_id)` and unique `(id, community_id)` |
| `program_stage_id`      | bigint        | Not null. `(program_stage_id, program_id)` to `program_stages (id, program_id)`, cascade                                 |
| `position`              | integer       | Not null: the place in the stage                                                                                         |
| `kind`                  | varchar(16)   | Not null: `space`, `page`, `event`, `resource` or `link` (check). It never changes                                       |
| `space_id`              | bigint        | Null. `(space_id, community_id)` to `spaces`, `ON DELETE SET NULL (space_id)`                                            |
| `page_id`               | bigint        | Null. `(page_id, community_id)` to `pages`, `ON DELETE SET NULL (page_id)`                                               |
| `event_id`              | bigint        | Null. `(event_id, community_id)` to `events`, `ON DELETE SET NULL (event_id)`                                            |
| `community_resource_id` | bigint        | Null. `(community_resource_id, community_id)` to `community_resources`, `ON DELETE SET NULL (community_resource_id)`     |
| `url`                   | varchar(2048) | Null. `http` or `https`                                                                                                  |
| `title`                 | varchar(120)  | Null: the title of the target. A link has one always                                                                     |
| `minutes`               | smallint      | Null, or 1 to 1440 (check)                                                                                               |
| `required`              | boolean       | Not null, true by default                                                                                                |
| `only_if`               | varchar(160)  | Null. The line of an optional step: "Only if you use a tablet"                                                           |

Checks and indexes:

1. `program_steps_one_target`: `num_nonnulls(space_id, page_id, event_id, community_resource_id, url) <= 1`.
2. `program_steps_target_of_kind`: each target column is null unless `kind` is its kind, and `(url IS NOT NULL) = (kind = 'link')`.
3. `program_steps_link_title`: `kind <> 'link' OR title IS NOT NULL`.
4. `program_steps_only_if`: `only_if IS NULL OR NOT required`.
5. `program_steps_minutes`: `minutes BETWEEN 1 AND 1440`.
6. Unique `(program_id, space_id)`, `(program_id, page_id)`, `(program_id, event_id)`, `(program_id, community_resource_id)`: an item is once in a program. Null values do not collide.
7. An index on each target column, for the deletions.

**Five kinds, one per table of targets.** A course is a space of the type `course`, and a lesson is a page of a course space. The type of a space never changes (fact 4), so the kind of a step stores nothing that the target already says. The API and the screens give the finer word in `type`: `course`, `lesson`, `page`, `event`, `resource`, `space` or `link`.

**A step that is gone.** When the target is deleted, the step stays with no target. "At most one" replaces "exactly one" here, as for a moderation case (fact 16), and ADR 0085 amends ADR 0014 for this table. A step without its target is not a link, so `kind <> 'link'` and four null columns mean "gone". The members do not see it and it does not count. The managers see it in the editor, with its place and its own words, and choose a new target or remove it. With a cascade, the path would get shorter and nobody would know why.

### 4.5 Table `program_links` ("What comes next")

`community_id`, `program_id`, `next_program_id`, `position`, `for_whom` varchar(160) not null. Two keys with the community to `programs`, both cascade. Unique `(program_id, next_program_id)`. Check `program_id <> next_program_id`. No cuid: the pair names the row.

A circle is allowed: "A, then B" and "B, then A" are two pieces of advice, and no code follows the links on its own.

### 4.6 Table `program_enrolments`

| Column             | Type      | Rule                                                                                                                                 |
| ------------------ | --------- | ------------------------------------------------------------------------------------------------------------------------------------ |
| `user_id`          | bigint    | Not null, to `users`, cascade                                                                                                        |
| `community_id`     | bigint    | Not null                                                                                                                             |
| `program_id`       | bigint    | Not null. `(program_id, community_id)` to `programs`, cascade. Unique `(user_id, program_id)`                                        |
| `started_at`       | timestamp | Not null                                                                                                                             |
| `last_step_id`     | bigint    | Null. `(last_step_id, program_id)` to `program_steps (id, program_id)`, `ON DELETE SET NULL (last_step_id)`                          |
| `last_page_id`     | bigint    | Null. The lesson that was open last in a course step. `(last_page_id, community_id)` to `pages`, `ON DELETE SET NULL (last_page_id)` |
| `last_activity_at` | timestamp | Not null: the order of "Your programs". Replaced each time, no history                                                               |
| `completed_at`     | timestamp | Null. Written once, never taken away by a change of the program                                                                      |

No cuid: the rows are private to their member and never exposed one by one, like `lesson_progress`. Indexes: `(community_id, user_id)` for `removeUser`, `(user_id, last_activity_at)` for "Your programs", and `program_id` first in a third one for the counts.

### 4.7 Table `program_marks` (what a member marked as done, beside the lessons)

| Column                  | Rule                                                                        |
| ----------------------- | --------------------------------------------------------------------------- |
| `user_id`               | Not null, to `users`, cascade                                               |
| `community_id`          | Not null, to `communities`, cascade                                         |
| `space_id`              | Null. With the community, to `spaces`, cascade                              |
| `page_id`               | Null. With the community, to `pages`, cascade                               |
| `event_id`              | Null. With the community, to `events`, cascade                              |
| `community_resource_id` | Null. With the community, to `community_resources`, cascade                 |
| `program_step_id`       | Null. With the community, to `program_steps`, cascade: a step of kind link  |
| `program_stage_id`      | Null. With the community, to `program_stages`, cascade: "I have the result" |
| `marked_at`             | Not null                                                                    |

Exactly one of the six is set (check `program_marks_one_item`), as ADR 0014 asks. Unique on `(user_id, <column>)` for each. Index `(community_id, user_id)`. No cuid.

A mark belongs to the item, not to the program: a page that is a step of two programs is done in both. Lessons have no mark: `lesson_progress` is the one place that says that a lesson is done, and `MarkProgramStep` refuses to write a second truth.

### 4.8 Columns and indexes on other tables

Unique `(id, community_id)` on `spaces`, `pages`, `events`, `community_resources` and `access_groups`. They exist only for the keys above. No other table changes in the first version: no new item in `upload_usages` and none in `notifications`.

### 4.9 What happens when something changes

| Change                                                        | The step, for the members                                                                                       | The managers                                                            | What the member did                                                                               |
| ------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------- |
| The target is renamed                                         | The new title, at the next read                                                                                 | Nothing to do                                                           | Kept                                                                                              |
| The space moves to another space group, or its access changes | The step follows the new rule: open, or "Not open for you yet"                                                  | The check says for whom it is closed                                    | Kept. A lesson that was done stays done, also when it closes                                      |
| The event goes back to draft                                  | "Not open for you yet"                                                                                          | The check says "This event is a draft"                                  | The mark is kept                                                                                  |
| The event is cancelled                                        | Shown with "Cancelled". It does not count, and "Continue" goes past it                                          | The check says it                                                       | The mark is kept                                                                                  |
| The event is over and has no replay                           | Shown with "Over". It does not count until a replay is there                                                    | The check says "Over, without a replay"                                 | The mark is kept                                                                                  |
| A lesson is added to a course                                 | The course step is open again, with "1 new lesson"                                                              | Nothing to do                                                           | The program that was completed stays completed                                                    |
| The last lesson of a course goes                              | The course step does not count until it has a lesson                                                            | The check says "This course has no lesson"                              | Kept                                                                                              |
| The page, event, resource or space is deleted                 | The step is not shown and does not count                                                                        | The step shows as gone, in its place, until they repair it or remove it | The progress on the item goes with it, by cascade                                                 |
| A step is removed from the program                            | Not shown                                                                                                       | They chose it                                                           | The mark on a page stays (it is about the page). The mark on a link goes                          |
| A step is added                                               | Shown, and marked "New" for a person who started before it arrived and did not do it                            | They chose it                                                           | The program that was completed stays completed                                                    |
| A stage is removed                                            | Its steps go with it, after a question in the editor                                                            | They chose it                                                           | As a removed step. The tick on the result goes                                                    |
| The program goes to the archive                               | Not in the catalog. Its page stays, with a banner and the link to the new program. A person who started goes on | "Publish again" brings it back                                          | Kept                                                                                              |
| The program is deleted                                        | Its address is a missing page                                                                                   | A question first                                                        | The enrolment and the ticks on links and results go. The lessons done and the marks on items stay |
| The member leaves the community, or is removed                | As for any person outside                                                                                       | Nothing                                                                 | Enrolments and marks go (`Community::removeUser`)                                                 |
| The member loses a group of the door                          | A person who started keeps the program in "Your programs". Each step follows its own space                      | Nothing                                                                 | Kept                                                                                              |
| The account is deleted                                        | -                                                                                                               | Nothing                                                                 | Everything goes, by cascade                                                                       |

A page never moves to another space today (fact 4). A later feature that moves one needs no change here: the key holds the page and its community, and the reading rule asks the space where the page is.

## 5. When a step is done, and "Continue"

### 5.1 Done, by type

| Type       | Done when                                                                                                       | Who writes it                                  |
| ---------- | --------------------------------------------------------------------------------------------------------------- | ---------------------------------------------- |
| `lesson`   | The lesson is marked as done, or its quiz is passed                                                             | `TrackLessonProgress`, as today, from anywhere |
| `course`   | Every lesson of the course is done now, and it has at least one                                                 | Nobody: it is computed                         |
| `page`     | The person marks it                                                                                             | `MarkProgramStep`, a row of `program_marks`    |
| `resource` | The person marks it                                                                                             | The same                                       |
| `event`    | The person marks it, after they were there or after they watched the replay. Knowii does not record who attends | The same                                       |
| `space`    | The person marks it ("Say hello in Introductions")                                                              | The same                                       |
| `link`     | The person marks it, on the page of the program                                                                 | The same, on the step                          |

To open a step never marks it: opening is not finishing (ADR 0034, alternative 2).

### 5.2 What counts

A step counts when all of this is true: it is required; its target exists; an event is not cancelled, and is not over without a replay; a course has a lesson.

The facts line of a program ("3 stages, 12 steps") counts the required steps that are shown, for every reader the same. It does not follow the replay of an event, so it says nothing about one.

A step that is closed for the person counts too. The total is then the same for every member, and it is honest: "3 of 12". The other way, a person would complete a program without the steps that matter.

- **A stage is done** when its counting steps are done and there is at least one. The tick "I have the result" is the word of the person about the result. It does not decide on the stage, and the page shows both.
- **A program is completed** when every counting step is done and there is at least one. The moment is stored in `completed_at`, once. A later change of the program or of a course never takes it away: the page then says "You completed this program on 3 March", and shows the new steps as new.

`App\Support\ProgramCompletion::settle($user, $programIds)` writes the date. It runs after a mark, a lesson done and a quiz passed, for the open enrolments that hold the item, and at a page load of the program for the person who started it (the pattern of the "Getting started" card, ADR 0083 point 13). It writes with `WHERE completed_at IS NULL`. A read through the API writes nothing.

### 5.3 "Continue"

"Continue" leads to one step. The rule, in this order. A step is a candidate only when it is open for the person and not done.

1. The last step that the person opened, when it is a candidate, optional or not.
2. Else the first required candidate after it, in the order of the path.
3. Else the first required candidate from the start.
4. Else nothing is left to open. When every counting step is done, the program is completed. When closed steps remain, the page says so: "You did everything that is open for you."

In a course step, "Continue" opens the lesson that was open last (`last_page_id`) when it is a lesson of this course and not done, else the first lesson that is not done, in the order of the course.

An optional step is never the target of "Continue" unless the person opened it. The first press after "Start this program" follows rule 3.

"Last opened" is written by two things only: the GET of the page of a step with the program in its address (section 7.4), and a mark. It is one pointer per program, replaced each time. There is no list of what the person opened, no time spent and no position in a video.

The button is a link to one address, `/community/{communitySlug}/program/{programSlug}/continue`. The server computes the step at the click and redirects. So the button is right on a page that was open since yesterday, on the community home and in a bookmark, and these pages do not compute the path. When there is nothing to open, or the program is not started, the address leads to the page of the program. For a step of type `link`, it leads to that step on the page of the program: the platform never redirects to another site.

### 5.4 To start and to leave

1. "Start this program" makes the enrolment and opens the first step. It asks nothing. Pressing it twice makes one enrolment.
2. What the person did before counts at once: the lessons done, and the marks on items of another program.
3. "Remove from Your programs", in the menu of the page, deletes the enrolment and keeps what is done. Starting again finds it.
4. The door is asked at the start only.

## 6. Who sees what

### 6.1 The rights

`ProgramPolicy`, a new policy. Each line is an allow list.

| Ability                    | Rule                                                                                                                                                                                                                                       |
| -------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `viewAny(User, Community)` | A member of a shared community                                                                                                                                                                                                             |
| `view(?User, Program)`     | A member, for a published or archived program. The people who manage programs, for a draft too. A person who is not a member, only for a published program that is `shown_to_visitors`, while `PublicCommunity::exists` is true (slice P9) |
| `manage(User, Community)`  | `CommunityPolicy::manageSpaces`, in a shared community                                                                                                                                                                                     |
| `start(User, Program)`     | A member, a published program, and one of: the door is `members`; the person is in a group of the door; `manage`                                                                                                                           |
| `follow(User, Program)`    | `view`, a member, and an enrolment of this person: "Continue", the marks, the removal from "Your programs"                                                                                                                                 |

To mark a step asks two things: `follow` on the program and the reading rule of the target. A person never marks what they cannot open.

A manager does not read more than before. A moderator with `manage_spaces` who cannot read a groups space sees its steps as closed, in the editor too. They can move or remove such a step. The picker offers only what they can read.

The rows for `documentation/architecture/roles-and-permissions.md`, added with the slices:

| Ability                                                     | Policy                                                    | Owner | Admin | Moderator                       | Member                  | Outsider                      | Visitor                       |
| ----------------------------------------------------------- | --------------------------------------------------------- | ----- | ----- | ------------------------------- | ----------------------- | ----------------------------- | ----------------------------- |
| See the programs, and the page of a published one           | `ProgramPolicy::viewAny`, `::view`                        | yes   | yes   | yes                             | yes                     | a page shown to visitors (P9) | a page shown to visitors (P9) |
| Write, publish, archive and delete programs, see the drafts | `ProgramPolicy::manage` (`CommunityPolicy::manageSpaces`) | yes   | yes   | `manage_spaces`                 | no                      | no                            | no                            |
| Start a program                                             | `ProgramPolicy::start`                                    | yes   | yes   | as a member, or `manage_spaces` | when the door lets them | no                            | no                            |
| Mark a step of a started program                            | `ProgramPolicy::follow` and the reading rule              | own   | own   | own                             | own                     | no                            | no                            |
| Read the progress of a person in a program                  | nobody but the person                                     | no    | no    | no                              | own                     | no                            | no                            |
| Read the counts of a program                                | `ProgramPolicy::manage`, from 10 people (P10)             | yes   | yes   | `manage_spaces`                 | no                      | no                            | no                            |

### 6.2 What a person learns about a step that they cannot open

A closed step gives: that there is a step, its place, its type, its minutes, whether it is required, its "only if" line, and the title that the managers wrote for the program. It never gives the title of the target, its text, its address, its cuid, the name of its space, the reason why it is closed, or a state that comes from the target. The one exception is the person's own data: a step that they did before shows as done.

- The title of the step in the program is the one text that can name a closed step. The editor says so beside the field: "Everyone who sees this page reads this title, also people who cannot open the step."
- Without a title, the line shows the type alone: "Lesson, not open for you yet".
- When the space is shown locked to the person (`viewLocked`), the step has a link "How to get access" to its lock screen, from `LockedSpaceResource`. This follows ADR 0082: a new place that shows a locked space asks `viewLocked`. A hidden space gives no link and no word.
- An event that is a draft and an event in a hidden space give the same line.

### 6.3 Place by place

| Place                                       | Member who can open the step                                              | Member who cannot                                                                         | Person who is not a member (P9: only a program shown to visitors)                                                 |
| ------------------------------------------- | ------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------- |
| Page of the program                         | Title, link, state                                                        | The line of 6.2                                                                           | The same rule with their own rights: the steps in public spaces are open, the others follow 6.2                   |
| Page of a draft program                     | Missing page, for a non-manager                                           | Missing page                                                                              | Missing page                                                                                                      |
| Page of a program that is not shown to them | -                                                                         | -                                                                                         | The answer of the member directory: the page without access, or the sign-in for a visitor                         |
| Catalog and "Your programs"                 | Program, stages, minutes                                                  | The same: these lists show no step                                                        | None: the catalog is for the members                                                                              |
| Outline beside a lesson                     | The path                                                                  | The line of 6.2 for each closed step                                                      | None                                                                                                              |
| A lesson with `?program=`                   | The lesson with the outline                                               | The answer of the space, as without the program                                           | The lesson of a public space, without the outline                                                                 |
| API                                         | The same fields as the page                                               | `can_open: false`, and the fields of the target are absent                                | The same resource with their rights, for a program shown to visitors. Else 404 for an outsider, 401 for a visitor |
| Search (#123)                               | Later: the programs that `ProgramPolicy::view` allows, by their own words | The search never finds a program through the title of a closed target                     | None                                                                                                              |
| Live events                                 | The cuid of the community                                                 | The same                                                                                  | No channel                                                                                                        |
| Notifications                               | None in the first version                                                 | None                                                                                      | None                                                                                                              |
| Member export                               | Their own enrolments and marks                                            | The same                                                                                  | -                                                                                                                 |
| Community export (operator command)         | Not a reader                                                              | Not a reader                                                                              | Not a reader                                                                                                      |
| Page source and history of the browser      | What the page shows                                                       | What the page shows. `history-spaces.ts` clears the history when an access ends, as today | What the page shows                                                                                               |

### 6.4 The door is never named

A member outside the groups reads "This program is not open for you yet", the offer, and the stages. The names of the access groups are for the people who hold `viewAccessGroups` (`app/Policies/CommunityPolicy.php:183`), as everywhere.

### 6.5 Personal communities

A personal community has no programs: its owner is its only member, and a path for one person belongs to the personal layer (#1524). The routes answer as for a missing program, the entry is not in the navigation, and a create gives a 422. Nothing in the tables stands in the way of a later change.

## 7. The screens

Rules for all of them: the pages of a community sit in `CommunityShell`; the breakpoints and the `@container` rules of the front-end apply; both themes; a touch target of 44 px; no text in an image; no state by color alone; no movement when the person asks for reduced motion. Every sentence of section 7 between quotes is a word of the screen.

### 7.1 The catalog, "Programs" (`/community/{communitySlug}/programs`)

**Where.** An entry "Programs" in the links of the members, between Messages and Members. It shows when the community has a published program, and always for the people who manage programs.

**What it shows**, from top to bottom:

1. The title "Programs", and for the managers a button "New program".
2. "Your programs": the programs that the person started in this community and did not complete, at most 3, each with its title and "Continue". A link "All your programs" leads to 7.5.
3. "Start here": the marked programs, at most 3. Each card starts with the line that says for whom, then the title, the outcome, "3 stages, about 6 h". When there is one marked program, its card takes the whole width.
4. "All programs": the other published programs, in the order of the managers. A card has the emoji, the title, the outcome, the stages and the time, and one state when it says something: "Started", "Completed on 3 March", "Not open for you yet".
5. For the managers, "Drafts" and "Archived", folded.

A card is one link: its title. No progress bar, no number of people, no rating, no picture.

| State           | The screen                                                                                                                                          |
| --------------- | --------------------------------------------------------------------------------------------------------------------------------------------------- |
| Empty, member   | The entry is not in the navigation. The address shows "No programs yet. Programs are guided paths through this community. You will find them here." |
| Empty, manager  | "A program is a guided path: a few steps, in order, that point at what this community already has." and "New program"                               |
| First visit     | "Start here" is first, because "Your programs" is not there yet                                                                                     |
| Nothing marked  | No "Start here" heading: the list starts with "Programs"                                                                                            |
| Everything done | The programs show "Completed on ...". No message about a lack                                                                                       |
| Slow            | The Inertia progress bar at the top, and the page of before stays. No skeleton: the list comes with the page                                        |
| Error           | The page `Error`, with "Try again"                                                                                                                  |
| Offline         | See 7.7                                                                                                                                             |

- **At 360 px**: one column, "Start here" first. **From `lg`**: two columns inside the container, at most 1100 px wide.
- **Patterns it matches**: a short list picked by people before the long list; a line that says for whom; one way to go on, at the top. **Why it is calmer**: the common catalogs show many cards with pictures, ratings, numbers of people and percentages, and each asks for attention. Here a card answers "is this for me?" and stops.
- **Queries**: 4 on top of the shell: the programs, the stages and steps counted by the database, the groups of the doors, the enrolments of the person. The number does not grow with the programs. The entry of the navigation needs one query on each page of the community ("is there a program that this person sees?").

### 7.2 The page of a program (`/community/{communitySlug}/program/{programSlug}`)

**What it shows**, from top to bottom:

1. The emoji and the title (`h1`). Under it, the outcome, in larger text: "At the end: a small set of notes that you use each day."
2. One line of facts: "3 stages, 12 steps, about 6 h". When a required step has no minutes, the time is left out: a sum with holes is wrong.
3. The one action (7.2.1).
4. The description, when there is one.
5. The stages. Each has its number and title, its time, its text, its required steps, then "Optional (2)" folded, then its result.
6. "What comes next": the linked programs, each with its line "Next, if you want to publish what you write". Before the program is completed it is at the bottom, folded. After, it is under the action, open.

**A step** is one row: the mark of its state, its title as a link, then its type and its time ("Lesson, 10 min"). A course adds "3 of 8 lessons done". An event adds its date in the time zone of the person. An optional step has its "Only if ..." line. The row of the next step has the word "Next", a thicker left border and `aria-current="step"`.

**A stage that is done** folds to its title, "Done", and its result. The person opens it again with one press. The stage of the next step is open. The stages after it are open too when nothing is started: they are the promise of the page. The state of the folds is not stored.

**A program with one stage** shows no stage number and no stage title. Its text and its result show the same way.

**The result** is the last line of a stage: "The result: ten notes that link to each other", with a checkbox "I have the result" for a person who started. The text beside it: "Only you see this."

#### 7.2.1 The one action

| The person                                 | The action                                                                                                                                        |
| ------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------- |
| Can start                                  | "Start this program". Under it: "The first step takes about 20 min."                                                                              |
| Started                                    | "Continue", with the title of the next step under it, and "5 of 12 steps done"                                                                    |
| Did all that is open                       | No button. "You did everything that is open for you. 2 steps are not open yet.", and the offer when there is one                                  |
| Completed it                               | "You completed this program on 3 March." and "What comes next". With new steps: "2 steps are new since then.", and "Continue" again               |
| Is outside the door                        | "This program is not open for you yet.", and the offer: its name as a link, its line under it. Without an offer: "Ask the team of the community." |
| Sees an archived program, did not start it | "This program is not kept up to date any more.", and "Open the new program: <title>" when there is one                                            |
| Sees an archived program, started it       | The same banner, and "Continue"                                                                                                                   |
| Is a manager                               | The action of a member, and above the title a quiet line: "Published. Edit" or "Draft: only the team sees it. Edit"                               |
| Is a visitor, or not a member (P9)         | "Join to start this program", with the join button of the community. When the community is closed: "Sign in"                                      |

There is one primary button on this page, never two.

| State                                           | The screen                                                                                                                                                       |
| ----------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| First visit                                     | Every stage open, the action "Start this program"                                                                                                                |
| Locked step                                     | A lock shape in the place of the state, the title of the program for it or its type, "Not open for you yet", and "How to get access" when there is a lock screen |
| Done step                                       | A check shape, the title stays a link, "(done)" for a screen reader                                                                                              |
| Cancelled                                       | "Cancelled" beside the title, and no state                                                                                                                       |
| Over                                            | "Over" beside the date. The step comes back when a replay is there                                                                                               |
| New step                                        | The word "New", until the person did the step                                                                                                                    |
| Step gone                                       | A member sees nothing. A manager sees a callout above the stages: "1 step lost its target. Repair it."                                                           |
| Empty stage                                     | A stage without a step that can be shown is not shown to a member                                                                                                |
| Slow                                            | The page is one answer, so it has no half state. "Start this program" and the checkbox are busy (`aria-busy`) and keep the focus                                 |
| Error                                           | The checkbox goes back, with a toast that says what the server said. The page stays                                                                              |
| Offline                                         | See 7.7                                                                                                                                                          |
| A change of the managers while the page is open | The page loads its program again after `community.programs.changed`. The scroll and the open stages stay. No toast                                               |

- **At 360 px**: one column. The type and the time go under the title of the step. The action is in the flow, not stuck to the screen: a bar that covers the text at 400 % zoom helps nobody. **On a large screen**: the text keeps its `readable-width`, and nothing fills the space beside it.
- **Patterns it matches**: the outcome before the content; the path in parts that fold, with the current part open; one button that knows the next step; state on each line, in words and shapes; a done part that gets small. **Why it is calmer**: no percentage, no ring, no streak, no badge, no confetti and no "you are behind". One number, "5 of 12 steps done", in text. A person who comes back after three months reads the same friendly page as a person who comes back after one day.
- **Queries**: at most 18 on top of the shell, whatever the number of steps (7.8).

### 7.3 A lesson inside a program (`.../page/{pageSlug}?program={programSlug}`)

**The program is in the address.** Each link of a program adds `?program=<slug>` to the address of the page. The page without it is the page of today. A person who gets such a link and cannot see the program, or did not start it, reads the lesson without the outline: the parameter gives nothing, asks for nothing and never makes an error.

**What changes on the page**, for a person who started the program and for whom this page is a step, or a lesson of a course step:

1. The breadcrumb starts with the program in the place of the space: "Community / Notes that work / The lesson".
2. The outline of the program takes the place of the outline of the course, at the same place: a column from 1600 px, a disclosure on a smaller screen. There is one outline, never two. It has the stages, each folded but the open one, with the steps and their states. A course step that is open shows its lessons under it.
3. The header says "Step 4 of 12" in the place of "Lesson 3 of 8". In a course step it says "Step 4 of 12, lesson 3 of 8".
4. "Previous" and "Next" follow the program. In a course step they go from lesson to lesson, then to the next step, also in another space. "Next" says where it goes: "Next: Your first ten notes" and under it "Page, 10 min". It marks the lesson as done first, as today.
5. Under the last lesson of a stage, one line asks for the result: "The result of this stage: ten notes that link to each other.", with the checkbox. It does not stop the way to the next stage.
6. After the last step: "You completed this program." and one link, "See what comes next".
7. A link "Leave the program view" gives the lesson as its course shows it. Nothing is removed from "Your programs".

"Next" goes to the next step that is open, optional steps included only when the person is in one. When the steps between are closed, it goes past them and says so: "2 steps are not open yet".

| State                              | The screen                                                                                                                                                                           |
| ---------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| First lesson                       | No "Previous": the place stays empty, as today                                                                                                                                       |
| The lesson closes while it is open | The shell sends the person to the community home with "You no longer have access to this page.", as today                                                                            |
| The step leaves the program        | The next load shows the lesson of today, without an error. "Continue" finds the next step                                                                                            |
| The save of "done" fails           | A toast with the message of the server. The person stays on the page. Today, "Next" goes on after a failed mark: slice P4 keeps the person on the page and lets a second press go on |
| Slow                               | "Next" is busy and keeps the focus. A second press does nothing                                                                                                                      |
| Offline                            | See 7.7                                                                                                                                                                              |

- **At 360 px**: the outline is a disclosure that says where the person is: "Step 4 of 12: Notes that work". **On a large screen**: a column of 320 px with its own scroll, the open step in its middle.
- **Patterns it matches**: the outline beside the text; next and previous at the end of the text; the end of one thing leads to the start of the next. **Why it is calmer**: the next step never starts by itself, there is no countdown, and the outline is the only thing beside the text.
- **Queries**: the page of today, plus at most 17 (7.8), less the 2 of `CourseProgress`, which the path replaces.

### 7.4 The other steps with the program in the address

The page of a space, a page, an event or a resource with `?program=` gets one bar under the breadcrumb, `ProgramBar`: "Notes that work, step 5 of 12", the disclosure of the outline, and at the end of the page the same block for every type: "Mark as done", then "Next". An event says, under the button: "Mark it when you were there, or when you watched the replay."

- On the page of a discussion or chat space, the bar is at the top only, with "Mark as done" in it: the end of such a page moves all the time.
- A step of type `link` has no page inside Knowii. Its row on the page of the program has the link, which opens in a new tab ("opens in a new tab", `noopener noreferrer`), and the button "Mark as done" beside it.

These GET requests write the pointer of 5.3, as a visit of a space is written today by the same controllers (ADR 0048 point 12).

### 7.5 "Your programs" (`/programs`)

A page across communities, like "My events", with an entry in the main menu that shows when the person started a program. The list is in the order of the last activity: the title, the community when the person is in more than one, "5 of 12 steps done", the title of the next step, and "Continue". Then "Completed", folded, with the dates.

Two smaller places use the same data:

1. **The community home** has one card above the events. A person who started a program here: "Continue: Notes that work". A person who started none, when a program is marked "Start here": "New here? Start with Notes that work", the line for whom, and "See the program". One card with one program, never a list. A person can hide the second one, and only their browser remembers it: the server stores nothing about it.
2. **The dashboard** has the programs of the last activity, at most 3, with "Continue".

| State                 | The screen                                                                                                                                     |
| --------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| Empty                 | "You did not start a program yet. A program is a guided path through a community." and the list of the communities of the person that have one |
| A program is archived | It stays, with "Not kept up to date any more"                                                                                                  |
| Nothing open is left  | "You did everything that is open for you." in the place of "Continue"                                                                          |
| Slow, error, offline  | As 7.1 and 7.7                                                                                                                                 |

- **At 360 px**: one column, "Continue" under the text at the full width. **On a large screen**: one column of `readable-width`. A list to act on reads best as a list.
- **Patterns it matches**: the newest first; one press to go on, without a page between. **Why it is calmer**: no "overdue", no share of a goal, no message about a pause. What waited three months waits without a word.
- **Queries**: at most 20 for a page of 10 programs, whatever their number of steps. The two cards need 2 queries each at most, because "Continue" is computed at the click.

### 7.6 The editor (`/community/{communitySlug}/programs/new` and `.../program/{programSlug}/edit`)

One page with three parts and one "Save". The parts are headings on one page, not tabs, so that nothing is hidden.

1. **The promise**: emoji, title, outcome ("At the end, the person has ..."), description.
2. **The path**: the stages with their steps.
3. **Who it is for**: who can start, the offer, "Start here", what comes next, visitors (P9).

"New program" asks for the title only, makes a draft and opens this page.

**The path editor.** A stage is a box with its title, its text, its result and its steps. With one stage, the title field is not there: a line says "Add a second stage to give your stages names". A step is one row that opens in place for its details: the title in the program, the minutes, required or optional, the "only if" line.

- **Add a step** opens one field, a `Combobox` that searches by title in what the manager can read: courses, lessons, pages, events, resources, spaces. The results show the type and the space. Pasting a web address offers "Add this link". The type is never asked: it comes from the choice.
- After the choice, the row is there with the focus in "Minutes". The next "Add a step" is one Tab away. A path of ten steps takes ten searches.
- **Order**: buttons "Move up" and "Move down" on each row, and "Move to stage ..." in its menu. The focus follows the row, and a live region says "Moved to stage 2, step 3 of 5". Dragging can come later as a second way, never the only one.
- **Times** are added up while the manager types: "Stage 1: about 1 h 40".
- Numbers of stages and steps are computed, never typed. The fields have a help text: "Write names, not numbers: the order can change."

**Save** sends the whole path in one request, and the members see the change in one moment. A path is never half changed. `LeaveGuard` protects what is not saved. When another manager saved first, the server answers 409 and the page says "Another manager changed this program while you were editing.", with two choices: "See the new version" and "Keep mine and save". The second one asks once more.

**The check** is a box beside the path from `xl`, and above "Save" on a smaller screen. It uses what is on the screen, and the server computes the access. Two kinds of lines:

| Kind                          | Lines                                                                                                                                                                                                                                                                                                                                                 |
| ----------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Stops the publication         | "Write the outcome." "Add a step." "Stage 2 has no required step." "Stage 2 has no title." "Write the result of stage 2." "1 step lost its target." "Choose at least one group, or open the program to every member."                                                                                                                                 |
| Says something, stops nothing | "Step 4 is not open for the people of Gold: it is in a space for other groups." "3 steps have no minutes, so the page shows no total." "The first step takes 90 min. A first step of 30 min or less gets more people going." "The event of step 6 is a draft." "The event of step 7 is over, without a replay." "The course of step 8 has no lesson." |

- The access line is computed for each group of the door alone: a step is open for a group when its space is public or for the members, or when the space or its space group has this group. With the door `members`, every step in a groups space is listed.
- Publishing with lines of the second kind asks once: "2 steps are closed for some of the people who can start. Publish anyway?" A closed step can be on purpose: it shows what the next offer holds.
- The check runs at each opening of the editor, so a program that was right in March says in June that a space changed.

| State                         | The screen                                                                                   |
| ----------------------------- | -------------------------------------------------------------------------------------------- |
| First visit                   | One empty stage, the focus in "Outcome", and one line of example under each field            |
| Nothing to point at           | "This community has no course, page, event or resource yet. Write one first, or add a link." |
| A step gone                   | The row says "The page of this step was deleted", with "Choose another" and "Remove"         |
| A step closed for the manager | "A step that you cannot open", with its own words, "Move" and "Remove"                       |
| Saved                         | `SaveStatus`: "Saved", in a live region                                                      |
| The server refuses            | The message at its field, the focus on the first one, and what was typed stays               |
| Slow                          | "Save" is busy and keeps the focus. The fields stay open                                     |
| Offline                       | "Not saved: no connection. Your changes are still here." and "Try again"                     |

- **At 360 px**: the whole editor works, with one column and the same buttons. **On a large screen**: the path on the left, the check on the right, sticky.
- **Patterns it matches**: one field that finds everything; adding without a dialog; moves with the keyboard; a list of what is missing before the publication. **Why it is calmer**: it saves once, when the manager says so; it has no settings page, no template gallery and no status per step; and it shows a field only when it has a use.
- **Queries**: at most 20 for the page (the path, with the groups of the spaces for the check), and 1 to 4 for each search of the picker.

### 7.7 Slow and offline, on every screen

There is no service worker (fact 15), and this design adds none. A page that is open stays open and can be read to its end: the text of a lesson, and the outline. A press that needs the server and gets no answer shows one toast, "No connection. Nothing was lost: try again.", and the control goes back to its state. "Continue" and "Next" are links: they do not lead to an empty page of the browser. A mark is not kept to be sent later: a queue in the browser would show a state that the server does not have.

This needs one handler for `onNetworkError` on the visits of the program screens (`LeaveGuard.tsx:156` has the pattern). A handler for the whole application is a separate task.

### 7.8 The queries of the path

`App\Support\ProgramPaths` reads one or many programs in one pass. It is the only class that reads steps for a reader.

| What                                                                               | Queries |
| ---------------------------------------------------------------------------------- | ------- |
| The stages, the steps                                                              | 2       |
| The pages, the events, the community resources and their resources                 | 4       |
| The spaces of these targets, their groups, their space groups, the groups of these | 4       |
| The roles of the reader                                                            | 1       |
| The lessons of the course steps (the list columns, no text)                        | 1       |
| The lessons done, the marks, the enrolment                                         | 3       |
| Sum, for `ProgramPaths`                                                            | 15      |
| The program, the groups of its door, the links to the next ones                    | 3       |

So 18 on the page of a program and 17 on a step (the program and the path, no links, and one write of the pointer after the answer). A visitor needs 4 fewer. A test counts them for a path of 3 steps and for a path of 60, and expects the same number.

`ReadableSpaces::among(?User, Collection $spaces)` answers for a set of spaces, by asking `SpacePolicy::view` for each with the groups loaded and the roles read once. `NotificationAccess::viewableSpaces` does this for a whole community today (fact 2) and becomes a caller of it: one rule, one loader.

### 7.9 Keyboard, screen reader, forced colors, zoom

1. **Structure**: `h1` is the program, `h2` each stage, and the steps are an `ol`. With one stage, the `h2` is "Steps". A folded stage is a `button` with `aria-expanded` inside its heading.
2. **Names**: the link of a step is its title. Its state is text for a screen reader, "(done)", "(next)", "(not open for you yet)". A closed step is not a link and not a disabled button: it is text.
3. **Focus**: after "Start this program" the first step opens, with the focus rule of a new page. After "Mark as done" the focus stays on the button, whose words change. After a removal in the editor, `useFocusAfterRemoval` gives the next row. After a fold, the focus stays.
4. **Said aloud**: "5 of 12 steps done" is in a `role="status"` that speaks after a mark, and not at the load. The check of the editor says its number of lines, politely, one second after the last change.
5. **Forced colors**: done, next, closed and new have a shape and a word each. The left border of the next step is a border, not a shadow.
6. **400 % zoom** (320 CSS pixels): one column, no sideways scroll, nothing sticky that covers the text. The column of the outline is a disclosure at this width.
7. **Reduced motion**: folds open without a movement.
8. **Languages**: titles have `dir="auto"`. Times come from `Intl`, in the language of the interface.
9. **Touch**: "Move up" and "Move down" are 44 px, and rows have 8 px between two targets.

Each slice with a screen adds its lines to `documentation/design/programs/release-test.md`, a manual test at 360 px and 1920 px, with the keyboard alone, with a screen reader, in forced colors and at 400 %.

## 8. The API

Every action of a screen is a route. Paths are under `/api/v1/communities/{community}`, with cuids. Reads need `programs:read`, writes of the managers need `programs:write`.

| Route                                                        | Ability          | Answer                                                                                                                                                             | Slice                              |
| ------------------------------------------------------------ | ---------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ---------------------------------- |
| `GET /programs`                                              | `programs:read`  | The programs that the caller sees, with `limit` and `offset`. No steps                                                                                             | P1                                 |
| `POST /programs`                                             | `programs:write` | 201. `title` is enough                                                                                                                                             | P1                                 |
| `GET /programs/{program}`                                    | `programs:read`  | The program with its stages and steps, as the caller sees them                                                                                                     | P1                                 |
| `PATCH /programs/{program}`                                  | `programs:write` | The fields of the program. `expected_version` optional: 409 with the present version                                                                               | P1                                 |
| `PUT /programs/{program}/path`                               | `programs:write` | The whole path: stages and steps in their order. An entry with a `cuid` keeps its identity, one without is new, one that is missing is removed. `expected_version` | P1                                 |
| `POST /programs/{program}/publish`, `/unpublish`, `/archive` | `programs:write` | The state. `publish` answers 422 with the lines that stop it                                                                                                       | P1. `/unpublish` P2, `/archive` P7 |
| `DELETE /programs/{program}`                                 | `programs:write` | 204                                                                                                                                                                | P1                                 |
| `POST /programs/reorder`                                     | `programs:write` | The order of the catalog                                                                                                                                           | P2                                 |
| `PUT` and `DELETE /programs/{program}/enrolment`             | `programs:read`  | Start and leave, idempotent                                                                                                                                        | P3                                 |
| `PUT` and `DELETE /programs/{program}/steps/{step}/mark`     | `programs:read`  | The progress of the caller. For a lesson, the server marks the lesson. For a course, 422: "A course is done when its lessons are done"                             | P3                                 |
| `PUT` and `DELETE /programs/{program}/stages/{stage}/result` | `programs:read`  | "I have the result"                                                                                                                                                | P3                                 |
| `GET /programs/{program}/check`                              | `programs:write` | The lines of the check, each with a code, a step or a stage, and a text                                                                                            | P5                                 |
| `GET /program-targets?search=`                               | `programs:write` | The picker: at most 20 items that the caller reads                                                                                                                 | P5                                 |
| `GET /api/v1/user/programs`                                  | `programs:read`  | "Your programs", across communities, with the next step                                                                                                            | P8                                 |
| `GET /programs/{program}/counts`                             | `programs:write` | The counts of section 9.4                                                                                                                                          | P10                                |

1. **Abilities.** `programs:read` is in the default set of a token and `programs:write` is not, as for events. The progress of the caller needs the read ability only, because it changes nothing of the community: the rule of ADR 0034 point 5. Marking a lesson through a program asks what the lesson route asks, so the token also needs `pages:read`.
2. **Status codes.** 404 for a program that the caller cannot see (a draft for a member, any program for an outsider), 403 for a member without the right to manage, 400 for the shape of a body, 422 for a rule (the publication is stopped, an item of another community, an unpublish after a start), 409 for a version.
3. **A target** in the body of a path is `{ "type": "page", "cuid": "..." }` or `{ "type": "link", "url": "..." }`. The server accepts a new target only when the caller reads it. A target that was there before and that the caller cannot read stays when the entry comes back with its `cuid` and without `target`. A target that the caller cannot read and one that does not exist get the same answer.
4. **`ProgramStepResource`**: `cuid`, `type`, `title`, `minutes`, `required`, `only_if`, `can_open`, and `done`, `is_new` for a person who started. With `can_open`: `target` (the cuid, the slugs of the space and of the item), and for an event its dates and `cancelled`, and for a course its two numbers. Without: `locked_space` when `viewLocked` passes, and no other field of the target. For a manager also `gone`.
5. **`ProgramResource`** for a member: the fields of 4.1 without `version`, `door` and the names of groups, plus `can_start`, `counts` (`stages`, `steps`, `minutes`) and `progress` (`started_at`, `completed_at`, `done`, `total`, `next_step`) of the caller, or null. For a manager: also `state`, `door`, `access_groups` and `version`.
6. **OpenAPI and the collection.** Each route has its text, its schemas and its Bruno request in the slice that brings it (`OpenApiDocumentTest`, `BrunoCollectionTest`), its mirror in `libs/common/src/lib/constants.ts`, and its row in `ApiTokenAbilitiesTest`. The route parameters `program`, `step` and `stage` go in the list of `SecretAddressesTest`.
7. **Later clients.** The MCP server (#1189) gets "list my programs", "what is my next step" and "mark a step" from these routes, with the abilities above. The webhooks (#1426) can say "program published" and "program completed" with cuids only.

**Live updates.** One event, `ProgramsChanged`, `community.programs.changed`, on the channel of the community, with the cuid of the community and nothing else. It is sent after the commit of a change that the members can see: a publication, a save of a published program, an archive, a delete. A draft sends nothing. The catalog and the page of a program load their program again. The page also loads it at `community.space_tree.changed`, because the access to a step can change with a space. `LiveUpdatePayloadsTest` gets its builder.

**Notifications.** None in the first version. The new lessons of a course already tell the members who started it (`KnowiiNotificationKind::LessonNew`), and a program is no reason to say it twice. There is no message about a pause and none about a completion. When a program is new, the managers write a post: a person says it better. A line "a program was published" can come later at level 3, with a yes of the owner.

**Limits.**

| What                                       | Limit                                                             |
| ------------------------------------------ | ----------------------------------------------------------------- |
| Programs in a community, archived included | 50                                                                |
| Stages in a program                        | 12                                                                |
| Steps in a program                         | 100                                                               |
| Groups in a door                           | 20, as for a space                                                |
| Programs marked "Start here"               | 3                                                                 |
| Links in "What comes next"                 | 3                                                                 |
| Results of the picker                      | 20                                                                |
| Requests                                   | The limits of the API and of the public pages, as for every route |

The limits are constants in `App\Constants`. The check of a number and the write are in one transaction that locks the row of the community, as the other limits of a community need. A save of a path locks the row of its program.

## 9. Personal data

### 9.1 What is stored, and until when

| Data                                                               | Why                                | Who reads it | Until when                                                                                   |
| ------------------------------------------------------------------ | ---------------------------------- | ------------ | -------------------------------------------------------------------------------------------- |
| The programs that a person started, with the date                  | "Your programs"                    | The person   | They remove the program from the list, leave the community or delete the account             |
| The step and the lesson that were open last in each, with the time | "Continue"                         | The person   | The same. One value, replaced each time                                                      |
| The steps and the results marked as done, with the date            | The state of the path              | The person   | They take the mark away, the item is deleted, they leave the community or delete the account |
| The day a program was completed                                    | A later step does not take it away | The person   | As the first line                                                                            |

`config/retention.php` gets a comment: this data lives with the membership and has no period of its own.

Not stored: the time on a page, the position in a video, the number of openings, who attended an event.

### 9.2 Export and deletion

1. `ExportUser` adds to `activity.json`: `programs` (the community, the program with its title, the four dates) and `program_marks` (the item with its title, the date). A title of an item that the person cannot read any more is left out, and the cuid stays. The readme of the file names the two lists.
2. `ExportCommunity` adds `programs.json`: the programs with their stages, steps, links, doors and offers, drafts and archived ones included. The enrolments and the marks of the members are not in it, and the readme says so: alone in a program, only the person reads their progress.
3. `Community::removeUser` deletes the enrolments and the marks of the community. The account and the community delete theirs by cascade.
4. The words of a program are content of the community, not of the manager who typed them. No author is stored or shown.

### 9.3 The lines of the privacy policy

Proposed, for `resources/legal-templates/policy.md` and `deploy/knowii.net/legal/policy.md` together, with the new date. They change with slice P3, after the yes of the owner.

1. Section 2, point 3 (Communities), after "the lessons of a course that you marked as done": "the programs that you started, the step that you opened last in each, the steps and the results that you marked as done, and the day you completed a program, which only you can read,".
2. Section 5, with the data of a membership: "The programs that you started and what you marked as done in them: while you are a member of the community, or until you remove them."
3. With slice P10, in section 4: "The managers of a community see how many people did each step of a program, rounded and without names, when at least 10 people started it."
4. In the list of data of the DPA, after the quizzes: "the programs that they started and what they marked as done in them".

### 9.4 The counts for the managers (slice P10)

1. The counts are: the people who started, the people who completed, and for each step the people who did it, among the people who started.
2. They exist from 10 people who started. Below, the answer is `null` and the screen says "Numbers appear when 10 people started this program."
3. Each number is rounded down to a multiple of 5, and a number under 5 shows as "fewer than 5". The numbers are computed once a day, and the answer holds that day.
4. No name, no list, no filter, no export and no date of a person.
5. The page of a program says to a person who starts, under the button: "Only you see your progress. The team sees rounded numbers, without names."

## 10. The threat model

What must hold, for whom, and the test that shows it.

| #   | The rule that holds                                                                                                                     | How                                                                                                    | Test                                                                                                                                                                                           |
| --- | --------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | A program gives no right to read. A person reads a target only when its own rule says yes                                               | `ProgramPaths` asks the policies. No policy of a space, a page, an event or a resource names a program | A member of the door group without the group of the space gets 403 for the lesson, with and without `?program=`. An architecture test: no policy but `ProgramPolicy` uses `App\Models\Program` |
| 2   | The answer about a closed step holds only the fields of 6.2, in the page, the API and the outline                                       | One resource, `ProgramStepResource`, builds its list of fields from `can_open`                         | For each type and each reason (groups, draft, hidden): the JSON of the page and of the API holds no title, cuid or slug of the target                                                          |
| 3   | Every reason for a closed step gives the same answer                                                                                    | One value, `can_open`, and `locked_space` from `viewLocked` alone                                      | An event that is a draft and an event in a hidden space give equal JSON, but for the place                                                                                                     |
| 4   | A manager gets no content through the editor: they add only what they read, and a target that they cannot read answers as a missing one | The picker and `PUT .../path` ask `view`                                                               | A moderator with `manage_spaces` outside a group: no result, and 422 with the same body as for an unknown cuid                                                                                 |
| 5   | A draft program is known to the people who manage programs only                                                                         | `ProgramPolicy::view`, no live event, not in counts                                                    | 404 for a member, equal to the 404 of an unknown slug. No event at the save of a draft                                                                                                         |
| 6   | Every item of a program is of its community                                                                                             | The foreign keys of section 4, and the action before them                                              | An insert against the database is refused for each kind                                                                                                                                        |
| 7   | A person changes and reads their own progress only                                                                                      | The routes have no user in them, the account comes from the session or the token                       | A second account sees nothing of the first, the owner and an operator token included                                                                                                           |
| 8   | A manager learns nothing about one person from the counts                                                                               | Section 9.4                                                                                            | 9 people give null. One more mark does not change the answer of the day                                                                                                                        |
| 9   | An address that a manager writes is a web address, and it opens outside the application                                                 | `RULE_WEB_ADDRESS`, `safeHttpUrl()`, `noopener noreferrer`. "Continue" never redirects to it           | Each other scheme is refused. The redirect of "Continue" stays on the host                                                                                                                     |
| 10  | The words of a program are text                                                                                                         | `PlainText::clean`, for the nested fields in a loop. React prints them as text                         | `PlainTextFieldsTest`, and a title with markup shows as typed                                                                                                                                  |
| 11  | A person who leaves takes their progress with them                                                                                      | `removeUser` and the cascades                                                                          | After a leave and a return: no enrolment, no mark                                                                                                                                              |
| 12  | The parameter `program` in an address gives nothing to a person who did not start the program                                           | `ProgramContext` reads it only with `follow`, and ignores it otherwise                                 | The page with an unknown program, a draft, and one of another community is equal to the page without it                                                                                        |
| 13  | A request that is repeated or that comes twice at once gives one result                                                                 | Unique keys and upserts, a lock on the program at the save, `completed_at` written once                | Two starts give one enrolment. Two saves with one version give one 200 and one 409                                                                                                             |
| 14  | A large program costs a known amount of work                                                                                            | The limits of section 8, the fixed number of queries                                                   | The test of 7.8                                                                                                                                                                                |
| 15  | A visitor reads a program only when the managers chose it and the community has a public page                                           | `ProgramPolicy::view` asks `PublicCommunity::exists` at each read                                      | The last public space closes: the page of the program answers as a missing one                                                                                                                 |

## 11. Visitors (slice P9)

1. "Show this program to visitors" is a switch of each program, off by default. It can be on only in a community with a public page. When the community loses its public page, the page of the program closes with it, and the switch keeps its value.
2. A visitor and a signed-in person who is not a member see the page of the program: the promise, the stages with their results, the minutes, the offer. The steps in public spaces are open. The others follow 6.2, and no locked space is named: `viewLocked` is for the members.
3. They see no progress, no "What comes next" to a program that is not shown to them, no number of people, and no word about a replay (`EventPolicy::viewReplay`): an event that is over shows its date, and the word "Over" is for the members. They get a static page without a live connection.
4. The action is "Join to start this program". After the join, the person is on this page again, as a member. `programs.show` joins the group `auth.optional`, `Landing::ROUTES` and the target rule of `Landing::intend` and `afterJoin`: a program is a target when `ProgramPolicy::view` passes.
5. The page follows the setting "search engines may index the public spaces" of the community.
6. The catalog stays for the members. The public page of the community can list the programs shown to visitors later (#1811 decides on the locked spaces there first).

## 12. What a manager does with a program that lives

1. **Change it.** A save of a published program is live at once, in one step (7.6). The server refuses a save that takes away what a published program needs: the outcome, the title of each stage when there are several, the result of each stage, and a required step in each stage (422). A step that lost its target does not stop the save of another correction. The check says what the change costs.
2. **Take it back.** A published program goes back to draft only while nobody started it. After that, the archive is the way: a program that disappears under a person who follows it breaks the promise of "Continue".
3. **Archive it**, with a link to the new program (`replaced_by_id`). Nobody new starts it, and the people who started go on.
4. **Delete it.** The question says: "The people who started this program lose it from Your programs. The lessons that they did stay done." There is no number of people in it, because the counts have their own rule.

## 13. Cohorts and rooms: the model

This section proves one thing: the first version blocks nothing of what comes after it. The screens, the last names of the columns and the slices come with their own design and with the decision record "A cohort is one run of a program, with its hosts and its spaces". Its number is given when it is written. The rooms get their own design first (#1412).

### 13.1 The object

A cohort is one run of a program: the same path, with dates, people, hosts, live sessions and spaces. It copies no step. So a correction of the program is in every cohort at once, and a duplicate of a space (#1450) is a help, not a need.

| Table               | What it holds                                                                                                                                                                                                     |
| ------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `cohorts`           | `community_id` and `program_id` (one key to `programs (id, community_id)`), a title, the first and the last day, a time zone, the number of places or null, the state, the switch "The access ends" with its date |
| `cohort_hosts`      | A cohort and a member. A host is any member that the managers name                                                                                                                                                |
| `cohort_members`    | A cohort and a member, unique. The date of the entry, the date of the notice that they accepted (not null), who let them in                                                                                       |
| `cohort_spaces`     | A cohort and a space of the same community. A space belongs to one cohort at most                                                                                                                                 |
| `cohort_events`     | A cohort and an event of the same community: a live session. The event keeps its own space, dates, notes and replay                                                                                               |
| `cohort_step_dates` | A cohort and a step of its program, with the day it is planned for: the schedule. It is a plan, never a lock. The locks by date stay a matter of the course (#1441)                                               |

### 13.2 States

Stored: `draft`, `open` (people can enter) and `closed` (nobody new enters). Computed from the dates: "Starts on", "Running", "Ended". One truth for each fact: a date that passes needs no job to change a state.

### 13.3 Access, and why the reading rule does not change

1. The spaces of a cohort are spaces for access groups. The cohort owns one access group (`access_groups.cohort_id`, unique, null for the groups of today), and only the cohort changes its members. `SpacePolicy::view` stays the one reading rule, and it does not learn the word "cohort".
2. The program still opens nothing. The cohort opens its own spaces, through its group.
3. At the end, the people stay in the group, so they read everything. `SpacePolicy::contribute` gets one more condition: the space is not in a cohort that ended. The end date for the access is the end date of a membership (#1452), off by default.
4. A person of an older cohort is in its group only. They enter a newer cohort when the team lets them in, and then have both groups.

### 13.4 Hosts

A host has rights on their cohort only: they welcome its people, they plan its sessions, they moderate its spaces, they read its progress and give feedback on its results. They cannot change the program, the other cohorts, the groups or the settings of the community. The rule is a policy of its own, `CohortPolicy`, that asks for a row in `cohort_hosts` and for the membership. The word "host" exists for an event (`events.host_id`). It stays, and the documentation says "host of a cohort" and "host of an event".

### 13.5 The path in a cohort

1. A person in a cohort has one enrolment for the program, the same row as alone. They can be alone first and enter a cohort later: nothing is lost and nothing is done twice. `cohort_members` points at the person, not at the enrolment, so leaving a cohort does not end the program.
2. A step that arrives after the first day of the cohort is "new" and optional for it: `program_steps.created_at` after the first day. This works because `PUT .../path` keeps the row of a step that stays.
3. The completion rule of a cohort leaves these steps out. `completed_at` stays one date for the person and the program.

### 13.6 The notice on the progress

Before a person enters a cohort, one page says: "The hosts of this cohort see which steps you did and the results that you send. They do not see your quizzes, the pages that you open, or anything from other programs. This ends when you leave the cohort." The entry needs a yes, and its date is stored. The hosts read through one class that asks for this row, from the date of the entry on. Alone in a program, nobody else reads anything: there is no switch that changes this later without the person.

### 13.7 Results and feedback

A stage or a step can ask for a result: a text, a file or a link. A table of its own (`program_results`) holds it, with the person, the stage or the step, and the feedback of a host. The tick "I have the result" of the first version stays the state "done", and the result is the thing itself. Alone, a result is private.

### 13.8 Sessions and rooms

1. A live session is an event, and the code has no other word for it. It has a date, a time zone, answers, a calendar file, notes and a replay today (ADR 0053), and #1443 brings the series.
2. A room belongs to an event or to a space, never to a cohort: a table `rooms` with one nullable key per kind, `event_id` or `space_id`, and exactly one (ADR 0014). A session of a cohort has a room because its event has one, and the open meeting place of a cohort is a room of one of its spaces.
3. Who enters a room asks `EventPolicy` or `SpacePolicy`, and the end of an access ends the place in the room, at the points where `LiveConnections` ends the live connections today (ADR 0075).
4. An instance without a media server has no rooms, and an event keeps its meeting address. Programs and cohorts work without rooms.
5. Who was in a room is not stored. The privacy policy says today that Knowii does not record who attends a meeting. The design of the rooms decides its words on recordings, before any build.

### 13.9 The personal data of a cohort

The membership with its dates, the date of the notice, the results, the feedback. They live with the membership of the community, they are in the export of the person, and a host reads them while they are a host. The feedback of a host is in the export of the person who got it, with the name of the host as it shows on the screen.

### 13.10 What the first version must do now, and does

| What a cohort needs later                         | What the first version does                                                           |
| ------------------------------------------------- | ------------------------------------------------------------------------------------- |
| Point at a program of the same community          | Unique `(id, community_id)` on `programs`                                             |
| Point at a step of its program                    | Unique `(id, program_id)` on `program_steps`                                          |
| Know when a step arrived                          | A step keeps its row and its `created_at` at each save                                |
| One progress for the person, alone or in a cohort | One enrolment per person and program, marks on the items                              |
| Show the newest content                           | No copy of a step                                                                     |
| Open spaces for its people                        | Nothing: the access groups do it, and the program does not                            |
| Let hosts read the progress after a notice        | The progress is read in one class, for one person, and no answer holds it for another |
| A result on a stage                               | A stage has a row, a cuid and a tick                                                  |
| Its own page and its own door                     | The door of a program is a column, and a third value is a migration                   |

"Ask for access", with its queue, is the first slice after the first version (section 14.3). It gives a cohort its waiting list too.

## 14. The slices

Sizes: **S** is some hours for one builder, **M** about twice that, **L** the largest slice that one builder should take. The first version is P1 to P8. P9 and P10 can come in any order after P3. Every slice has its OpenAPI text, its Bruno requests, its roles row, its limits, and the update of `documentation/architecture/` that it needs.

### 14.1 The first version

1. **P1. The program and its path, by the API** (S). Useful alone: a team writes down a path with a script or a client, publishes it, and a member reads it through the API with the right steps open.
   - Files: the migration of `programs`, `program_stages`, `program_steps` and the unique indexes; the enums `KnowiiProgramState`, `KnowiiProgramStepKind`; the three models with factories; `ProgramPolicy`; `ReadableSpaces`, `ProgramPaths` (without progress); the actions `CreateProgram`, `UpdateProgram`, `SaveProgramPath`, `PublishProgram`, `DeleteProgram`; `ProgramApiController`; `ProgramResource`, `ProgramStageResource`, `ProgramStepResource`; `ApiRoutes`, `Constants`, `libs/common` (routes, abilities, schemas); `JetstreamServiceProvider`.
   - Left for later slices, so that this one stays small: the door is `members` for every program, and the columns of the door, the offer, "Start here", the visitors and the replacement come with their slices. There is no screen and no live update.
   - Tests: rules 1 to 6, 9, 10, 13 and 14 of section 10; each check of the database; each row of 4.9 that deletes something; `ApiTokenAbilitiesTest`, `OpenApiDocumentTest`, `BrunoCollectionTest`, `SecretAddressesTest`, `PolicyTest`.
   - It changes the state line of this design and its row in the index.
2. **P2. The page and the catalog** (M). Useful alone: the members find the programs, read the path and open its steps.
   - Files: `ProgramController` (catalog and page), two routes, `Pages/Programs/Index.tsx` and `Show.tsx`, the components `ProgramPath`, `ProgramStage`, `ProgramStepRow`; the entry in `CommunityShell` with `has_programs` in `CommunityResource` (one query); the column `start_here_for`, the reorder, the way back to draft; `ProgramsChanged`; `ExportCommunity` (`programs.json`); `SpaceNavigationCallersTest`.
   - Tests: the page as each person of section 6.3; the number of queries; the states of 7.1 and 7.2 without progress; the stories of the components; `LiveUpdatePayloadsTest`, `CommunityExportTest`; the release test.
3. **P3. Start, done and "Continue"** (M). Useful alone: a member starts a program, leaves, and comes back to the right step.
   - Files: the migration of `program_enrolments` and `program_marks`; `StartProgram`, `LeaveProgram`, `MarkProgramStep`, `MarkStageResult`; `ProgramCompletion`, called from `TrackLessonProgress` (a passed quiz goes through it); `NextStep`; the route `continue`; the progress in `ProgramPaths`; the action and the states of 7.2.1; `Community::removeUser`, `ExportUser`; the lines of the privacy policy, after the yes of the owner.
   - The pointer of 5.3 is written by the redirect of "Continue" and by a mark in this slice, and by the pages of the steps from P4.
   - Tests: 5.1, 5.2 and 5.3 as tables of cases; a course that gets a lesson after the completion; rules 7, 11 and 13; `UserExportTest`, `HostedLegalTextsTest`, `LegalTemplatesTest`.
4. **P4. The program beside the lesson, and on every step** (M). Useful alone: a person goes from step to step without coming back to the page of the program.
   - Files: `ProgramContext`; the four controllers `PageController`, `SpaceController`, `EventController`, `CommunityResourceController`; `ProgramOutline`, `ProgramBar`, `ProgramNext`; `SpacePages/Show.tsx` and the pages of an event, a resource and a space.
   - Tests: rule 12; the next step in another space; the end of a course that leads to a step; the page without the parameter is unchanged; the focus and the live region; one outline at each width.
5. **P5. The editor and the check** (L). Useful alone: a manager builds a program without a script.
   - Files: `Pages/Programs/Edit.tsx`, `PathEditor`, `StepPicker`, `ProgramCheckList`; `ProgramCheck`; the two routes of section 8.
   - Tests: a path built with the keyboard alone; each line of the check; 409; rule 4 in the picker; the leave guard; nested fields as plain text.
6. **P6. The door and the offer** (S). Useful alone: a program for the people of a group, with a page that shows everyone what it holds.
   - Files: the columns `door`, `offer_*`, the table `access_group_program`; `ProgramPolicy::start`; the access lines of the check; the fields in the editor.
   - Tests: the person outside; the names of the groups are in no answer to a member; a person who loses the group keeps the program; a deleted group.
7. **P7. "What comes next", and the archive with its new program** (S).
   - Files: `program_links`, `replaced_by_id`, the archive route, the block of 7.2, the two fields in the editor.
   - Tests: a link to a draft is not shown to a member; the three rules of the state; a deleted replacement.
8. **P8. "Your programs" everywhere** (S).
   - Files: `MyProgramsController`, `Pages/Programs/Mine.tsx`, `GET /api/v1/user/programs`, the card of the community home, the block of the dashboard, the entry of the main menu.
   - Tests: two communities; a program that the person cannot see any more; the number of queries of each card.

### 14.2 After it

9. **P9. Visitors** (M): section 11. Tests: rule 15, `LandingTest`, `PublicCommunityPageTest`, the join that comes back to the program.
10. **P10. The counts for the managers** (S): section 9.4. Tests: rule 8.

### 14.3 Then

11. **"Ask for access"**, with a queue (with #838 for the community): its own small design.
12. **Rooms** (#1412), then **cohorts** (section 13): their own designs.

## 15. What is left out, and where each attaches

| Left out                                        | Why                                                                                    | Where it attaches                              |
| ----------------------------------------------- | -------------------------------------------------------------------------------------- | ---------------------------------------------- |
| "Trial" on a step                               | It needs steps that change while people follow them: first see how teams edit          | A column on `program_steps`                    |
| An archived step with a link to the new way     | The same. Removing a step and adding the new one works in the first version            | A state and a key on `program_steps`           |
| The change list of a program, corrections first | It is worth writing when people came through. "New" covers the most common case        | A table `program_changes`, a block on the page |
| A map of the programs                           | A list first                                                                           | `program_links` holds the graph                |
| A cover image, and a rich text on the program   | The page has to answer "is it for me?". A picture and formatting do not help with that | `upload_usages.program_id`, a Markdown field   |
| A post, a chat message or a member as a step    | A step to the space does it. The author of a post can delete it                        | One column and one kind each                   |
| Steps locked in order, or by date               | The advice never locks                                                                 | #1441 for a course                             |
| Certificates, points, streaks, badges           | They reward the wrong thing                                                            | -                                              |
| Reminders ("you did not come back")             | A person does not owe a program anything                                               | -                                              |
| Copying a program, templates of programs        | No program exists yet                                                                  | #1450                                          |
| Taking a program along as files                 | #1837: one export for all the steps that the person reads, through `ProgramPaths`      | #1837                                          |
| A personal path in a personal community         | The personal layer decides it                                                          | #1524                                          |
| Selling, prices, payments                       | The platform sells nothing: the offer is a link                                        | -                                              |

## 16. Choices

Each one is decided, and the owner can overrule it. The most open ones first.

1. **A closed step counts in the total** (5.2). A person without access to it cannot complete the program, and the page says so in plain words. Refused: count only what is open, which gives two people two different programs and calls a half path complete.
2. **The managers write the title of a closed step, or the line shows its type only** (6.2). Refused: show the title of the target to everyone who sees the program. A program would then tell what its spaces keep.
3. **To save is to change the path in one moment** (7.6): one "Save" for the whole path, and one route. Refused: each row saves by itself, as on the page of a course. A path that people follow would be half changed for minutes.
4. **No notification at all in the first version** (section 8).
5. **No cover and no rich text** (section 15): emoji, title, outcome, plain text.
6. **The tick "I have the result" does not decide on a stage** (5.2). The steps decide. A person who has the result and skipped a step has both facts on the page.
7. **The door is asked at the start only** (5.4). A person who loses the group keeps the program in "Your programs", and each step follows its own space.
8. **A step whose target is deleted stays for the managers** (4.4), an exception to "exactly one" of ADR 0014.
9. **The database checks that a step and its target are of the same community** (section 4), with five more unique indexes. Refused: the actions alone, as for the groups of ADR 0041.
10. **The community export leaves the progress in programs out** (9.2). The progress of the courses is in it today. This design does not change that.
11. **The program is in the address of a step** (7.3), and a lesson that a person opens from its space shows its course as today. Refused: guess the program from the enrolments. A lesson can be in two of them.
12. **An optional step is folded and never the target of "Continue"** (5.3, 7.2).
13. **An event is done when the person says it** (5.1), and an event that is over without a replay does not count (5.2).
14. **A program goes back to draft only while nobody started it** (section 12).
15. **At most 3 programs are marked "Start here"** (section 8). Five answers to "where do I start?" are no answer.
16. **The counts start at 10 people and are rounded down to 5** (9.4).
17. **Visitors come after the first version** (P9), and each program is a choice of the managers.
18. **No programs in a personal community** (6.5).
19. **A moderator with "manage spaces" writes programs** (6.1): no new right. Refused: a right "manage programs", one more switch for the same people.
20. **"Enrolment" is a word of the code only** (2.2). The person starts a program.
21. **The time is shown only when every required step has one** (7.2).
22. **Five kinds in the database, seven words on the screen** (4.4).

## 17. What happens to the existing issues

| Issue | Title in short                                     | What happens                                                                                                                                                                                  |
| ----- | -------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| #1835 | Epic: programs and cohorts                         | Stays open as the epic. Gets the link to this design and one issue for each slice, P1 to P10                                                                                                  |
| #335  | Manage community billing                           | Close: the platform sells nothing. The offer is a link, and a paid access comes from the entitlements ([ADR 0047](../../adr/0047-entitlement-rules-feed-access-groups.md))                    |
| #613  | Integrate Stripe                                   | Close, for the same reason                                                                                                                                                                    |
| #838  | Request to join a public community                 | Changed: one design with "Ask for access" to a program: one queue, two doors (14.3)                                                                                                           |
| #869  | Selling access to a community                      | Close, for the same reason. What stays of it is an entitlement that lets a person in, a point for #838                                                                                        |
| #1189 | MCP server                                         | Linked: the routes of section 8 are its tools for programs                                                                                                                                    |
| #1334 | Uploaded lesson videos                             | Linked, not needed: a lesson with a video is a lesson                                                                                                                                         |
| #1410 | Courses overview                                   | Changed: a list of the courses is still useful in a community without programs. Its "Continue" and its locked courses take the components and the rules of P2 and P3, and its counts take 9.4 |
| #1412 | Live rooms                                         | Linked: the design after this one. A room belongs to an event or a space (13.8)                                                                                                               |
| #1413 | Events: places, waitlist, public page, paid events | Changed: the paid events go, the waitlist shares the queue of 14.3. The rest stays                                                                                                            |
| #1418 | AI agents for a community                          | Linked: a later agent reads through `ProgramPaths`, with the rights of the person who asks                                                                                                    |
| #1426 | Webhooks                                           | Linked: "program published" and "program completed", later                                                                                                                                    |
| #1440 | Comments on lessons                                | Linked: a lesson has the same comments with and without a program                                                                                                                             |
| #1441 | Courses: drip, order, video completion             | Changed: the watching of a video goes away (no watch position). The dates and the locks stay a matter of the course, and the schedule of a cohort is a plan (13.1)                            |
| #1443 | Recurring events, events page, calendar            | Linked: the sessions of a cohort are events (13.8), so the series come first there                                                                                                            |
| #1450 | Duplicate a space                                  | Changed: a cohort needs no copy of a course. The use that stays is a space of the same shape for a new cohort                                                                                 |
| #1452 | End date of a group membership                     | Linked: it is the end date of the access of a cohort (13.3)                                                                                                                                   |
| #1453 | Captions and transcripts                           | Linked to #1334 and #1412, no change                                                                                                                                                          |
| #1459 | Course dashboard, with names                       | Changed: the counts without names come from 9.4, and names exist only for the hosts of a cohort, after the notice (13.6). The list of all members with their progress goes away               |
| #1460 | Quiz options                                       | Changed: the free text with feedback becomes the result of a stage (13.7). The pass that is needed and the hidden answers stay                                                                |
| #1461 | Course spaces: draft state and publish step        | Linked: a draft course is one more reason for "Not open for you yet", and its publish step can reuse `ProgramCheckList`. The waitlist goes to 14.3                                            |
| #1482 | Notifications of events                            | Linked: a session of a cohort has the reminders of its event                                                                                                                                  |
| #1524 | Personal knowledge layer                           | Linked: a personal path (6.5)                                                                                                                                                                 |
| #1810 | Lock screen with the outline of a course           | Linked: it stays, for a course alone. A program shows its own words                                                                                                                           |
| #1811 | Lock screen for visitors                           | Linked: with P9. The rule for a visitor is decided there once, for both                                                                                                                       |
| #1837 | Take a course along                                | Linked: a program uses the same export, for the steps that the person reads                                                                                                                   |
| #1838 | Library of templates by the members                | Linked: an item of the library can become a kind of step later                                                                                                                                |
