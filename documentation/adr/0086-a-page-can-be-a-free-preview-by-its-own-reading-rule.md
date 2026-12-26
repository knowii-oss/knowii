# 0086. A page can be a free preview, by its own reading rule

- Status: Accepted. The server of a free lesson is built (points 1 to 11, but not the person who tries a program without a start); point 12 comes with the screens
- Date: 2026-12-26
- Issue: #1881
- Design: [Free preview of a program](../design/programs/free-preview.md)
- Amends: [0034](0034-course-progress-per-member.md) (point 4: a member also marks a free lesson, and always takes their own mark back), [0037](0037-course-materials.md) (point 2: the files of a free lesson), [0044](0044-public-spaces-for-visitors.md) (point 5: the reading rule of a page), [0082](0082-a-space-for-access-groups-can-show-locked.md) (the lock page names the free lessons) and [0085](0085-a-program-points-at-its-steps-and-opens-nothing.md) (point 6: the rule that a program asks for a page; point 11: a mark without a start). Each amended record has its text of now; the part of a person who tries comes with its slice

## Context

The creator of a program wants to offer some lessons to the members who have no access, so that they can try before they ask or buy.

Until now, a page has no reading rule of its own: who reads the space reads each page of it (`SpacePolicy::view`). This one question is asked everywhere: the pages, the API, the navigation, the notifications, the channels, the exports. [ADR 0085](0085-a-program-points-at-its-steps-and-opens-nothing.md) says that a program opens nothing.

Three places could hold the right to read a free lesson: the program, the space, or the page.

## Decision

### The rule

1. "Free preview" is a property of the page: `pages.free_preview`, false by default, never on a section heading (a check of the database). A program points at a free page and does not open it: ADR 0085 stays.
2. `PagePolicy` is the one place of the rule. `view` passes for a person who reads the space, or by `preview`. `preview` is an allow list, and passes when all of this is true: the page has the mark, it is a page or a lesson, its space is a pages space or a course with the visibility `groups`, the community is a shared one, and the person is a member of it.
3. `SpacePolicy::view`, `SpaceReaders` and the binding of `{space}` do not change. A free page never makes its space readable. A place that asks about the space stays closed for the reader of a free page.
4. The mark is for a page of a `groups` space only. When the space gets another visibility, the same write takes the marks away, as it does for `show_locked` ([ADR 0082](0082-a-space-for-access-groups-can-show-locked.md)). A space has at most 20 of them. The mark changes neither the author nor the date of the page.
5. The people who manage the spaces and read this one set the mark (`PagePolicy::manageFreePreview`). It is the right that sets the visibility. On the API it needs `communities:write`.

### What a reader of a free page gets

6. A page of the interface and routes of the API of their own (`/communities/{community}/free-previews`), built from an empty list of fields: the title, the text, the video, the author, the dates, the files of this page, whether it has a quiz, the own mark, and the name of the space. Never the outline, the position, the other pages, the counts of the course, the questions of the quiz or the files of the section and of the course.
7. A page without the mark answers as a page that does not exist, for each reader without access.
8. A member marks a free lesson as done in the same rows as every other lesson, so it counts when they get access. To start a program stays behind its door. A member can always take their own mark back, also when the page is closed for them now: the answer is the same for each identifier and holds nothing.
9. The lock page of a space names its free lessons, and no other. These are the only titles of items that a lock page shows.
10. A change of the mark sends `community.space_tree.changed` with the cuid of the community only. It sends no notification.
11. A program is beside a free page only when the page itself is the step. A free lesson does not open the step of its whole course.
12. The browser tab that showed a free page forgets its history when the free pages of the community change, as it does when a space closes.

## Consequences

1. A lesson that is free is free in its course, in each program and in the API, and one press closes it everywhere.
2. Code that gives a page to a person now has to choose: `SpacePolicy::view` for the space and all in it, `PagePolicy::view` for one page (`PreviewAccess` holds its queries). The default for new code is the space, which is the closed answer. An architecture test lists the files that name `free_preview`.
3. The lesson page has two components with shared parts. A new part of a lesson does not show in the preview until somebody adds it on purpose.
4. The name of a hidden space shows to the members when one of its lessons is free. The setting says it before the press.
5. A change that lets a page move to another space, or that gives a page a draft state, must add its line to `PagePolicy::preview`.
6. Visitors and people outside the community can come later in the same method, as a second choice on the page.

## Alternatives considered

1. The program holds the right (a mark on the step). Each reader of a page would have to ask about programs, a lesson in two programs would have two answers, and the rule "a program opens nothing" would end.
2. `SpacePolicy::view` passes for a space with a free page. Every place that asks about the space would then have to know the page.
3. A copy of the lesson in a space for members. It needs no code, but the two texts grow apart, and what the person did in the copy does not count in the course.
4. The mark also in the other spaces. It would say nothing there, and it would open a lesson later, when the visibility changes, without a new decision.
5. The page and the routes of today with some fields taken out. What is added later would be open until somebody thinks of it.
