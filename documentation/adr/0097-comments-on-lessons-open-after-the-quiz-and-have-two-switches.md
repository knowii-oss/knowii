# 0097. Comments on lessons open after the quiz, and have two switches

- Status: Accepted. Built: the comments, the switches and the message to the author. The list of the questions that wait for an answer comes with the second part of #1440
- Date: 2026-12-28
- Issue: #1440
- Amends: [0014](0014-explicit-foreign-keys-instead-of-polymorphic-relations.md) (one more kind of item for `comments`), [0042](0042-notifications.md) (the kind `lesson_comment`, the reasons `wrote_lesson` and `manages_lessons`, and one more question before a line is shown)

## Context

A member who does not understand a lesson asks the question in another place, or does not ask it. The next member has the same question, and does not see the answer.

Posts, resources and events have comments already: one level of replies, reactions, mentions, markers, live updates, reports, exports. A lesson and a page need the same thing, and not a second system.

Three things make a lesson different:

1. A lesson can have a quiz ([ADR 0038](0038-lesson-quizzes.md)). The answers of a quiz stay on the server until the member answers it, and a comment can hold them.
2. A lesson can be a free preview ([ADR 0086](0086-a-page-can-be-a-free-preview-by-its-own-reading-rule.md)). A person who tries it cannot read the space.
3. A course has an author who teaches, and a page of rules or a guide often has no place for a discussion.

## Decision

### One table and one contract

1. `comments.page_id` is the fourth column of `comments_one_item_check`. A section heading has no comments.
2. What holds comments implements `App\Contracts\Comments\HoldsComments`: its column, its key in the live updates, its title and its page. The actions, the pages of comments, the exports, the emails and the storage page read it from there. The rules of one kind are in one place, `CommentRefusals`, and in its policy.

### Who reads and writes

3. The readers of the space read the comments (`PagePolicy::viewComments`), visitors of a public space too. Each member who reads them can write (`PagePolicy::comment`). A free preview opens the lesson only: a person who tries it gets no comment, no count and no word about them.
4. **A quiz that gives a grade keeps the comments of its lesson until the first attempt.** Before it, a member reads one number, the count, and gets a button to the quiz. A person who is not a member, in a public course, reads nothing, not even the number: they cannot take the quiz. A pass is not asked: the review of an attempt shows the right answers. A quiz with a pass mark of 0 is a self-check and keeps nothing.
5. The people who manage the pages (`SpacePolicy::managePages`) read the comments without an attempt: they answer the questions.
6. The rule of point 4 is asked again at each read, because new questions delete the results of the members. It holds in each place that shows words of a comment: the page, the API, the addresses of images and reactions, the notifications, the emails, the reports and their exports. `LessonCommentAccess` is the one rule, for one person and one lesson and for many in a fixed number of queries. A new place that shows the words of a comment asks it too, and gets a line in `LessonCommentQuizTest`.

### Two switches

7. `spaces.comments_enabled` is for a course or a pages space, for the people who manage the spaces. `pages.comments_closed` is for one lesson, for the people who manage the pages. The comments are on when the space is on and the lesson is not closed. The other types of spaces refuse the field.
8. A course starts with its comments on, and a pages space with its comments off, the ones that existed before too.
9. Off means that nobody adds a comment, a reply or a reaction. The comments that are there stay readable, their authors change and delete them, and the team can delete them. Without a comment, a member sees nothing, and the team sees one line with the switch.
10. The switch of a lesson is no change of the lesson: its date and its author stay.

### Who is told

11. A first comment tells the author of the lesson (`lesson_comment`, level 1, with the emails about replies and mentions), while they manage the pages of the space. If not, it tells the owner of the community. One open line for each lesson.
12. Nobody else of the team is told. The level of a space has no "Everything" for a course and a pages space ([ADR 0042](0042-notifications.md), "Slice 2"), so it cannot be the switch for them. The list of the second part is for the team.
13. A reply tells the author of the first comment, and a mention tells the member, as on a post. Nobody gets a line, a count or an email about a comment that point 4 keeps from them. A line that a person cannot read any more goes away, also after a change of the questions of the quiz.

## Consequences

1. The question and its answer stay in the lesson, for the next member.
2. A new kind of item that holds comments is one column, one contract and one policy.
3. When a manager changes the questions of a quiz, the members lose the comments of its lesson until they answer again, and the lines about them. This is accepted.
4. A person who asks for help with a quiz cannot do it under the lesson before an attempt. They can write in another space or to the author.
5. The people who follow a thread of a lesson are not told about the replies of other people: the follow and the mute of a thread are a separate issue, for lessons, events and resources together.

## Alternatives considered

1. A discussion space beside each course: the question is far from the lesson, and the quiz cannot keep it.
2. Hide the comments that name an answer: no rule finds them all.
3. Before the quiz, a person writes and reads only their own thread: a second kind of list, and the text of a question can hold an answer for the people who get a message.
4. Open the comments after a pass only: the person who failed is the one who needs help.
5. One switch per program: a lesson is in several programs and has one page.
6. "Off" hides the comments: one press would take the words of the members away. The team deletes what must go.
