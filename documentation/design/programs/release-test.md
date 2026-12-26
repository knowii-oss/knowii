# Programs: the release test

The release test of the [programs design](design.md), section 6.7. It belongs to each screen slice: a slice is done when the automated part is green, the keyboard script works without a pointer, and a person did the manual part. This file covers slice S2, the catalog and the page of a program (#1862), and slice S3, the editor (#1863, [ADR 0085](../../adr/0085-a-program-points-at-its-steps-and-opens-nothing.md)).

Pass: no automated violation, and every step of the keyboard script works without a pointer.

## 1. Automated: axe in the Vitest specs, and the answers of the server

`npm run test:all` runs them. Each spec runs `axe-core` on the rendered screen and expects no violation. The rule `color-contrast` is off in the specs, by name: jsdom computes no colors, so the contrast is checked in the browser.

| Screen                | Spec                                                                              | States that the check covers                                                                                                      |
| --------------------- | --------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------- |
| The catalog           | `apps/knowii/src/Pages/Programs/Index.spec.tsx`                                   | Two programs, one without an emoji and without a time; empty for a member; published programs with the open fold of the drafts    |
| The page of a program | `apps/knowii/src/Pages/Programs/Show.spec.tsx`                                    | Every step open; an open step, a closed one, a closed one with a way in and a web address together, with the open fold "Optional" |
| The list of steps     | `apps/knowii/src/Components/ui/StepList.stories.tsx` (through `stories.spec.tsx`) | The stories of the component                                                                                                      |

| The editor | `apps/knowii/src/Pages/Programs/Edit.spec.tsx`, `Components/Programs/ProgramEditor.spec.tsx` | A new program; a draft with an open step; a closed step and one that lost its page; the lines that are missing; the conflict, also with the state and "Yours"; a refused page; the question about changes that were not saved |
| The picker | `apps/knowii/src/Components/Programs/StepPicker.spec.tsx` | Results of a search with choices; an open course with a part of a section chosen |

`CommunityShell.spec.tsx` holds the entry "Programs", its place, its mark and the live updates. `program-words.spec.ts` holds the facts and the rounded times. Pest checks what the server answers: `tests/Feature/ProgramPagesTest.php` holds each person of section 5.3 of the design, what a closed step gives, and the number of the queries; `tests/Feature/ProgramCountsTest.php` holds that a card and the page have the same numbers. For the editor, `path-editor.spec.ts` holds the moves, the undo, what a save sends and what a conflict says, `tests/Feature/ProgramSaveTest.php` the save of the words with the path, and `tests/Feature/ProgramTargetsTest.php` what the picker finds for each person.

## 2. The keyboard script

Do it with the keyboard only, in a desktop browser, signed in as a member of a shared community. The community has a published program with these steps: a page, a lesson, a web address, a lesson of a space that shows locked, a lesson of a space that does not show at all, and an optional page. It also has a second published program and a draft. After each step, the focus must be visible.

| Step | Keys                                                                                                                                    | What must happen                                                                                                                                                                                     |
| ---- | --------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1    | Open the home of the community. Tab to "Programs", Enter                                                                                | "Programs" is between "Messages" and "Members". The catalog opens, "Programs" is marked in the navigation, and the draft is not there                                                                |
| 2    | Tab through the cards                                                                                                                   | One stop per card, on its title                                                                                                                                                                      |
| 3    | On the first program, Enter                                                                                                             | Its page opens: the title, "At the end:", the facts, "2 steps are not open for you yet", "Open the first step". "Programs" is still marked                                                           |
| 4    | Tab from the title to the end of the steps                                                                                              | "Open the first step", then one stop for each open step, "How to get access" on the closed step of the locked space, whose row names the space, and "Optional (1)". No stop on the other closed step |
| 5    | On "Optional (1)", Enter. Then Tab                                                                                                      | The fold opens and keeps the focus. The next stop is the optional step                                                                                                                               |
| 6    | On "Open the first step", Enter. Then go back with the keys of the browser. With a pointer, press the time at the end of a step         | The first page opens. The way back shows the program again. A press on the time opens the step: the whole row is the target                                                                          |
| 7    | On the web address, Enter                                                                                                               | It opens in a new tab                                                                                                                                                                                |
| 8    | On "How to get access", Enter                                                                                                           | The lock screen of the space opens                                                                                                                                                                   |
| 9    | Go back. Cut the network, then press Enter on a step                                                                                    | The page stays. "Could not reach the server" shows                                                                                                                                                   |
| 10   | With the network again, open the fold and scroll down. In another browser, as an admin, change the title of the program through the API | The title changes without a reload. The fold and the scroll stay                                                                                                                                     |

Signed in as an admin: the catalog has the fold "Drafts (1)", and the page of the draft says "Draft" and "Only the team sees it." above its title.

A program whose required steps are all closed has one button: "How to get access" when a space of its steps shows locked, else "Ask the team".

### The editor

Signed in as an admin of the same community. It has a course of 40 lessons and more than three pages. Never use the pointer.

| Step | Keys                                                                                                                            | What must happen                                                                                                                                                  |
| ---- | ------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1    | In the catalog, Enter on "New program"                                                                                          | The editor opens with the focus in "Title"                                                                                                                        |
| 2    | Type a title, Tab to the outcome, type it. Go to "Add steps", Enter                                                             | The picker opens with the focus in its field, the courses and the last pages under it                                                                             |
| 3    | Arrow down to a page, Space, and two more. Enter                                                                                | "Add 3 steps". The picker closes, the three steps are there, the focus is on "Add steps"                                                                          |
| 4    | Go to "Publish", Enter                                                                                                          | "Published". The address is the one of the program                                                                                                                |
| 5    | In a second new program: the title, the outcome, "Add steps". Arrow down to the course, Enter, Space on "All 40 lessons", Enter | 40 steps in the order of the course                                                                                                                               |
| 6    | Open the last step with Enter. In "Place", choose "After:" the second one                                                       | The focus stays with the step, and "Now step 3 of 40" is said                                                                                                     |
| 7    | "Remove" on a step, then Ctrl+Z                                                                                                 | It goes without a question, and comes back to its place                                                                                                           |
| 8    | Change the title, then press a link of the navigation                                                                           | The page asks before it loses the work                                                                                                                            |
| 9    | Cut the network, then save                                                                                                      | "Not saved: no connection. Your changes are still here." With the network, a second save works                                                                    |
| 10   | Open the program in two browsers as two managers. One changes the outcome and saves. The other changes the title and saves      | The dialog says what the first one changed, with the old words. "Save mine too" keeps both                                                                        |
| 11   | The same, but both change the outcome                                                                                           | The focus is on "Go on editing". "Replace with mine" keeps the second one                                                                                         |
| 12   | The same again, but the first one publishes the program in between                                                              | With a live connection, the badge and the button of the second one change at once. "This program was published in another place." is the first line of the dialog |
| 13   | Change the title, press "Back" of the browser, then open the editor again                                                       | "You have changes that are not saved." "Take them back" brings the title back. Another account in the same tab gets no question                                   |
| 14   | In the picker, paste the address of a page of this community, then "Node.js"                                                    | The page is a result, not a link. "Node.js" is searched, and "Add the web address Node.js" stands above the results                                               |

## 3. What a person still does

A script cannot do these. Do them before the release of a slice, and write the result in the pull request.

1. NVDA with a desktop browser: the page is read as "article" with the title of the program, then the outcome, the facts and the action. The steps are a list with the number of its rows. An open step is a link with its title, then its type and its time. A web address says its host and "opens in a new tab". A closed step is text, with "not open for you yet", and "How to get access" says which space. No chevron and no arrow is read. "Optional (1)" says that it is closed or open.
2. VoiceOver on a phone (Safari): a swipe goes through the page in its order. Each row of a step can be pressed on its whole width.
3. 360 px and 1920 px, and 400 % zoom at a width of 1280 px: no sideways scroll, and nothing stays over the text. The catalog has one column at 360 px. A long title and a long word wrap. At 360 px each link of a step, "Open the first step", "How to get access" and the folds are 44 px high. A title in Arabic or in Persian stays beside its number, its lock or its emoji.
4. Both themes: the text of the facts, of a closed step and of the badge "Draft" keep their contrast.
5. Forced colors (a light and a dark contrast theme of Windows): the box of the steps and its lines, the circle of a number, the lock, the border of the action and of the badge, and the focus ring are visible.
6. The editor with a screen reader: a move says the new place, a removal says that it can come back, and the picker says how many are chosen.
7. The editor on a phone with its keyboard open, and in a window under 600 px high: the bar with the buttons covers no field.
8. The editor at 320 px, 1920 px and 400 % zoom, and in both contrast themes: the numbers, the locks, the dash of a checkbox and the focus are visible.
9. A person who runs a community and does not know the screen makes a first program, with a clock: under five minutes.
