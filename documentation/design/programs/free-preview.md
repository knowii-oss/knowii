# Free preview of a program, and "Join" from a link to a program (2026-12-26)

Status: Accepted (2026-12-26). Built: slice J, "Join" from a link (#1883), and the three slices of #1881. P1, a free lesson: the rule, the mark, the API, the exports, the page of a free lesson, the lock page, the menu of a lesson and the form of a space. P2a, the member who tries (built 2026-12-27): the label, the path beside a free lesson, its end, and the marks. P2b, the tools of the creator (built 2026-12-27): the labels and the switch in the editor, several steps at once, the view "Without access", and three lines of the check. Tracking issues: #1881 (free preview) and #1883 ("Join" from a link), part of #1835. Decision records: [ADR 0086](../../adr/0086-a-page-can-be-a-free-preview-by-its-own-reading-rule.md) for the preview, and an amendment of [ADR 0044](../../adr/0044-public-spaces-for-visitors.md) ("Who can join", point 7) for the join. It adds to the [design of the programs](design.md).

A person who cannot start a program can try some of its lessons before they ask for access. The creator of the program chooses which ones. And a link to a program of an open community is a way in: the person joins, and arrives at the program.

Decided by the owner, and respected here:

1. The creator of a program offers some lessons as a free preview, as many as they want.
2. A link to a program of an open community offers "Join" and comes back to the program.

Sections 2 to 12 are the free preview. Section 13 is the join. Section 14 has the slices, section 15 what comes later, section 16 the choices. Every text between quotes is a word of the screen.

## 1. Facts about `main` at `4ac21d7c`

1. `SpacePolicy::view` is the one reading rule of a page, because a page has no policy of its own (`app/Policies/SpacePolicy.php:30`). `SpaceReaders` is the same rule for the database.
2. `SpaceAccess` runs before any item of a space is read: as the binding of `{space}` on the API, and as `SpaceAccess::forPage` on the pages (`app/Support/SpaceAccess.php:90`). A member without access gets a 403, or the lock page when `SpacePolicy::viewLocked` passes. They read one route of such a space, its lock screen (`{lockedSpace}`). A person who is not a member gets the answer of a space that does not exist.
3. A lesson is a page of a course space, and a section heading is a page with `kind = section`. A page never moves to another space and has no draft state (`app/Models/Page.php`).
4. The address of a page holds the slug of its space: `/community/{communitySlug}/space/{spaceSlug}/page/{pageSlug}` (`pages.show`).
5. `PageController::show` also sends the outline of the space, the position, the section, the previous and the next page, the counts of the course, the quiz, the program and the permissions. It writes the visit of the space.
6. A material belongs to a course, to a section or to a lesson ([ADR 0037](../../adr/0037-course-materials.md)). Each download asks `SpacePolicy::view`. With a storage service, the answer is a signed address that works for 5 minutes.
7. The review of a quiz attempt holds the right choices and the counts of the course ([ADR 0038](../../adr/0038-lesson-quizzes.md)).
8. `DoneItems` is the one writer of `lesson_progress` and `program_marks`. `TrackLessonProgress` asks `SpacePolicy::trackProgress`, also to take a mark back. `MarkProgramSteps` asks for a start and an open step to mark, and for neither to take a mark back.
9. At `community.space_tree.changed`, `CommunityShell` asks again for `spaceGroups`, `space`, `programs` and `program` only. After a new connection it asks for `SHELL_PROPS`. When the answer is another page (the lock page, or the space after an access), that page comes with all its props.
10. `UpdateSpace` sets `show_locked` to false when a space leaves the visibility `groups`. It locks the community, then the space.
11. The people who manage the spaces set the visibility of a space and write its lock screen (`CommunityPolicy::manageSpaces`, `SpacePolicy::manageLockScreen`).
12. The tab forgets its history when a space that it could read closes (`apps/knowii/src/history-spaces.ts`). It knows this from the navigation and from a refusal.
13. #1884 adds the whole course as a step. `ProgramContext` then finds a program for each lesson of that course.

The facts of the join are in 13.1.

## 2. Words

| Word on the screen   | Meaning                                                         |
| -------------------- | --------------------------------------------------------------- |
| Free preview         | A lesson or a page of a closed space that every member can open |
| Try the first lesson | The first action for a person who tries                         |
| Without access       | The view of a program for a member who is in no access group    |

"Trial", "sample" and "teaser" are not words of the interface. **"Free" is for a lesson or a page. "Open" is for a step of any kind.**

**The person who tries** is one definition for the whole program, in one method (`ProgramContext::tries`): a member who did not start the program, while it is published, and whom its door does not let in (`ProgramPolicy::start` refuses). Everybody else gets the rules of the programs design: a person who started, a person who can start, and each reader of an archived program.

A page of a pages space has the second form of each text:

| For a lesson                                                    | For a page                                                  |
| --------------------------------------------------------------- | ----------------------------------------------------------- |
| "Every member of Writers Club can open this lesson"             | "Every member of Writers Club can open this page"           |
| "This lesson is free now.", "This lesson is not free any more." | "This page is free now.", "This page is not free any more." |
| "This is a free lesson of Writing course."                      | "This is a free page of Writing guides."                    |
| "These lessons are free for every member of Writers Club."      | "These pages are free for every member of Writers Club."    |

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

`App\Support\PreviewAccess` holds every query that finds a free page: one page by its address or its cuid, and the list. The list is the same rule in SQL, and the table of cases of 12, rule 5, runs against both.

`SpacePolicy::view`, `SpaceReaders`, `ReadableSpaces`, `NotificationAccess`, the channels and the binding of `{space}` **do not change**. A free lesson never makes its space readable, so everything that asks about the space stays closed without a new check.

## 4. The data

One column on `pages`: `free_preview`, boolean, not null, default false, with the check `kind = 'page' OR NOT free_preview`, and a partial index on `space_id` where it is true.

1. No author and no date of the mark: nobody needs them.
2. **The mark changes neither the author nor the date of the lesson**, when it is set, taken away or cleared. The writes do not touch `updated_at` and `author_id`.
3. **The mark is for a page of a space with the visibility `groups` only.** Any other page is open to every member already. The refusal is a 422: "Every member can open this lesson already."
4. **At most 20 free previews in a space** (`Constants::MAX_FREE_PREVIEWS_PER_SPACE`): "A space has at most 20 free previews. Take one away first."
5. The write locks the community (`FOR KEY SHARE`), then the spaces in the order of their `id`, as `UpdateSpace` starts. So the visibility and the count are right when it stores the mark.
6. When a space leaves `groups`, `UpdateSpace` clears the marks in the same transaction as `show_locked`.
7. The mark is not mass assignable, and the create and the update of a page ignore it.

## 5. Place by place: what a person without access gets

"A person without access" is a member who does not read the space of the lesson. A person who is not a member gets nothing new anywhere. For every other lesson of the space, each answer is the one of today: 403, or the lock page, and it does not say how many lessons there are.

| Place                                | A free lesson                                                                                                                                                                                                                                                                                                                                                                                                                                             |
| ------------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Page of the lesson (`pages.show`)    | 200, the page of 5.1                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| Page of the space, navigation        | As today: 403, or the space with its lock. The lock page has one block with the free lessons (9.6)                                                                                                                                                                                                                                                                                                                                                        |
| Page of a program, outline and end   | An open step                                                                                                                                                                                                                                                                                                                                                                                                                                              |
| A whole course as a step             | The step stays closed (5.3)                                                                                                                                                                                                                                                                                                                                                                                                                               |
| API, `{space}` routes                | As today: 403                                                                                                                                                                                                                                                                                                                                                                                                                                             |
| API, `/free-previews` routes         | The fields of 5.1. Every other cuid: 404, as for a page that does not exist                                                                                                                                                                                                                                                                                                                                                                               |
| API, a step of a program             | `can_open: true`, `target`, `free_preview: true`. For a hidden space, `target.space` has the slug only, as in 5.1                                                                                                                                                                                                                                                                                                                                         |
| Picker of the editor, save of a path | Nothing: both go on asking about the space, so a manager adds only from a space that they read                                                                                                                                                                                                                                                                                                                                                            |
| Search (#123), later                 | A result, by `PagePolicy::view`                                                                                                                                                                                                                                                                                                                                                                                                                           |
| Live events                          | `SpaceTreeChanged` after a change of the mark, with the cuid of the community only. No channel of the space                                                                                                                                                                                                                                                                                                                                               |
| Notifications, visits, unread dots   | None: they ask about the space                                                                                                                                                                                                                                                                                                                                                                                                                            |
| Comments (#1440, ADR 0097)           | Not a part of the preview: no comment, no count, no word about them                                                                                                                                                                                                                                                                                                                                                                                       |
| Files                                | The files and the links of this lesson. Not the ones of its section or of the course                                                                                                                                                                                                                                                                                                                                                                      |
| Quiz                                 | One line says that there is one. No question, no result, and each route of the quiz refuses                                                                                                                                                                                                                                                                                                                                                               |
| Progress                             | Their own mark (section 8)                                                                                                                                                                                                                                                                                                                                                                                                                                |
| Export of the person                 | The title of a lesson done, by `PagePolicy::view`. The cuid without the title when it is closed                                                                                                                                                                                                                                                                                                                                                           |
| Export of the community              | `pages.json` has `free_preview`                                                                                                                                                                                                                                                                                                                                                                                                                           |
| Feeds, sitemap, search engines       | None. The page is `noindex`                                                                                                                                                                                                                                                                                                                                                                                                                               |
| Caches                               | None on the server. The answer is `Cache-Control: private, no-store`                                                                                                                                                                                                                                                                                                                                                                                      |
| History of the tab                   | The tab remembers that it showed a free lesson of this community. It then forgets its history at each `community.space_tree.changed`, each new connection, each refusal and each lock page of this community (`history-spaces.ts`), so "Back" asks the server. A limit: a page outside the community, such as the dashboard, does not listen to this event, so "Back" from there to the lesson shows this one page, and the server gives every other page |

### 5.1 What the preview holds

Both answers are built from an empty list, and each field is added on purpose.

| Field                      | Page (`SpacePages/Preview`)                                                                                                                                     | API (`GET /free-previews/{previewPage}`) |
| -------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------- |
| `page`                     | `cuid`, `slug`, `title`, `type`, `body_html`, `video`, the author as today, the dates                                                                           | The same, flat                           |
| `materials`                | The files and the links of this lesson, each with its address under `/free-previews`                                                                            | The same                                 |
| `has_quiz`                 | True or false                                                                                                                                                   | The same                                 |
| `done`                     | Whether this person did it (a lesson only)                                                                                                                      | The same                                 |
| `space`                    | Shown locked: the shape of ADR 0082 (`cuid`, `name`, `slug`, `emoji`, `type`, `space_group_cuid`, `locked: true`). Else `name`, `slug`, `type`, `locked: false` | The same                                 |
| `community`, `spaceGroups` | What the shell has on each page for this member                                                                                                                 | -                                        |
| `program`, `inProgram`     | The program beside the step, and the quiet line (5.3)                                                                                                           | -                                        |

Besides these, the page has the props that every page shares, and nothing else: not the Markdown source, not the position of the lesson, no number of lessons, no other lesson, no permission.

**The name of the space shows**, also when the space is hidden: the address of the page holds its slug (fact 4). The setting says so before the press (9.1).

The preview listens to the channel of the community only. It does not copy the `useSocket` of `SpacePages/Show.tsx`.

### 5.2 Which page the address gives

`PageController::show` asks in this order: `SpacePolicy::view` passes, and it is the page of today; else `PreviewAccess` finds the page, and it is `SpacePages/Preview`; else it is the answer of `SpaceAccess::forPage`. A page without the mark and one that does not exist take the same way, with the same answer and the same queries.

The two pages share the title, the text, the video and the files. `CourseMaterials` gets its items and their addresses from the page, and does not load them from the route of the space there.

When the person gets the access while the page is open, it becomes `SpacePages/Show` (fact 9). When they lose it on a free lesson, it becomes the preview, with one message: "You no longer have access to Writing course. This lesson is free."

### 5.3 The program beside a free lesson

**A program is beside a free lesson only when the lesson itself is the step.** When the step is the whole course and the course is closed for the person, that program does not exist for the page:

1. `?program=` gives nothing and makes no error, and there is no quiet line.
2. No visit is written: neither the step nor `last_page_id`.
3. The step stays closed on the page of the program, and "Continue" goes past it. The answer names no other lesson and no number of lessons.

`ProgramContext` holds this rule, not the page: for a page that is read through the preview, only `program_steps.page_id` counts. It is a part of P1.

| The person     | A free lesson that is the step                                                           |
| -------------- | ---------------------------------------------------------------------------------------- |
| Started        | The bar, the end, the quiet line and the visit of the programs design (6.3), from P1     |
| Tries          | With `?program=`: the path and the end of 9.4 and 9.5, from P2a. No quiet line, no visit |
| Everybody else | The parameter gives nothing, as today                                                    |

## 6. Who may set it

| Person                                                            | May set and take away                                                                                                                         |
| ----------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- |
| Owner, admins, moderator with `manage_spaces` who reads the space | Yes                                                                                                                                           |
| Moderator with `manage_spaces` who does not read the space        | No. A free lesson of it is an open step for them, with the badge and "You cannot change this: the lesson is in a space that you cannot open." |
| Moderator without `manage_spaces`, who edits lessons              | No. They see the badge                                                                                                                        |
| Member, outsider, visitor                                         | No                                                                                                                                            |

It is the right that sets who can read the space (fact 11), because the mark also decides who reads.

## 7. When something changes

| Change                                                               | A person without access                                                                             | What stays                        |
| -------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------- | --------------------------------- |
| The mark is set                                                      | Open at the next request. An open program page and lock page show it by themselves                  | -                                 |
| The mark is taken away                                               | The next request gets the 403 or the lock page, also for a file. The live event closes an open page | What they marked as done          |
| The text changes                                                     | The new text at the next load                                                                       | -                                 |
| The lesson is deleted                                                | The answer of a closed lesson at the next press: an open page gets no event                         | -                                 |
| The space gets the visibility `members` or `public`                  | Every member reads the whole space                                                                  | The marks go                      |
| The space goes back to `groups`                                      | Closed, with no free lesson: the manager decides again                                              | -                                 |
| The access groups, the space group or "Show locked" change           | The free lessons stay free                                                                          | The marks                         |
| The program is a draft again, archived or deleted, or loses the step | The lesson stays free: the mark is on the lesson, and the screens say it (9.1)                      | The marks                         |
| The person gets access                                               | The page of today                                                                                   | What they marked as done counts   |
| The person loses the access again                                    | The free lessons stay open for them                                                                 | Their marks                       |
| The person leaves the community or is removed                        | As a person outside                                                                                 | Nothing (`Community::removeUser`) |
| A member blocks another one                                          | Nothing changes, as on a lesson of today                                                            | -                                 |

Not possible today, with a rule for the change that adds it: a lesson that moves to another space loses its mark, and a draft (#1461) is never free, by a line in `PagePolicy::preview`.

A change of the mark sends `SpaceTreeChanged` after the commit, one time for each request. It sends no notification.

## 8. Progress, before and after the access

1. A person without access can mark a free lesson as done, and a person who tries also a free page that is a step. It is the same row as every mark (`lesson_progress`, `program_marks`), so it counts at once when they get access and start.
2. **"Start this program" stays behind the door.** A person who tries has no enrolment, no "Continue", no "I know this already", no "I have the result", no visit pointer and no entry in "Your programs". A person who did the free steps only completed nothing.
3. Beside a program, the mark goes through the route of the step: `MarkProgramSteps` accepts a start, or a person who tries on a lesson or a page. For everybody else, "Start the program first" stays. Without a program, a free lesson has the route of 10. A page that is not a lesson has no mark without a program, as today.
4. **A person can always take their own mark back**, also when the lesson is closed for them now, and when it is not in a program any more. The route is `DELETE /own-marks/{page}` (10). It answers 204 without a body for each cuid, whether there was a mark or not, so it says nothing about the lesson. It looks for a row of this person in this community, and never for the page: a cuid of another community changes nothing.
5. On the screen, "Undo" is on the lesson while it is open. On the page of the program, a step that a person who tries did has its check as the control that takes it back, also when the step is closed now. For a course without a program that is closed again, there is no control in this version, only the route (15, point 10). The same holds for a closed lesson of a program that is archived or a draft again, because nobody tries it then.

## 9. The screens

The rules of the programs design hold: container queries, both themes, 44 px targets, one primary button, no text in an image.

**No text of the interface says that the link or the access opens a step.** The door of a program opens no space, so some steps can stay closed after it.

### 9.1 The editor of the program

**On a step.** The opened row of a lesson or a page has a switch, "Free preview", with the sentence: "Every member of Writers Club can open this lesson, also in its course and in other programs. They see the name of its space: Writing course." It acts at once, and says "This lesson is free now." or "This lesson is not free any more." The switch is its own way back, so it has no "Undo". It belongs to the lesson, so "Save", the version, the draft state and "Undo" of the bar do not touch it. The sentence ends with "It works at once, without "Save"."; while the program is a draft, with "It works at once, also while the program is a draft."; for a step that is not saved, with "It works at once, also before you save the program."

| The step                                                   | In the place of the switch                                                                                   |
| ---------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------ |
| A lesson or a page of a space for members, or a public one | "Every member can open this lesson already."                                                                 |
| A free lesson of a space that the manager cannot open      | The badge, and the sentence of section 6                                                                     |
| A whole course                                             | "Free preview is for a lesson or a page. Add the lessons of this course as steps to make some of them free." |
| Any other step                                             | Nothing                                                                                                      |

A closed row shows the badge "Free preview" after its type and time. A step that every member can open shows "open to every member" there, in quiet text, and only when the program has other steps too.

**What the server said last counts.** When two people change the same mark, the last answer of the server is on both screens, by the live event. The changes that the tab kept come back with the marks of now.

**The line.** Above the path: "3 of 12 steps are a free preview.", with "Change". When others are open to every member: "3 of 12 steps are a free preview, and 2 more are open to every member." It counts the required steps. With no free step, a button is in its place: "Make the first 3 steps free" when the program has more than 3 required steps and one of the first 3 can get the mark, else "Choose the free steps". Nothing is there when no step can get the mark.

**Several at once.** The two open one dialog, "Choose the free steps", with the sentence "Every member of Writers Club can open a free lesson, also in its course and in other programs. They see the name of its space." It has every step of the program in its order, also before the first save, with a checkbox, its type, its time and its space. The steps that are free now are chosen; the shortcut also chooses the first 3. A step that cannot change has its reason in the place of the checkbox: "Open to every member already", "A course cannot be free", "An event cannot be free", "You cannot open this step", "In a space that you cannot open".

The focus is on the button, and the button says what it does: "Make 2 steps free", "Take 1 free preview away", "Make 2 free, take 1 away", "Done". All changes are stored, or none. After it the line says "2 steps are free now." with "Undo", which takes the whole change back.

**The view "Without access"** is a third value beside "Edit" and "As a member". It shows the page of the program with the words of now, as a person who tries sees it (9.3), with the components of that page and the `page_access` of the server: the editor has no second rule of access. Above it: "This is the page for a member who is in no access group. Its buttons and links do nothing here." When every member can start the program, one sentence comes before: "Every member can start this program." A closed step has no state there, as in every answer for a closed step, so it counts in the total. A step that the manager cannot open is shown closed, with one more sentence above the page: "You cannot open step 4, so we show it closed here." On a phone, the menu of the program is beside the title, so the three values have the whole width.

**The words of today** get one sentence when the program has a free step. "Back to draft" and "Delete the program": "The free lessons stay free. You can change this on each of them." "Remove" on a free step: "Removed: Link two notes. The lesson stays free."

### 9.2 The check before the publication

Three lines, added to the check of S7. They stop nothing. The first two come only when the door is for access groups: with a door for every member, nobody tries. No line speaks of a step that the manager cannot open. The check loads again after each change of a mark.

| Line                                                                                                                      | When                                                                                        | The way to correct            |
| ------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------- | ----------------------------- |
| "A person without access cannot try any lesson of this program."                                                          | No lesson or page is open for a member in no group, and one of the first 3 can get the mark | "Make the first 3 steps free" |
| "Step 1 is closed for a person without access, and step 3 is free. Make step 1 free too, so they start at the beginning." | The first required step is closed, a later one is free, and step 1 can get the mark         | "Go to the switch of step 1"  |
| "Step 2 has a quiz. The quiz is not in the free preview."                                                                 | A free lesson with a quiz                                                                   | The step opens                |

The check asks one method whether a step is open for a group, `isOpenFor(group, step)`. A free lesson is open for every group.

### 9.3 The page of the program, for a person who tries

1. The title, the outcome, the facts, as today. Under them: "You can already open 4 of the 12 steps.", for each kind of step.
2. **The primary button**, with the title and the time of its step under it: "What a note is for, 10 min".
3. The way to get access as a secondary button: the link of the managers, else "How to get access" for a space that shows locked, else "Ask the team". Beside the primary one from a container of `@md`, under it below that.
4. The description, then the path.

| The first open lesson or page  | The primary button                                                                     |
| ------------------------------ | -------------------------------------------------------------------------------------- |
| Step 1                         | "Try the first lesson", "Try the first page"                                           |
| A later step                   | "Try a free lesson", "Try a free page"                                                 |
| Some are done                  | "Go on with a free lesson", "Go on with a free page": the first one that is not done   |
| All are done                   | The way to get access. Above it: "You did every free lesson. What you did stays done." |
| None, but another step is open | "Open the first step", as today                                                        |
| Nothing is open                | The way to get access                                                                  |

**A step** keeps its row of today. Each open lesson and page has the label "Free preview" after its type and time, whether the mark or its space opens it. A step of another kind and a closed step have no label. Nobody but a person who tries sees the label.

### 9.4 A free lesson

1. **The breadcrumb.** With the program: the community and the program. Without it: the community and the name of the space, a link to its lock page when it shows locked, else text.
2. **The line above the title**: the badge "Free preview", then "Lesson, 10 min" with a program, else "Lesson". Never "Lesson 3 of 40". Each reader of the preview gets it, also a person who started.
3. The title (`h1`), the video, the text, the files of this lesson.
4. With a quiz: "This lesson also has a quiz. It is not in the free preview."
5. The end (9.5).

**With `?program=`, a person who tries** gets the path beside the lesson, as a person who started (6.3 of the programs design): a column from 1600 px, and a closed bar "Step 1 of 12: Notes that work" below that. It also comes beside an open lesson or page of a space for members, when it is the step itself. An unknown program, a draft, one of another community and a step that is not in the program give nothing. The bar and the column say "2 of 12 steps done", as for a person who started. An open page of a space for members has no line "Free preview" above its title: only its row on the page of the program has the label.

**When the access comes while a person reads**, the page keeps the lesson, and a toast says "You can start Notes that work now." with "Open the program". When the lesson is not a step any more: "This page is not a step of the program any more.", with the same link. When the program is archived, a draft again or gone: "This program is not open now." with "Open the programs", the catalog of the community.

### 9.5 The end of a free lesson, for a person who tries

**When the way goes on** (a later lesson or page is open, and no required step before it is closed):

- "Done, next:" with its title, its type and its time. A press marks this step and opens the next one.
- "Mark as done", and "Previous" when there is a free step before it.
- A quiet text link: the way to get access, in the words of 9.3. One link, no other word.

**When the way stops** (the next required step is closed, or nothing comes after), a block with the way to get access as the primary button:

> **That was the last free step**
>
> This program has 12 steps.
>
> "Get the whole path" (the link, in the words of the managers)
>
> "Mark as done" "Back to the program"

1. When a later lesson or page is free, the title is "Step 4 is not open for you yet", and under the button: "Two later steps are free too:", then a list with a link to each one, with its title: "Step 11: Send it to one person". The list has three steps at most. The page of the program has them all. From a required step, the optional free lessons after it are in the list too: "Optional step: Write a letter". When only optional ones are left, the title is "That was the last required free step".
2. "12 steps" is the total at the top of the page of the program. The block has no other number, no time and no result: nothing there depends on what the access opens.
3. When an earlier free step is not done: "You did not do step 1 yet." with a link, above the button. It names three steps at most: "You did not do step 1, step 2, step 3 and other steps yet."
4. "Mark as done" does not move the block. After it: "What you did stays done."

**In both**, an open step of another kind that the way goes past has a line: "Step 4 is an event that you can open too." with a link to the page of the program.

**Without a program**, for each reader of the preview: "Mark as done" (a lesson only), then "This is a free lesson of Writing course." with "How to get access" for a space that shows locked, else "Ask the team".

Nothing opens by itself, there is no countdown, and no text says that time runs out.

### 9.6 The lock page, the course and the lesson

1. **The lock page** of a pages space or a course gets one block under the text of the managers: "Try it first", then "These lessons are free for every member of Writers Club.", then the titles as links, in the order of the course. For one lesson: "This lesson is free for every member of Writers Club." Without a free lesson there is no block. It is the one exception to 3.6, point 3, of the design of the locked spaces. The list is a prop of its own, `freePreviews`, asked again at `community.space_tree.changed` and in `SHELL_PROPS`.
2. **The menu of a lesson**, for a person of section 6: "Make it a free preview" and "Take the free preview away", from P1. The first one asks: "Every member of Writers Club can open this lesson, also in the programs that have it. They see the name of its space: Writing course." The editor of a program keeps the sentence of 9.1. When the space is hidden, it adds: "This space is hidden, so members find the lesson only by its link or in a program." After the press: "This lesson is free now." with "Copy the link" and "Undo", in a line under the buttons. The menu is "More": it holds the free preview, "Copy the link" on a free lesson, and "Delete"; "Edit" and "Add a quiz" stay buttons. In a space that every member reads, the menu has no free preview.
3. **The list of a course and the page of a lesson** show the badge "Free preview" to the people who manage its pages. The outline beside a lesson has no room for it.
4. **The settings of a space** with free lessons, when a manager chooses `members` or `public`: "Every member can then open the whole space, so its 3 free previews go." For one: "so its free preview goes."

### 9.7 Empty, slow, error and offline

| State                                                       | The screen                                                                                                                                                                                                                                   |
| ----------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| The switch is slow                                          | It shows the new state at once, and is busy until the answer. A second press waits                                                                                                                                                           |
| The switch does not work                                    | It goes back, with "We could not change the free preview. Try again.", the shared words of a refusal, or the words of the server for a rule                                                                                                  |
| The shortcut does not work                                  | The dialog stays open with the reason, for example "You cannot open this page any more." Nothing changed                                                                                                                                     |
| The mark is taken away while a person reads                 | The lock page, or the community home with "This page is not here any more."                                                                                                                                                                  |
| The mark is taken away before "Done, next:"                 | The mark is refused (403): "This lesson is not free any more.", or "This page is not free any more." For a step that its space opened: "This step is not open for you any more." With "Open the program": its page has the way to get access |
| The next free step was closed in between                    | The page of the program, with the state of now, also when this step was done before                                                                                                                                                          |
| Offline, on "Mark as done", on the switch, on "Done, next:" | The words of 6.6 of the programs design: what did not happen, and "Try again". The text on the page stays                                                                                                                                    |

### 9.8 Keyboard, screen reader, 360 and 1280 px

1. **Focus.** After "Try the first lesson" it is on the title of the lesson. After the switch and an "Undo" it stays on the control. After the dialog it goes to the line "3 of 12 steps are a free preview."
2. **Names.** A free step reads "What a note is for, Lesson, 10 min, Free preview". The switch is a `switch` with the name "Free preview: What a note is for" and its sentence as its description. The label is text: no color, no icon alone.
3. **Live region**: "This lesson is free now.", "3 steps are free now.", "Step 1 is done.", one time each.
4. **The end block** is a region with its title as its name. Its title gets no focus by itself.
5. **360 x 640 px**: the primary button has the full width. With a title of one line and an outcome of 80 characters it is on the first screen, and the way to get access comes right after it. The label wraps under the title of the step and is never cut. The three values at the top of the editor stay on one line. No sideways scroll at 320 px and at 400 % zoom.
6. **1280 px**: the two buttons are on one line. The text keeps its `readable-width`.
7. **Forced colors**: the label has a border, and the switch shows its state without its color.

## 10. The API

Paths are under `/api/v1/communities/{community}`, with cuids. The routes of a space keep their binding and their answers.

| Route                                                            | Ability             | What                                                                                                                                                                                                                        | Slice |
| ---------------------------------------------------------------- | ------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----- |
| `GET /free-previews`                                             | `pages:read`        | The free lessons and pages, paginated: `cuid`, `slug`, `title`, `type`, `space`. `?space=` for one space: an unknown or closed one without a free lesson gives an empty list                                                | P1    |
| `GET /free-previews/{previewPage}`                               | `pages:read`        | One of them (5.1)                                                                                                                                                                                                           | P1    |
| `GET /free-previews/{previewPage}/materials/{material}/download` | `pages:read`        | A file **of this lesson**; any other file is a 404. The access is asked at each download                                                                                                                                    | P1    |
| `PUT /free-previews/{previewPage}/done`                          | `pages:read`        | The own mark on a free lesson. 422 for a page that is not a lesson                                                                                                                                                          | P1    |
| `DELETE /own-marks/{page}`                                       | `pages:read`        | Take the own mark on a lesson or a page back (section 8, point 4): 204 for each cuid, no body. It is not a binding to a page                                                                                                | P1    |
| `PUT`, `DELETE /spaces/{space}/pages/{page}/free-preview`        | `communities:write` | Set the mark, take it away. 200 with the page. A repeat changes nothing                                                                                                                                                     | P1    |
| `PATCH /free-previews`                                           | `communities:write` | `{"pages": [{"cuid": "...", "free_preview": true}]}`, 1 to 100 pages, each one time, also of several spaces: set some marks and take others away. All or none. The answer has the `cuid` and the `page_access` of each page | P2b   |

`PATCH /free-previews` is one route, and not a `POST` with a `DELETE`: one press in the dialog can add and take away, and two requests could store one half of it.

1. **The binding `{previewPage}`** asks `PreviewAccess`. A page without the mark, one of another community, a section heading and an unknown cuid get the same 404. A person who is not a member gets the 404 of the community, a visitor 401. A member with access to the space reads these routes too, with the same fields.
2. **The writes**: 403 without the right, 422 for a rule of section 4, 404 for an unknown page. In the list form, the right is the one to manage the spaces, and a page that the caller cannot read and one that does not exist get the same 422, which names its place: `pages.1`.
3. `communities:write`, and not `pages:write`: a token that writes lessons cannot open one.
4. **`page_access`** is one object with the same fields in `ProgramStepResource` and in `ProgramTargetResource`, for the people who manage the programs, on each lesson and page that they can open: `access` (`members`, `free`, `locked` or `hidden`), `can_set_free_preview`, `space_name`. So the editor knows a step that is not saved yet. `space_name` is there for each kind of target, because the page also names the space of a closed course or event. `can_set_free_preview` is for a lesson and a page only. It is absent on a step that the manager cannot open.
5. **`ProgramStepResource`** gets `free_preview` for each reader: true when the mark alone opens the step for them. It is absent on a closed step, and for a token without `pages:read`. **`PageResource`** gets `free_preview` for the people who manage the pages, and `SpaceResource` gets `free_previews_count` for the people who manage the spaces.
6. The text of `GET .../lock-screen` points at `GET /free-previews?space=`.
7. Each route has its OpenAPI text, its Bruno request, its mirror in `libs/common/src/lib/constants.ts`, its limit of requests and its row in `ApiTokenAbilitiesTest`. `previewPage` goes in the list of `SecretAddressesTest`.

## 11. Personal data

No new kind of data. The marks are the rows that exist, with the same reader (the person only), the same exports and the same end. No count of the people who tried a lesson is kept or shown.

One sentence of the privacy policy changes in P1, because a person can now mark without a start. Section 5, point 19, in `resources/legal-templates/policy.md` and `deploy/knowii.net/legal/policy.md`, with the date: "The programs that you started, and the lessons, pages and steps that you marked as done: while you are a member of the community, or until you take them back."

## 12. The rules that hold, and their tests

| #   | The rule                                                                     | The test                                                                                                                                                                                                                                                                                              |
| --- | ---------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | One place says who reads a free lesson                                       | An architecture test: `free_preview` is in `Page`, `PagePolicy`, `PreviewAccess`, the write actions, `UpdateSpace`, the resources and `ExportCommunity` only                                                                                                                                          |
| 2   | A person without access reads the free lessons and nothing else of the space | A walk over every route with a space or a page in it (as `SpaceRoutesAnswerTheSameTest`), in a space with one free lesson: each answer is the one of the same space without a mark. The routes of the quiz too, also after a mark                                                                     |
| 3   | The preview holds the fields of 5.1 only                                     | The whole answer equals the list, for the page and for the API, with a hidden space and one that shows locked. Words that are unique in each other lesson, section, file and quiz are not in it                                                                                                       |
| 4   | A page without the mark answers as one that does not exist                   | The page and the API: the same status, body and number of queries                                                                                                                                                                                                                                     |
| 5   | Each line of the rule of section 3 is needed                                 | A table of cases with one line false each time (no mark, a section, each other type of space and visibility, a personal community, a person outside), against `PagePolicy` and against the list, with a mark that is stored                                                                           |
| 6   | An outsider and a visitor get nothing new                                    | The page, the API, the program and a file                                                                                                                                                                                                                                                             |
| 7   | To take the mark away closes the lesson at the next request                  | The page, the API and a file. The event has the cuid of the community only (`LiveUpdatePayloadsTest`)                                                                                                                                                                                                 |
| 8   | A free lesson gives its own files only                                       | A file of another lesson, of the section and of the course, asked under the address of a free lesson: 404                                                                                                                                                                                             |
| 9   | Only the people of section 6 set the mark                                    | Each person of the table, on each route that writes. The create and the update of a page ignore the field                                                                                                                                                                                             |
| 10  | A space that leaves `groups` has no mark, and none comes back                | `groups` to `members` to `groups`. A mark and a change of the visibility at the same moment, in both orders: the mark that comes second gets the 422                                                                                                                                                  |
| 11  | The mark changes neither the author nor the date of the lesson               | Set, taken away, cleared by `UpdateSpace`                                                                                                                                                                                                                                                             |
| 12  | A free lesson gives no notification, no channel and no visit                 | "New lesson" after a mark: no row. The channel of the space refuses. No row in the visits                                                                                                                                                                                                             |
| 13  | A program still opens nothing                                                | `ProgramReadersTest` as it is. A step without the mark stays closed                                                                                                                                                                                                                                   |
| 14  | A program is beside a free lesson only when the lesson is the step           | A whole course that is closed, for a person who started and one who tries, with and without the parameter: no program, no line, no pointer, and no other lesson or number in the answer                                                                                                               |
| 15  | Only a person who tries gets the label, the path and the end of 9.3 to 9.5   | An archived program; a person who can start, on two steps of different spaces; the owner; a person who started; each case of rule 11 of the programs design                                                                                                                                           |
| 16  | "Start this program" stays behind the door                                   | A person who tries marks a free step (200), cannot start, use "I know this already" or "I have the result" (403), has no enrolment, pointer or entry in "Your programs". A closed step refuses the mark (403)                                                                                         |
| 17  | What was done counts after the access                                        | A mark, then the group, then a start: the count and the check are there                                                                                                                                                                                                                               |
| 18  | A person always takes their own mark back                                    | Mark, take `free_preview` away, take the mark back: on the route, and on the step. The route gives the same 204 for a mark, no mark, a closed lesson and an unknown cuid, and never touches the row of another person. A cuid of another community, and an unknown one: 204, and the mark there stays |
| 19  | The lock page names the free lessons and no other, also after a change       | The whole props, with two free lessons of five. In the front-end: the list follows the live event and a new connection                                                                                                                                                                                |
| 20  | The tab forgets a free lesson that is closed                                 | `history-spaces.spec.ts`: two free lessons, both marks taken away, then "Back" asks the server                                                                                                                                                                                                        |
| 21  | The limits hold                                                              | The 21st mark, also with two requests at the same moment. A request of several counts what it leaves                                                                                                                                                                                                  |
| 22  | No text says that the access opens the steps                                 | A spec of the words of 9.3 to 9.5: the block has the total of the page and no other number                                                                                                                                                                                                            |
| 23  | A program with free steps costs the queries of a program without them        | The count of 6.8 of the programs design                                                                                                                                                                                                                                                               |
| 24  | "Without access" follows the rule of the server                              | `page_access` says open on exactly the steps that a real member in no group can open: each kind of step, each visibility of a space, marks and doors. The view draws what `page_access` says                                                                                                          |

The release test has the keys and the manual points: [release-test.md](release-test.md), "The free preview" and "Join from a link".

## 13. "Join" from a link to a program (#1883)

### 13.1 Facts

1. `programs.show` is in the group of the signed-in pages with a verified address (`routes/web.php`). A visitor goes to the sign-in page before anything of the community is read, and the address waits in the session.
2. `ProgramController` checks the community first. A person who is not a member gets the page without access (`Communities/NoAccess`, 403) before the program is read. The page has the public shape of the community only when the community has a public page.
3. "Join" is `POST /communities/{community}/membership`, with `from`. `Landing::afterJoin` answers with the page to open, `metadata.landing`.
4. `Landing::ROUTES` lists the pages that a sign-up, a check of the address and a sign-in link can come back to. `LandingTest` compares it with the group `auth.optional`.

### 13.2 The path, person by person

The community is a shared one and it is open, unless the row says something else.

| The person                                                  | Opens the link                                                                                                                                 | Then                                                                                                                             |
| ----------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| Visitor with an account                                     | The sign-in page, with "Sign in, or create an account, to open this program." and the link "Need an account?". Never the name of the community | After the sign-in: the page of 13.3. With the second factor, or a sign-in link in the same browser, the same                     |
| Visitor without an account                                  | The same page, then the sign-up                                                                                                                | The link of the mail makes the account with a verified address and opens the page of 13.3, also in another browser               |
| Visitor who signs in with the provider of the instance      | The same page                                                                                                                                  | The page of 13.3: the provider comes back to the waiting address                                                                 |
| Signed in, address not verified                             | The page that asks to verify the address                                                                                                       | The link of the mail opens the page of 13.3                                                                                      |
| Signed in, not a member, also after they left by themselves | The page of 13.3, with "Join Writers Club"                                                                                                     | After the press: the page of the program, with "You joined Writers Club"                                                         |
| Member (a draft or an unknown program: the missing page)    | The program, as today                                                                                                                          | -                                                                                                                                |
| Removed by a manager                                        | The page of 13.3, the same as for everybody                                                                                                    | After the press: "You cannot join this community by yourself. Ask the team for an invitation." at the button. No member is added |
| Not a member, community by invitation or personal           | The page without access of today, also when an invitation waits for them                                                                       | -                                                                                                                                |
| Unknown community                                           | The missing page of today                                                                                                                      | -                                                                                                                                |
| The community stops being open before the press             | The page of 13.3                                                                                                                               | "This community is by invitation only. Ask the team for an invitation.", then the page without access at the next load           |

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
3. "Join" is the button of today, with its states: busy, refused with the message at the button, offline with "Could not reach the server. Check your connection, then try again." When the join worked and its answer got lost, the next press goes on as after the join.
4. The focus is on the title at the load, and after the join on the title of the program. At 360 px the button has the full width and is on the first screen.
5. Nobody joins without a press, also after a sign-up.
6. The path at the top names the community without a link. "We did not find the program of this link." stays on the screen until the person closes it.

A community with a public page gets the same page for this address, in the place of the general one.

### 13.4 The code and the API

1. `NoAccessException` gets the kind `program`, and builds the shape of 13.3, point 2, from an empty list, only when `join_policy` is `open` and the community is shared. For each other community the kind is `community`, the page without access of today. Since 2026-12-30 (#1910), the other addresses of a community that is public and open have a door with the same four fields (the kind `open`, [ADR 0044](../../adr/0044-public-spaces-for-visitors.md), "Who can join", point 7). A community without a free place in its plan adds a fifth field for a person who could join, `is_full`, to both doors, and the sentence about it stands in the place of "Join".
2. `Landing` gets a second list beside `ROUTES`: `JOIN_ROUTES`, with `programs.show`. The link of a sign-up and of an address check keeps such an address, and the target is the address itself when the person is a member or the community is open and shared, else the home rule of today. A sign-in link in another browser keeps it for a member only, as each landing. `LandingTest` goes on comparing `ROUTES` with the group `auth.optional`.
3. `Landing::afterJoin` accepts a `from` of `JOIN_ROUTES`: the program when the new member passes `ProgramPolicy::view`, else the landing space, else the home.
4. The sign-in page and the sign-up page show the line "Sign in, or create an account, to open this program." when the waiting address has the form of `programs.show`. It is the same line for every community and every program, also for one that does not exist.
5. After the join, `JoinCommunity.tsx` decides the message: when the page has the kind `program` and `metadata.landing` is another address than the open one, it adds "We did not find the program of this link."
6. Only `programs.show` has these words. The catalog, the editor and "Continue" keep the page without access for a person outside: the door of point 1 in a community that is public and open.
7. **The API does not change its answers before the join**: `GET /programs/{program}` is the same 404 for each program for a person who is not a member, and the membership is read before the program. `POST .../membership` with `from` returns the program as `metadata.landing`, and the text of `from` names the address of a program too.

### 13.5 The tests

| #   | The rule                                                                                 | The test                                                                                       |
| --- | ---------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------- |
| 1   | A published, a draft, an archived and an unknown program answer the same before the join | `NoAccessPageTest`, the page and the API: status, props without the address, number of queries |
| 2   | Only an open shared community gives its name                                             | By invitation, personal and unknown: the answers of today                                      |
| 3   | The page has four fields of the community, and `is_full` or `joins_paused_until` (#1910) | The whole props equal the list                                                                 |
| 4   | A visitor gets no name of a community                                                    | The sign-in page for an open, a closed and an unknown community: the same                      |
| 5   | The person comes back to the program                                                     | `LandingTest` and `LandingAfterJoinTest`: the rows of 13.2, one by one                         |
| 6   | A removed person does not join                                                           | `CommunityJoinTest`: the page is the same, the press gives the 422, no row                     |
| 7   | Nothing joins by itself                                                                  | A sign-up from the link: no membership before the press                                        |
| 8   | The other addresses of a program answer as the other pages of the community              | The catalog, the editor and "Continue", for a person outside an open community                 |
| 9   | The provider of the instance comes back to the program                                   | The sign-in with the provider, from the link                                                   |

The amended text of "Who can join", point 7, is in [ADR 0044](../../adr/0044-public-spaces-for-visitors.md).

## 14. The slices

**S** and **M** have the sizes of section 12 of the programs design. Each slice has its OpenAPI texts, its Bruno requests, its rows in `documentation/architecture/roles-and-permissions.md` and `backend.md`, its stories, and the state line of this design.

| Slice                                         | Size | After     | Can it ship alone                                                                          |
| --------------------------------------------- | ---- | --------- | ------------------------------------------------------------------------------------------ |
| **J**, "Join" from a link (#1883)             | S    | -         | Yes. It goes well with S7                                                                  |
| **S7**, the check, the door, its link (#1867) | M    | S5        | Built, with the points below                                                               |
| **P1**, a free lesson                         | M    | S5        | Built: the menu of a lesson sets the mark, and a course has free lessons without a program |
| **P2a**, the member who tries                 | M    | S7 and P1 | Built                                                                                      |
| **P2b**, the tools of the creator             | M    | P2a       | Built                                                                                      |

**What S7 builds for the preview**, and no more:

1. The way to get access as one object of the program (`link`, `locked_space` or `team`), which P2a uses at the end of a free lesson.
2. The page of 9.3 with the two buttons, for a person who tries and the steps that the rule of their space opens. So "Try the first lesson" exists before the mark does. No label, no path beside the step.
3. `ProgramContext::tries` and `isOpenFor(group, step)`, each as one method.

**P1** is a full M. It can be two pull requests: the server, then the screens.

- Server: the migration, `PagePolicy`, `PreviewAccess`, `SetFreePreview`, `UpdateSpace`, `PageController`, `LockedSpaceException`, `ProgramPaths` (asks `PagePolicy::view` for a page, so a free lesson is an open step), `ProgramContext` (5.3), `ExportUser`, `ExportCommunity`, the routes of P1, the two legal texts.
- Screens: `SpacePages/Preview.tsx`, `CourseMaterials`, `Spaces/Locked.tsx`, `CommunityShell`, `history-spaces.ts`, the menu and the badge of a lesson, the form of a space. For a person who started, the preview has the bar and `StepEnd` of S6.
- Tests: rules 1 to 14 and 18 to 21, and 23. On the step, rule 18 is for P2a.

**P2a**: `ProgramContext` (the program for a person who tries), `MarkProgramSteps`, `ProgramStepResource` (`free_preview`), and the parts that ask for a start today: `use-program-beside.ts`, `program-steps.ts` (`stepHref`), `ProgramSteps.tsx`, `use-program-progress.ts`, `mark-refusal.ts`, `ProgramAction.tsx`, `WayIn.tsx`, `StepEnd.tsx`. `LessonEnd` is the end of a lesson of a whole course and does not change. Tests: rules 14 to 18 and 22.

**P2b**: `ProgramPageAccess` (`page_access` in the resources of a step, a target and a lesson of a target course), the switch, the line, the dialog and its route, "Without access", the lines of the check. Tests: rules 9, 11 and 21 for the route of several, and rule 24.

**J**: `NoAccessException`, `KnowiiNoAccessKind`, `community.schema.ts`, `ProgramController`, `Landing`, `MemberApiController` (the text of `from`), `NoAccess.tsx`, `no-access-texts.ts`, `JoinCommunity.tsx`, `Login.tsx`, `Register.tsx`. Tests: 13.5.

## 15. Later, and where each attaches

1. **People outside the community and visitors**, directly after P2a and P2b: a person who gets a link from a creator could then try before they have an account. `PagePolicy::preview` takes a null user, for a community with a public page (`PublicCommunity::exists`), behind a second choice on the lesson: "every member" and "anyone on the internet" are two decisions. With #1811 and section 13, point 2, of the programs design.
2. **"Join" from a link to a free lesson**: `pages.show` in `JOIN_ROUTES`, with the same answer for each page of a closed space before the join.
3. **The quiz in the preview**: one route under `/free-previews/{previewPage}`, whose answer has no counts of the course.
4. **An event, a resource or a course as a preview**: a mark on each, with a rule in its own policy.
5. **Search** (#123): the index asks `PagePolicy::view` for a page.
6. **Comments on lessons** (#1440): built (2026-12-28, [ADR 0097](../../adr/0097-comments-on-lessons-open-after-the-quiz-and-have-two-switches.md)). They ask `SpacePolicy::view`, so a person who tries reads none, and the page does not name them.
7. **"Ask for access"** (#838): one more value of the way to get access.
8. **How many people tried**: with the rounded counts of the programs design (section 13, point 3), or never.
9. **The catalog says "3 free lessons"** on the card of a program: one more count in `ProgramCounts`.
10. **A list of the own marks**, with "Take it back", beside "Your programs" (S8): the control for a mark in a course that is closed again and in no program, or in a program that is archived or a draft again.

## 16. Choices

The owner can overrule each one. The first five differ from the proposals of #1881.

1. **The preview has no quiz, not even its questions** (proposal: no quiz result until the start). The review of an attempt gives the right answers and the counts of the course (fact 7), and a quiz without a result gives nothing back.
2. **The files of the lesson only**, not those of its section or of the course (proposal: "its text, files and video"). The files of a course often are the course.
3. **The right is the one that sets who reads the space**, not the one that edits its lessons (proposal: "can manage the space of the lesson"). Section 6.
4. **The mark exists only in a space for access groups, and goes when the space opens.** Elsewhere it says nothing, and a mark that sleeps would open a lesson later without a decision.
5. **The check has no line for a preview step that people cannot open** (point 4 of the issue asks for it): the rule makes this state impossible. Three other lines take its place (9.2).
6. The right to read is on the lesson, with a policy, a page and routes of its own (3, 5.1). The other ways, and why not, are in ADR 0086.
7. The mark acts at once, outside "Save" (9.1). Refused: store it with the program, where a draft would hold a promise about a lesson of another place.
8. The name of the space shows, and the setting says so (5.1). Refused: a second address without the space.
9. The person who tries is one state of the whole program (2). Refused: a state for each lesson, because the path would come and go from step to step.
10. A person who tries gets the path beside the lesson, which changes rule 11 of the programs design, and can mark, but cannot start (8). A start without access would make "Continue" and "Your programs" show a path that stops.
11. The end of the preview promises nothing (9.5). Refused: "9 more steps, about 5 h" and the list of the results. The page of the program is one press away, and has the outcome.
12. The block comes where the path stops, also when a later step is free (9.5): a step after a gap often supposes what is in the gap. Before it, the way to get access is a quiet link on each lesson.
13. The label is on each open lesson and page for a person who tries, whether the mark or the space opens it (9.3). The editor keeps the two apart, because there the difference matters.
14. The menu of a lesson asks first, and the switch does not (9.6): the switch shows its sentence before the press, and a menu cannot.
15. The route that takes a mark back answers the same for each cuid (8). Refused: a 404 without a mark.
16. At most 20 free previews in a space (4): more than a preview needs, and the lock page stays short.
17. No notification when a lesson becomes free (7): a person says it better.
18. "Join" from a link is for the address of a program only (13). The home, the catalog and the spaces answer as today: the decision of the owner is about the links to programs.
19. The page of the join has no description of the community (13.3): without a public page, the managers wrote it for the members.
