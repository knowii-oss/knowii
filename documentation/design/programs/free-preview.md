# Free preview of a program, and "Join" from a link to a program (2026-12-26)

Status: Proposed (2026-12-26). Nothing is built. Tracking issues: #1881 (free preview) and #1883 ("Join" from a link), part of #1835. Decision records: [ADR 0086](../../adr/0086-a-page-can-be-a-free-preview-by-its-own-reading-rule.md) for the preview, and an amendment of [ADR 0044](../../adr/0044-public-spaces-for-visitors.md) ("Who can join", point 7) for the join. It adds to the [design of the programs](design.md).

A person who cannot open a program can try some of its lessons before they ask for access. The creator of the program chooses which ones. And a link to a program of an open community is a way in: the person joins, and arrives at the program.

Decided by the owner, and respected here:

1. The creator of a program offers some lessons as a free preview, as many as they want.
2. A link to a program of an open community offers "Join" and comes back to the program.

Sections 2 to 12 are the free preview. Section 13 is the join. Section 14 has the slices, section 15 what comes later, section 16 the choices. Every text between quotes is a word of the screen.

## 1. Facts about `main` at `4ac21d7c`

1. `SpacePolicy::view` is the one reading rule of a page, because a page has no policy of its own (`app/Policies/SpacePolicy.php:30`). `SpaceReaders` is the same rule for the database. `ReadableSpaces::among` and `NotificationAccess` ask the policy.
2. `SpaceAccess` runs before any item of a space is read: as the binding of `{space}` on the API, and as `SpaceAccess::forPage` on the pages (`app/Support/SpaceAccess.php:90`). A member without access gets a 403, or the lock page when `SpacePolicy::viewLocked` passes. A person who is not a member gets the answer of a space that does not exist.
3. A lesson is a page of a course space, and a section heading is a page with `kind = section`. A page never moves to another space and has no draft state (`app/Models/Page.php`).
4. The address of a page holds the slug of its space: `/community/{communitySlug}/space/{spaceSlug}/page/{pageSlug}` (`pages.show`).
5. `PageController::show` sends more than the page: the outline of the space, the position, the section, the previous and the next page, the counts of the course, the quiz, the program beside it and the permissions. It also writes the visit of the space.
6. A material belongs to a course, to a section or to a lesson ([ADR 0037](../../adr/0037-course-materials.md)). Each download asks `SpacePolicy::view` again. A video is the address of a YouTube or Vimeo video on the lesson, and loads after a press.
7. The review of a quiz attempt is the only answer that holds the right choices, and it also returns the counts of the course ([ADR 0038](../../adr/0038-lesson-quizzes.md)).
8. A page has no comments (#1440). There is no search in the content (#123), no feed, no sitemap entry for a page of a closed space and no cache of content on the server.
9. `DoneItems` is the one writer of `lesson_progress` and `program_marks`. `TrackLessonProgress` asks `SpacePolicy::trackProgress`: a member who reads the space. `MarkProgramSteps` asks for a start ("Start the program first", 422) and for an open step.
10. `ProgramPaths` is the only class that reads the steps for a person. It puts `ProgramStepView::open`, `closed`, `link` or `gone` on each step. A test keeps the word "program" out of every policy but `ProgramPolicy`.
11. "New lesson" goes to the people with progress in the course, and `NotificationAccess` then removes those who do not read the space (`app/Actions/Notifications/LevelTwoFanOut.php:129`).
12. `SpaceTreeChanged` (`community.space_tree.changed`) goes to the channel of the community and holds the cuid of the community only. The open page then asks for its props again, and `CommunityShell` handles a refusal and the lock page.
13. `UpdateSpace` sets `show_locked` to false when a space leaves the visibility `groups`, in the same write.
14. The people who manage the spaces set the visibility of a space and write its lock screen (`CommunityPolicy::manageSpaces`, `SpacePolicy::manageLockScreen`).
15. The lock screen shows no title of an item of its space ([locked spaces](../locked-spaces/design.md), 3.6, point 3).

The facts of the join are in 13.1.

## 2. Words

| Word on the screen   | Meaning                                                         |
| -------------------- | --------------------------------------------------------------- |
| Free preview         | A lesson or a page of a closed space that every member can open |
| Try the first lesson | The first action for a person who cannot start the program      |
| Without access       | The view of a program for a member who is in no access group    |
| Not open for you yet | A closed step, as today                                         |

"Trial", "sample" and "teaser" are not words of the interface. In the code: `free_preview`.

**The person who tries** is one definition, computed in one place (`ProgramContext`). It decides who gets the label, "Try the first lesson" and the path beside the step. It is a member who did not start the program, on a step that is an open lesson or page, and one of these is true:

1. they cannot start the program;
2. they read this lesson through the free preview only.

A person who started the program keeps every screen of the programs design, with no label: they are not a guest. A person who can start and who reads the space sees the page of today.

## 3. The rule: who reads a free lesson

**"Free preview" is a property of the page. The page has its own reading rule, and the program is only one place to set it.** [ADR 0085](../../adr/0085-a-program-points-at-its-steps-and-opens-nothing.md) stays: a program points at things and opens nothing. A lesson that is free is free everywhere: in its course, in each program that holds it, and in the API.

A new `PagePolicy` is the one place of the rule:

| Ability                         | Rule                                                                   |
| ------------------------------- | ---------------------------------------------------------------------- |
| `view(User, Page)`              | `SpacePolicy::view` of its space, or `preview`                         |
| `preview(User, Page)`           | All five lines below. It is an allow list: what is not in it is closed |
| `manageFreePreview(User, Page)` | `CommunityPolicy::manageSpaces`, and `SpacePolicy::view` of its space  |

`preview` is true when all of this is true:

1. the page has the mark `free_preview`;
2. it is a page or a lesson, not a section heading;
3. its space is a pages space or a course, with the visibility `groups`;
4. its community is a shared community;
5. the person is a member of the community.

`SpacePolicy::view`, `SpaceReaders`, `ReadableSpaces`, `NotificationAccess`, the channels and the binding of `{space}` **do not change**. A free lesson never makes its space readable. So everything that asks about the space stays closed without a new check, and only the places of section 5 that name `PagePolicy` give something.

## 4. The data

One column on `pages`, in one migration:

| Column         | Type                             | Check                                                                |
| -------------- | -------------------------------- | -------------------------------------------------------------------- |
| `free_preview` | boolean, not null, default false | `pages_free_preview_kind_check`: `kind = 'page' OR NOT free_preview` |

1. A partial index on `space_id` where `free_preview` serves the lock page, the list of the API and the limit.
2. No author and no date of the mark: nobody needs them, and they would be personal data.
3. **The mark is for a page of a space with the visibility `groups` only.** A page of a public space or of a space for members is open to every member already, and a mark there would say nothing. The refusal is a 422: "Every member can open this lesson already."
4. **At most 20 free previews in a space** (`Constants::MAX_FREE_PREVIEWS_PER_SPACE`). The refusal: "A space has at most 20 free previews. Take one away first."
5. The write locks the row of the space, so the visibility and the count are right when it stores the mark. `UpdateSpace` takes the same lock.
6. `Page::LIST_COLUMNS` gets the column. The mark is not mass assignable, and the create and the update of a page ignore it.

## 5. Place by place: what a person without access gets

"A person without access" is a member who does not read the space of the lesson. A person who is not a member gets nothing new anywhere: every answer for them is the one of today.

| Place                             | A free lesson                                                                                               | Every other lesson of the space                        |
| --------------------------------- | ----------------------------------------------------------------------------------------------------------- | ------------------------------------------------------ |
| Page of the lesson (`pages.show`) | 200, the page of 5.1                                                                                        | As today: 403, or the lock page                        |
| Page of the space, the course     | As today: 403, or the lock page. The lock page has one block with the free lessons (9.6)                    | The lock page never says that they exist, nor how many |
| Navigation                        | As today: no entry, or the space with its lock                                                              | The same                                               |
| Page of a program                 | An open step: title, link, minutes, "Free preview"                                                          | A closed step, as in 5.2 of the programs design        |
| Outline and end beside a step     | An open step                                                                                                | A closed step                                          |
| API, `{space}` routes             | As today: 403                                                                                               | As today: 403                                          |
| API, `/free-previews` routes      | The fields of 5.1                                                                                           | 404, as for a page that does not exist                 |
| API, a step of a program          | `can_open: true`, `target`, `free_preview: true`                                                            | `can_open: false`, no field of the target              |
| Search (#123), later              | A result, by `PagePolicy::view`                                                                             | None                                                   |
| Live events                       | `SpaceTreeChanged` after a change of the mark, with the cuid of the community only. No channel of the space | The same                                               |
| Notifications                     | None: "New lesson" and the rest ask about the space                                                         | None                                                   |
| Comments, when they come (#1440)  | Not a part of the preview                                                                                   | None                                                   |
| Files                             | The files and the links of this lesson. Not the ones of its section or of the course                        | None                                                   |
| Video                             | The video of the lesson                                                                                     | None                                                   |
| Images in the text                | Shown, as a part of the text                                                                                | None                                                   |
| Quiz                              | One line says that there is one. No question, no result                                                     | None                                                   |
| Progress                          | Their own mark                                                                                              | As today: they can take a mark of their own back       |
| Visits, "Where I am", unread dots | Nothing is written and nothing is shown                                                                     | The same                                               |
| Export of the person              | The title of a lesson done, by `PagePolicy::view`                                                           | The cuid, without the title                            |
| Export of the community           | `pages.json` has `free_preview`                                                                             | The same file, for its owner                           |
| Feeds, sitemap, search engines    | None. The page is `noindex`, as each page of a closed space                                                 | None                                                   |
| Caches                            | No cache of content on the server. The answer is `Cache-Control: private, no-store`                         | The same                                               |

### 5.1 What the preview of a lesson holds

The answer is built from an empty list, and each field is added on purpose. It is never the page of today with parts taken out.

| Field       | What                                                                                         |
| ----------- | -------------------------------------------------------------------------------------------- |
| The page    | `cuid`, `slug`, `title`, `body_html`, `video`, the author as on the page of today, the dates |
| `materials` | The files and the links of this lesson                                                       |
| `has_quiz`  | True or false                                                                                |
| `done`      | Whether this person did it (a lesson only)                                                   |
| `space`     | `name`, `slug`, `type`, and the locked shape of ADR 0082 when `viewLocked` passes            |
| `program`   | The program beside the step, when `?program=` gives one (9.4)                                |

Never in the answer: the Markdown source, the position of the lesson, how many lessons there are, the previous and the next lesson, the section, the outline, the counts of the course, a question of the quiz, the description or the access groups of the space, and any permission but false.

**The name of the space shows**, also when the space is hidden. The address of the page holds its slug (fact 4), and a lesson without the name of its course is hard to place. The setting says so before the press (9.1).

### 5.2 How a page of today becomes this page

`PageController::show` asks in this order:

1. `SpacePolicy::view` passes: the page of today, `SpacePages/Show`.
2. Else the page has the mark and `PagePolicy::preview` passes: `SpacePages/Preview`, a component of its own with its own props.
3. Else: the answer of `SpaceAccess::forPage`, as today.

Point 2 reads one page by its slug, its space and its mark. A page without the mark and a page that does not exist take the same way to point 3, with the same answer and the same queries.

The two pages share their parts (the title, the text, the video, the files), so a lesson looks the same. When the person gets access while the page is open, the event of the community asks for the props again, and the page becomes `SpacePages/Show`, as the lock page becomes the space today.

## 6. Who may set it

| Person                                               | May set and take away                                       |
| ---------------------------------------------------- | ----------------------------------------------------------- |
| Owner, admins                                        | Yes                                                         |
| Moderator with `manage_spaces` who reads the space   | Yes                                                         |
| Moderator with `manage_spaces` who does not read it  | No. The step in the editor is "A step that you cannot open" |
| Moderator without `manage_spaces`, who edits lessons | No. They see the badge "Free preview"                       |
| Member, outsider, visitor                            | No                                                          |

It is the right that sets who can read the space and that writes the lock screen (fact 14), because the mark also decides who reads. The right to write a lesson is not enough.

The people who manage the spaces also write the programs, so a creator needs no other person for it.

## 7. When something changes

| Change                                                     | A person without access                                                                  | What stays                                                                                  |
| ---------------------------------------------------------- | ---------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------- |
| The mark is set                                            | The lesson opens at the next request. An open program page shows it by itself            | -                                                                                           |
| The mark is taken away                                     | The next request gets the 403 or the lock page. An open page is closed by the live event | What they marked as done                                                                    |
| The text of a free lesson changes                          | The new text at the next load                                                            | -                                                                                           |
| The lesson is deleted                                      | The answer of a closed lesson. The step is gone, as in 3.6 of the programs design        | -                                                                                           |
| The space gets the visibility `members` or `public`        | Every member reads the whole space                                                       | The marks go, in the same write as `show_locked` (fact 13)                                  |
| The space goes back to `groups`                            | Closed, with no free lesson                                                              | Nothing comes back by itself: the manager decides again                                     |
| The access groups of the space, or its space group, change | The free lessons stay free                                                               | The marks                                                                                   |
| "Show locked" is switched on or off                        | The free lessons stay free. The block of the lock page comes and goes with it            | The marks                                                                                   |
| A lesson moves to another space                            | Not possible today                                                                       | The change that adds it clears the mark when the new space is not the old one               |
| A lesson or a course is a draft (#1461)                    | Not possible today                                                                       | The change that adds it puts "is published" in `PagePolicy::preview`: a draft is never free |
| The program is a draft again, archived or deleted          | The lesson stays free: the mark is on the lesson                                         | The marks. The two dialogs say it (9.1)                                                     |
| A step is taken out of the program                         | The lesson stays free                                                                    | The mark. The bar says it (9.1)                                                             |
| The person gets access                                     | The whole space, and the page of today                                                   | What they marked as done counts                                                             |
| The person loses the access again                          | The free lessons stay open for them                                                      | Their marks                                                                                 |
| The person leaves the community                            | Nothing                                                                                  | Nothing: `Community::removeUser` takes their marks, as today                                |

A change of the mark sends `SpaceTreeChanged` after the commit, one time for each request, also for several lessons. It sends no notification.

## 8. Progress, before and after the access

1. A person who tries can mark a free lesson or page as done. It is the same row as every mark: `lesson_progress` for a lesson, `program_marks` for a page. So it counts at once when they get access and start: "2 of 12 steps done".
2. **"Start this program" stays behind the door** (`ProgramPolicy::start`). A person who tries has no enrolment, no "Continue" and no entry in "Your programs".
3. Beside a program, the mark goes through the route of the step. `MarkProgramSteps` asks for a start, as today, or for a person who tries (section 2). For everybody else, "Start the program first" stays.
4. Without a program, a free lesson has "Mark as done" too, through the route of the preview (10). A page that is not a lesson has no mark without a program, as today.
5. A person can always take back their own mark, also when the lesson is closed again.
6. A closed course says "You did 2 lessons here.", or the words that the programs design has then, also when these lessons were free.
7. The completion of a program needs a start. A person who did the free steps only completed nothing.
8. The counts of the course are not on the preview: they say how many lessons the course has.

## 9. The screens

The rules of the programs design hold: container queries, both themes, 44 px targets, one primary button, no text in an image.

### 9.1 The editor of the program

**On a step.** The opened row of a lesson or a page has a switch:

- The name: "Free preview".
- Under it: "Every member of Writers Club can open this lesson, also in its course and in other programs. They see the name of its space: Writing course."
- It acts at once, and says "This lesson is free now." or "This lesson is closed again for people without access." with "Undo". It belongs to the lesson and not to the program, so "Save", the version and the draft state do not touch it.
- While the program is a draft, the line under the switch adds: "The lesson is free as soon as you switch this on, also while the program is a draft."

| The step                                                   | In the place of the switch                                                                                   |
| ---------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------ |
| A lesson or a page of a space for members, or a public one | "Every member can open this lesson already."                                                                 |
| A step that the manager cannot open                        | Nothing                                                                                                      |
| A whole course                                             | "Free preview is for a lesson or a page. Add the lessons of this course as steps to make some of them free." |
| An event, a resource, a space or a web address             | Nothing                                                                                                      |

A closed row shows the badge "Free preview" after its type and time, as the members see it.

**The shortcut.** Above the path, "Make the first 3 steps free". It shows when no step of the program is free, when the program has more than 3 required steps, and when one of the first 3 can get the mark. A press opens one dialog:

> **Make the first 3 steps free?**
> Every member of Writers Club can then open:
>
> 1. What a note is for
> 2. Your first ten notes
> 3. Link two notes
>
> They also see the name of the space "Writing course".
>
> "Make them free" "Cancel"

The focus is on "Make them free". A step that every member can open already is in the list with "open already". A step that cannot get the mark has its reason: "a course cannot be free", "an event cannot be free", "you cannot open this step". The button then says what it does: "Make 2 steps free". All marks are stored, or none.

**The line.** Under the shortcut, or in its place: "3 of 12 steps are a free preview." When other steps are open to every member: "3 of 12 steps are a free preview, and 2 more are open to every member." It counts the required steps, as every number of a program. With no free step and all steps open: no line.

**The view "Without access".** The choice at the top gets a third value: "Edit", "As a member", "Without access". It shows the page of the program with the words of now, as a member in no access group sees it: the free steps with their label, the closed steps as in 5.2, "Try the first lesson" and the way to get access. The buttons do nothing. A step that the manager cannot open is shown closed, with one line above the page: "You cannot open step 4, so we show it closed here."

**The dialogs of today** get one sentence when the program has a free step:

- "Back to draft" and "Delete the program": "The free lessons stay free. You can change this on each lesson."
- "Remove" on a free step: the bar says "Step removed. The lesson stays free." with "Undo".

### 9.2 The check before the publication

These lines are added to the check of S7. They stop nothing.

| Line                                                                                                                      | When                                                                                | The way to correct            |
| ------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------- | ----------------------------- |
| "A person without access cannot try any step of this program."                                                            | No step is open for a member in no group, and one of the first 3 can get the mark   | "Make the first 3 steps free" |
| "Step 1 is closed for a person without access, and step 3 is free. Make step 1 free too, so they start at the beginning." | The first required step is closed, a later one is free, and step 1 can get the mark | "Make step 1 free"            |
| "Step 2 has a quiz. The quiz is not in the free preview."                                                                 | A free lesson with a quiz                                                           | "Open step 2"                 |
| "Every step is open to every member, so access adds nothing to read."                                                     | The door is `groups` and every required step is open without a group                | "See the free steps"          |

A line about a preview step that people cannot open does not exist: with the rule of section 3, a lesson with the mark is open to every member (choice 5).

The check of S7 asks one method whether a step is open for a group, `isOpenFor(group, step)`. A free lesson is open for every group, so a free step never gives "Step 4 is not open for the people of Gold".

### 9.3 The page of the program, for a person who cannot start

From top to bottom, with one primary button:

1. The title, the outcome, the facts, as today. Under them: "You can already open 4 of the 12 steps."
2. **"Try the first lesson"**, the primary button. Under it, the title and the time: "What a note is for, 10 min".
3. Beside it from a container of `@md`, and under it below that: the way to get access as a secondary button (the offer, "How to get access", or "Ask the team").
4. The description, then the path.

| The first open step in the order of the path  | The button                                  |
| --------------------------------------------- | ------------------------------------------- |
| Step 1 is a lesson                            | "Try the first lesson"                      |
| A later lesson                                | "Try a free lesson"                         |
| Step 1 is a page                              | "Try the first page"                        |
| A later page                                  | "Try a free page"                           |
| No open lesson or page, but another open step | "Open the first step", as today             |
| Nothing is open                               | The way to get access is the primary button |

When the person did some of the free steps, the button opens the first one that is not done: "Go on with a free lesson". When all are done, the way to get access is the primary button, and above it: "You did every free step. What you did stays done when you get access."

**A step** that is open keeps its row of today: number, title as a link, type, time, and then the label "Free preview". The label is on each lesson and page that this person can open and that they reach as a person who tries. An event, a resource, a space or a web address that is open has no label. A closed step has no label. The circle of a step that the person did shows its check.

**A person who can start** (the door is for members, and some lessons are in a closed space): "Start this program" is the primary button, as today, with no "Try". The label is on the lessons that they read through the preview only.

A person who started sees no label.

### 9.4 A free lesson

The page has the same width, type and parts as a lesson of today.

1. **The breadcrumb.** With the program beside it: the community and the program. Without it: the community and the name of the space, as a link to its lock page when the space shows locked, else as text.
2. **The line above the title**: the badge "Free preview", then "Lesson, 10 min" with a program (the time comes from the step), else "Lesson". Never "Lesson 3 of 40".
3. The title (`h1`), the video, the text, the files of this lesson.
4. With a quiz: "This lesson also has a quiz. It opens when you get access."
5. The end (9.5).

**With `?program=`**, a person who tries gets the path beside the lesson, as a person who started (6.3 of the programs design): a column from 1600 px, and a closed bar "Step 1 of 12: Notes that work" below that. It opens no closed step. The number of steps is not a secret: the page of the program says it. This also holds for an open lesson of a space for members, when the person cannot start the program: the free steps are one way, whatever opens them.

For every other person the parameter gives nothing and makes no error, as today: no program, an unknown one, a draft, one of another community, a step that is not in the program.

The end of the page never writes "the step that was open last": that belongs to an enrolment.

### 9.5 The end of a free lesson

**With a program, when a later free step is not done:**

- "Done, next:" with the title, the type and the time of the next open lesson or page. A press marks this step and opens the next one.
- "Mark as done" under it, and "Previous free step" when there is one.
- What it goes past: "Step 2 is not open for you yet.", as today.

**With a program, at the last free step.** The end is a block with a title, and the way to get access is the primary button:

> **That was the last free step**
>
> With access, you go on with 9 more steps, about 5 h. At the end you will have:
>
> - ten notes that link to each other
> - a small set of notes that you use each day
>
> "Get the whole path" (the offer, in the words of the managers)
>
> "Mark as done" "Back to the program"

1. The list has the results of the stages, or the outcome for a program with one stage. It is what the page of the program shows already.
2. "about 5 h" shows only when each of these steps has its minutes. Else: "9 more steps".
3. The primary button is the offer, or "How to get access" for a space that shows locked, or "Ask the team". For a person who can start: "Start this program".
4. Under "Mark as done", after a press: "What you did stays done when you get access."
5. When an earlier free step is not done: "You did not do step 1 yet." with a link to it, above the button.
6. After "Mark as done", the block does not move and the button stays the same.

**Without a program**: "Mark as done" (a lesson only), then "This is a free lesson of Writing course." with "How to get access" for a space that shows locked, else "Ask the team". When the person started a program that holds this lesson, the quiet line of today is there too: "Step 4 of Notes that work. Go on there."

Nothing opens by itself, there is no countdown, and no text says that time runs out.

### 9.6 The lock page, the course and the lesson

1. **The lock page** of a pages space or a course gets one block under the text of the managers: "Try it first", then "These lessons are free for every member of Writers Club.", then the titles as links, in the order of the course. Without a free lesson there is no block. It says nothing about the other lessons. It is the one exception to 3.6, point 3, of the design of the locked spaces.
2. **The list and the editor of a course**, for the people who manage its pages: the badge "Free preview" on the row of a free lesson. The members with access see no badge.
3. **The menu of a lesson**, for a person of section 6: "Make it a free preview" and "Take the free preview away". The first one asks, with the sentence of 9.1. This is how a course without a program gets a free lesson.
4. **The settings of a space**: when a manager changes the visibility of a space with free lessons to `members` or `public`, the form says "Every member can then open the whole space, so its 3 free previews go."

### 9.7 Empty, slow, error and offline

| State                                                       | The screen                                                                                                |
| ----------------------------------------------------------- | --------------------------------------------------------------------------------------------------------- |
| No free step                                                | The page of a program and the lock page as without this design                                            |
| A free lesson without text                                  | "This page has no text yet." as today, and the end                                                        |
| The switch is slow                                          | It shows the new state at once, and is busy until the answer. A second press waits                        |
| The switch does not work                                    | It goes back, with "The free preview did not change. Try again." and the reason of a 422 in its own words |
| The shortcut does not work                                  | The dialog stays open with the reason, and nothing changed                                                |
| A step got closed for the manager in between                | "You cannot open step 2 any more." in the dialog. Nothing changed                                         |
| The mark is taken away while a person reads                 | The lock page, or the community home with "You no longer have access to this page.", as today             |
| The mark is taken away before "Done, next:"                 | The mark is refused (403). "This lesson is not free any more." and the way to get access                  |
| The next free step was closed in between                    | The page of the program, with the state of now                                                            |
| Offline, on "Mark as done", on the switch, on "Done, next:" | The words of 6.6 of the programs design: what did not happen, and "Try again". The text on the page stays |
| Signed out while reading                                    | The sign-in page after the next press, and back to the lesson                                             |
| A file or a video does not load                             | As on a lesson of today                                                                                   |

### 9.8 Keyboard, screen reader, 360 and 1280 px

1. **Focus.** After "Try the first lesson" the focus is on the title of the lesson, as after each step. After the switch, the shortcut and an "Undo" it stays on the control. When the shortcut goes, the focus goes to the line "3 of 12 steps are a free preview."
2. **Names.** A free step reads "What a note is for, Lesson, 10 min, Free preview". The switch is a `switch` with the name "Free preview: What a note is for" and its sentence as its description. The label is text: no color, no icon alone.
3. **Live region**: "This lesson is free now.", "3 steps are free now.", "Step 1 is done.", one time each.
4. **The end block** is a region with its title as its name. Its title gets no focus by itself.
5. **360 px**: the primary button has the full width, the way to get access is right under it, and both are on the first screen with a title of one line. The label wraps under the title of the step and is never cut. The three values at the top of the editor stay on one line. No sideways scroll at 320 px and at 400 % zoom.
6. **1280 px**: the two buttons are on one line. The text keeps its `readable-width`.
7. **Forced colors**: the label has a border, and the switch shows its state without its color.

## 10. The API

Paths are under `/api/v1/communities/{community}`, with cuids. The routes of a space keep their binding and their answers. A person without access uses routes of their own, so no route of today opens.

| Route                                                            | Ability             | What                                                                                                        | Slice |
| ---------------------------------------------------------------- | ------------------- | ----------------------------------------------------------------------------------------------------------- | ----- |
| `GET /free-previews`                                             | `pages:read`        | The free lessons and pages of the community, paginated: `cuid`, `title`, `type`, `space` (name, slug, type) | P1    |
| `GET /free-previews/{previewPage}`                               | `pages:read`        | One of them, with the fields of 5.1                                                                         | P1    |
| `GET /free-previews/{previewPage}/materials/{material}/download` | `pages:read`        | A file of this lesson. The access is asked at each download                                                 | P1    |
| `PUT`, `DELETE /free-previews/{previewPage}/done`                | `pages:read`        | The own mark on a free lesson. 422 for a page that is not a lesson                                          | P1    |
| `PUT`, `DELETE /spaces/{space}/pages/{page}/free-preview`        | `communities:write` | Set the mark, take it away. 200 with the page. A repeat changes nothing                                     | P1    |
| `POST`, `DELETE /free-previews`                                  | `communities:write` | `{"pages": ["..."]}`, 20 at most: set the marks, take them away. All or none                                | P2    |

1. **The binding `{previewPage}`** (`App\Support\PreviewAccess`) is the only way to these pages: a page with the mark, of this community, for which `PagePolicy::preview` passes. A page without the mark, a page of another community, a section heading and an unknown cuid get the same 404. A person who is not a member gets the 404 of a community that does not exist for them, as today. A visitor gets 401.
2. A member with access to the space reads these routes too, with the same fields.
3. **Status codes** of the write: 403 for a member without the right, 422 for a rule of section 4, 404 for an unknown page. In the list form, a page that the caller cannot read and one that does not exist get the same 422, which names its place: `pages.1`.
4. `communities:write`, and not `pages:write`: the mark decides who reads, as the visibility and the lock screen do. A token that writes lessons cannot open one.
5. **`PageResource`** gets `free_preview` for the people who manage the pages. **`ProgramStepResource`** gets `free_preview`: true when the caller opens the step through the preview only, false when not, absent on a closed step, and absent for a token without `pages:read`. For a manager it also gets `access`: `members` (open to every member), `free`, `locked` (closed, the space shows locked), `hidden` (closed), or null for a step that they cannot open. The view "Without access" and the check use it.
6. `PUT /programs/{program}/steps/{step}/mark` accepts a person who tries (section 8, point 3).
7. Each route has its OpenAPI text, its Bruno request, its mirror in `libs/common/src/lib/constants.ts`, its limit of requests and its row in `ApiTokenAbilitiesTest`. `previewPage` goes in the list of `SecretAddressesTest`.

## 11. Personal data

Nothing new. The marks of a person who tries are the rows of `lesson_progress` and `program_marks`, which the privacy policy names already, with the same readers (the person only), the same exports and the same end. The mark `free_preview` holds no person. No count of the people who tried a lesson is kept or shown. The legal texts do not change.

## 12. The rules that hold, and their tests

| #   | The rule                                                                     | The test                                                                                                                                                                           |
| --- | ---------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | One place says who reads a free lesson                                       | An architecture test: `free_preview` is named only by `PagePolicy`, `PreviewAccess`, the write actions, the resources, the exports and `ProgramPaths`                              |
| 2   | A person without access reads the free lessons and nothing else of the space | A walk over every route with a space or a page in it (as `SpaceRoutesAnswerTheSameTest`), in a space with one free lesson: each answer is the one of the same space without a mark |
| 3   | The preview holds the fields of 5.1 only                                     | The whole serialized answer, page and API, equals the list of keys. A course with words that are unique in each other lesson, section, file and quiz: none is in it                |
| 4   | A page without the mark answers as one that does not exist                   | The page and the API, with a hidden space and a space that shows locked: the same status, the same body, the same number of queries                                                |
| 5   | Each line of the rule of section 3 is needed                                 | A table of cases with one line false each time: no mark, a section, each other type of space, each other visibility, a personal community, a person outside                        |
| 6   | An outsider and a visitor get nothing new                                    | The page, the API, the program and a link of a file, for a free lesson: the answers of a closed one                                                                                |
| 7   | To take the mark away closes the lesson at the next request                  | The page, the API and a file, before and after. The event has the cuid of the community only (`LiveUpdatePayloadsTest`)                                                            |
| 8   | Only the people of section 6 set the mark                                    | Each person of the table, on each route that writes the mark. The create, the update and the duplicate of a page ignore the field                                                  |
| 9   | A space that leaves `groups` has no mark, and none comes back                | `groups` to `members` to `groups`. Two requests at the same moment: a mark and a change of the visibility                                                                          |
| 10  | A free lesson gives no notification, no channel and no visit                 | "New lesson" after a mark as done by a person who tries: no row. The channel of the space refuses. No row in the visits                                                            |
| 11  | A program still opens nothing                                                | `ProgramReadersTest` as it is. A step of a published program without the mark stays closed                                                                                         |
| 12  | "Start this program" stays behind the door                                   | A person who tries marks a free step (200), cannot start (403), has no enrolment, and a closed step refuses the mark (403)                                                         |
| 13  | What was done counts after the access                                        | A mark, then the group, then a start: the count and the check are there                                                                                                            |
| 14  | `?program=` gives the path to a person who started or who tries, only        | The cases of rule 11 of the programs design, with a free lesson                                                                                                                    |
| 15  | The lock page names the free lessons and no other                            | The whole props of the lock page, with two free lessons of five                                                                                                                    |
| 16  | The limits hold                                                              | The 21st mark, also with two requests at the same moment. A list of 21                                                                                                             |
| 17  | A program with free steps costs the queries of a program without them        | The count of 6.8 of the programs design does not change                                                                                                                            |

The release test has the keys and the manual points: [release-test.md](release-test.md), "The free preview" and "Join from a link".

## 13. "Join" from a link to a program (#1883)

### 13.1 Facts

1. `programs.show` is in the group of the signed-in pages with a verified address (`routes/web.php`). A visitor goes to the sign-in page before anything of the community is read, and the address waits in the session.
2. `ProgramController` checks the community first. A person who is not a member gets the page without access (`Communities/NoAccess`, 403) before the program is read. The page has the public shape of the community only when the community has a public page.
3. "Join" is `POST /communities/{community}/membership`, with `from`. `Landing::afterJoin` answers with the page to open, `metadata.landing`.
4. `Landing::ROUTES` lists the pages that a sign-up, a check of the address and a sign-in link can come back to. `LandingTest` compares it with the group `auth.optional`.
5. The refusals of a join are a 422 with their message: not verified, by invitation only, already a member, and "You cannot join this community by yourself. Ask the team for an invitation." for a person whom a manager removed.

### 13.2 The path, person by person

The community is a shared one and it is open, unless the row says something else.

| The person                                        | Opens the link                                                                                                                                 | Then                                                                                                                             |
| ------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| Visitor with an account                           | The sign-in page, with "Sign in, or create an account, to open this program." and the link "Need an account?". Never the name of the community | After the sign-in: the page of 13.3. With the second factor, or a sign-in link in the same browser, the same                     |
| Visitor without an account                        | The same page, then the sign-up                                                                                                                | The link of the mail makes the account with a verified address and opens the page of 13.3, also in another browser               |
| Signed in, address not verified                   | The page that asks to verify the address                                                                                                       | The link of the mail opens the page of 13.3                                                                                      |
| Signed in, not a member                           | The page of 13.3, with "Join Writers Club"                                                                                                     | After the press: the page of the program, with "You joined Writers Club"                                                         |
| Member                                            | The program, as today                                                                                                                          | -                                                                                                                                |
| Member who asks for a draft or an unknown program | The missing page, as today                                                                                                                     | -                                                                                                                                |
| Removed by a manager                              | The page of 13.3, the same as for everybody                                                                                                    | After the press: "You cannot join this community by yourself. Ask the team for an invitation." at the button. No member is added |
| Left by themselves                                | The page of 13.3                                                                                                                               | They join again, as today                                                                                                        |
| Not a member, community by invitation             | The page without access of today, also when an invitation waits for them                                                                       | -                                                                                                                                |
| Not a member, personal community                  | The page without access of today                                                                                                               | -                                                                                                                                |
| Unknown community                                 | The missing page of today                                                                                                                      | -                                                                                                                                |
| The community stops being open before the press   | The page of 13.3                                                                                                                               | "This community is by invitation only. Ask the team for an invitation.", then the page without access at the next load           |

**Before the join, a published program, a draft, an archived one and an unknown one give the same answer**: the same status, the same body but for the address, and the same queries, because the program is not read. After the join, when the new member does not see the program (`ProgramPolicy::view`), they land where a new member lands (the landing space, else the home) with "You joined Writers Club. We did not find the program of this link."

### 13.3 The page

The page without access has a third form, for `programs.show` of an open shared community (403, `noindex`):

> **This link leads to a program of Writers Club**
>
> Join the community to open it. Anyone with an account can join this community and read its members-only spaces.
>
> "Join Writers Club"
>
> Members see your name and profile. You can leave at any time.
>
> "Go to your communities"

1. The words come from the form of the address, never from a program.
2. The server sends the cuid, the name, the slug and the setting of the community, and nothing else: no description, no picture, no count, no team. The description of a community without a public page stays for its members.
3. "Join" is the button of today, with its states: busy, refused with the message at the button, offline with "You did not join. Try again."
4. The focus is on the title at the load, and after the join on the title of the program. At 360 px the button has the full width and is on the first screen.
5. Nobody joins without a press, also after a sign-up.

A community with a public page gets the same page for this address, in the place of the general one.

### 13.4 The code and the API

1. `NoAccessException` gets the kind `program`, and builds the shape of 13.3, point 2, from an empty list, only when `join_policy` is `open` and the community is shared.
2. `Landing` gets a second list beside `ROUTES`: `JOIN_ROUTES`, with `programs.show`. The link of a sign-up and of an address check keeps such an address, and the target is the address itself when the person is a member or the community is open and shared, else the home rule of today. A sign-in link in another browser keeps it for a member only, as each landing. `LandingTest` goes on comparing `ROUTES` with the group `auth.optional`.
3. `Landing::afterJoin` accepts a `from` of `JOIN_ROUTES`: the program when the new member passes `ProgramPolicy::view`, else the landing space, else the home.
4. The sign-in page shows its line when the waiting address has the form of `programs.show`. It is the same line for every community and every program, also for one that does not exist.
5. **The API does not change its answers before the join**: `GET /programs/{program}` is the same 404 for each program for a person who is not a member. `POST .../membership` with `from` returns the program as `metadata.landing`.

### 13.5 The tests

| #   | The rule                                                                                 | The test                                                                                       |
| --- | ---------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------- |
| 1   | A published, a draft, an archived and an unknown program answer the same before the join | `NoAccessPageTest`, the page and the API: status, props without the address, number of queries |
| 2   | Only an open shared community gives its name                                             | By invitation, personal and unknown: the answers of today                                      |
| 3   | The page has four fields of the community                                                | The whole props equal the list                                                                 |
| 4   | A visitor gets no name of a community                                                    | The sign-in page for an open, a closed and an unknown community: the same                      |
| 5   | The person comes back to the program                                                     | `LandingTest` and `LandingAfterJoinTest`: the rows of 13.2, one by one                         |
| 6   | A removed person does not join                                                           | `CommunityJoinTest`: the page is the same, the press gives the 422, no row                     |
| 7   | Nothing joins by itself                                                                  | A sign-up from the link: no membership before the press                                        |

### 13.6 The amendment of ADR 0044

"Who can join", point 7, gets this text (it is in the record already, marked as not built yet):

> An open community without a public space has no page for an outsider (the community home answers 403, as before), and no "Join" button on the web but in one place: **a link to a program**. A signed-in person who is not a member and opens the address of a program of an open shared community gets the name of the community, the sentence of the setting and "Join", and arrives at the program after the join. The program is not read before the join, so a published program, a draft and an unknown one give the same page. The sign-up, the sign-in and the check of the address come back to the address. A visitor sees no name of a community. A community by invitation and a personal community answer as before. The join also works through the API. There is no community directory.

## 14. The slices

**S** and **M** have the sizes of section 12 of the programs design. Each slice has its OpenAPI texts, its Bruno requests, its rows in `documentation/architecture/roles-and-permissions.md` and `backend.md`, its stories, and the state line of this design.

| Slice                                          | Size | After     | Can it ship alone                                                     |
| ---------------------------------------------- | ---- | --------- | --------------------------------------------------------------------- |
| **J**, "Join" from a link (#1883)              | S    | -         | Yes. It goes well with S7                                             |
| **S7**, the check, the door, the offer (#1867) | M    | S5        | Yes, with the points below                                            |
| **P1**, a free lesson                          | M    | S5        | Yes: a course has free lessons, with the lock page, without a program |
| **P2**, the preview in the programs            | M    | S7 and P1 | Yes                                                                   |

**What S7 builds for the preview**, and no more:

1. The way to get access as one object of the program (`offer`, `locked_space` or `team`), used by the page of the program now and by the end of a free lesson in P2.
2. The page of 9.3 with the two buttons and "You can already open 4 of the 12 steps.", for the steps that are open to a person outside the door by the rule of their space. So "Try the first lesson" exists before the mark does. No label "Free preview".
3. `isOpenFor(group, step)` as one method, where P2 adds one line.

**P1** (files): the migration, `PagePolicy`, `PreviewAccess`, `SetFreePreview`, `UpdateSpace`, `PageController`, `SpacePages/Preview.tsx`, the lock page, the menu and the badge of a lesson, `ExportUser`, `ExportCommunity`, the five routes. Tests: rules 1 to 10, 15 and 16 of section 12. `ProgramPaths` asks `PagePolicy::view` for a page in P1 too: a free lesson is an open step from the first day, without a label. For a person who started, `SpacePages/Preview` has the bar and the end of S6 from the first day.

**P2** (files): `ProgramContext` for the person who tries, `ProgramStepResource`, `MarkProgramSteps`, `ProgramHeader`, `ProgramSteps`, `LessonEnd`, the editor, the view "Without access", the shortcut with its route, the lines of the check. Tests: rules 11 to 14 and 17, and 16 for the list.

**J** (files): `NoAccessException`, `ProgramController`, `Landing`, `NoAccess.tsx`, `no-access-texts.ts`, `Login.tsx`. Tests: 13.5.

## 15. Later, and where each attaches

1. **People outside the community and visitors.** `PagePolicy::preview` takes a null user, for a community with a public page (`PublicCommunity::exists`), behind a choice of its own on the lesson: "every member" and "anyone on the internet" are two decisions. The page joins the group `auth.optional`. It comes with #1811 and with section 13, point 2, of the programs design.
2. **"Join" from a link to a free lesson**: `pages.show` in `JOIN_ROUTES`, with the same answer for each page of a closed space before the join.
3. **The quiz in the preview**: one route of its own under `/free-previews/{previewPage}`, whose answer has no counts of the course. The line of 9.4 goes then.
4. **An event, a resource or a course as a preview**: a mark on each, with a rule in its own policy. A whole course for free is a space for members today.
5. **Search** (#123): the index asks `PagePolicy::view` for a page.
6. **Comments on lessons** (#1440): they ask `SpacePolicy::view`, so a person who tries reads none.
7. **"Ask for access"** (#838): a third value of the way to get access, beside the offer and the team.
8. **Drafts and moves of lessons** (#1461): section 7.
9. **How many people tried**: with the rounded counts of the programs design (section 13, point 3), or never.
10. **The catalog says "3 free lessons"** on the card of a program: a count more in `ProgramCounts`.

## 16. Choices

Decided here. The owner can overrule each one. The first five differ from the proposals of #1881 or add to them.

1. **The preview has no quiz, not even its questions** (proposal: no quiz result until the start). Reason: the review of an attempt gives the right answers, and its answer holds the counts of the course (fact 7). A quiz without a result is a form that gives nothing back. One line says that the quiz is there.
2. **The files of the lesson only, not those of its section or of the course** (proposal: "its text, files and video"). Reason: the files of a course often are the course.
3. **The right is the one that sets who reads the space** (`manageSpaces`), and not the one that edits its lessons (proposal: "can manage the space of the lesson"). Reason: section 6. A moderator who writes lessons decides nothing about access.
4. **The mark exists only in a space for access groups, and goes when the space opens.** Reason: elsewhere it says nothing, and a mark that sleeps would open a lesson later without a decision.
5. **The check has no line for a preview step that people cannot open** (point 4 of the issue asks for it). Reason: the rule makes this state impossible. The check has four lines that help the creator in its place (9.2).
6. The right to read is on the lesson, not on the step (3). Refused: a right that comes from the program. One lesson can be in several programs, and each reader of a page would then have to ask about programs.
7. `SpacePolicy::view` does not change (3). Refused: "reads the space a little". Many places ask this question, and they mean the whole space.
8. A page and routes of their own for the preview (5.2, 10). Refused: the page of today with its parts hidden. A part that is added later would show by itself.
9. The members first (issue, point 2). Visitors get a decision of their own later (15).
10. The mark acts at once, outside "Save" (9.1). Reason: it belongs to the lesson. Refused: store it with the program, where a draft would hold a promise about a lesson of another place.
11. The name of the space shows, and the setting says so (5.1). Refused: an address without the space, which would give each free lesson two addresses.
12. A person who tries gets the path beside the lesson (9.4). It changes rule 11 of the programs design. Reason: without it, the second free lesson needs a way back to the program.
13. A person who tries can mark, and cannot start (8). A start without access would make "Continue" and "Your programs" show a path that stops.
14. The way to get access is the primary button only when nothing is left to try (9.3, 9.5). Reason: a person who tried knows what they ask for.
15. At most 20 free previews in a space (4). It is more than a preview needs, and it keeps the lock page short.
16. No notification and no post when a lesson becomes free (7). A person says it better.
17. The mark stays when the program goes (7). Refused: take it away with the last program, because a course can have free lessons without a program.
18. No number of the people who tried (11).
19. "Join" from a link is for the address of a program only (13). The home, the catalog and the spaces of an open community without a public page answer as today: the decision of the owner is about the links to programs.
20. The page of the join has no description of the community (13.3). Reason: the managers wrote it for the members, when there is no public page.
21. The page of the join is the same for a person who was removed, and the press gives the message (13.2). It is the behavior of "Join" today.
22. The label "Free preview" is also on an open lesson of a space for members, for a person who cannot start the program (9.3). For them both are free to try, and two words for one thing would need an explanation. The editor keeps the two apart, because there the difference matters (9.1).
