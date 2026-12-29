# Search of a community, first slice (2026-12-29)

Status: Draft (2026-12-29); not approved. Tracking issue: #123. Decision record: a draft in section 14, without a number.

A member types a few words and finds what they can open with them: posts, comments, lessons, pages and members. One page, one field.

Decided by the owner on 2026-12-19, and respected here: the first version is one page over posts, comments, pages, lessons and members, with the full-text search of PostgreSQL and the access rules. The quick dialog, the filters and the search of the chat come later.

Every text between quotes is a word of the screen. The questions for the owner are in section 13.

## 1. Facts about `main` at `ed87e3fa`

1. `SpacePolicy::view` is the one reading rule of a space. `ReadableSpaces::among` asks it for a set of spaces with a fixed number of queries.
2. `PagePolicy::view` is the rule of the space, or the free preview ([ADR 0086](../../adr/0086-a-page-can-be-a-free-preview-by-its-own-reading-rule.md)). `PreviewAccess::readableBy` gives the free pages of a person.
3. A comment belongs to a post, a lesson or a page, an event or a resource. Its rule is the one of that item. Under a lesson with a graded quiz it is `PagePolicy::viewComments` ([ADR 0097](../../adr/0097-comments-on-lessons-open-after-the-quiz-and-have-two-switches.md)): a member reads the comments after one attempt. `LessonCommentAccess` answers for a set.
4. A draft event is for its host, the owner and the admins (`EventPolicy::view`).
5. A deleted post or comment that has answers stays as a marker, without words and without an author (`LeaveMarkers`, [ADR 0050](../../adr/0050-a-delete-keeps-the-replies-of-other-people.md)). Every other delete removes the row.
6. A block changes direct messages, group conversations and notifications. It changes no feed, no comment and no member list ([ADR 0056](../../adr/0056-the-member-directory-every-member-reads-the-member-list.md)).
7. A member can hide from the member list ([ADR 0063](../../adr/0063-a-member-chooses-to-be-in-the-member-list-of-their-communities.md)). Their posts and comments keep their name. `CommunityMemberQuery` is the one query of every member list, and its search looks at the start of a username and of each word of a name. An accent counts there today.
8. An item never moves to another space or community.
9. PostgreSQL is the only database ([ADR 0008](../../adr/0008-postgresql-only.md)), and no extension of it is in use.

## 2. The rule: what an answer can say

**A search answers as if everything that the reader cannot open did not exist.** This is true for a result, a number, an extract, the order and "No result".

It holds by the way the question is asked, in two steps:

1. **The reach.** Before the search, the policies say what this person reads in this community now: the open spaces, the free pages, and the lessons and draft events whose comments are closed to them. `App\Support\Search\SearchReach` is the one place. It holds no rule of its own: it asks the classes of the table below.
2. **The query** reads only rows inside the reach, in the same statement that compares the words. Numbers and extracts are made from the rows that come out, never before.

| Kind                  | Rule of its page           | What `SearchReach` asks                                                                          |
| --------------------- | -------------------------- | ------------------------------------------------------------------------------------------------ |
| Post                  | `PostPolicy::view`         | `ReadableSpaces::among`                                                                          |
| Lesson, page          | `PagePolicy::view`         | `ReadableSpaces::among`, and `PreviewAccess::readableBy`                                         |
| Comment on a post     | `PostPolicy::view`         | `ReadableSpaces::among`                                                                          |
| Comment on a lesson   | `PagePolicy::viewComments` | `ReadableSpaces::among`, without `LessonCommentAccess::closedAmong`. A free preview adds nothing |
| Comment on an event   | `EventPolicy::view`        | `ReadableSpaces::among`, without the drafts that `EventPolicy::view` refuses                     |
| Comment on a resource | The rule of its space      | `ReadableSpaces::among`                                                                          |
| Member                | The member list            | `CommunityMemberQuery::for`, with the reader                                                     |

What follows from the rule:

1. No answer says that something is closed: no "3 more in a locked space", no name of a locked space, no "Ask for access". A locked space stays in the navigation, where it is today.
2. No "Did you mean". A proposal would come from the words of everybody.
3. The order uses the words and the date of the result itself, never how rare a word is in the community.
4. "No result" has the same words for each reader. "Ask in General" names a space where this reader can write.
5. The index holds no access. A change of an access is right at the next question, with nothing to repair.

### 2.1 Reader by reader

"-" is no result, no number and no extract.

| Reader                                         | Posts, pages and lessons                    | Comments                             | Members                              |
| ---------------------------------------------- | ------------------------------------------- | ------------------------------------ | ------------------------------------ |
| Visitor, not signed in                         | The sign-in page, then back to the question | The same                             | The same                             |
| Signed in, not a member                        | The answer of every page of this community  | The same                             | The same                             |
| Member                                         | The spaces for all members                  | The same spaces                      | Without the hidden members           |
| Member in an access group                      | And the spaces of the group                 | And those of the group               | The same                             |
| Member without the group of a space            | Its free previews only                      | -                                    | The same                             |
| Member who did not answer the quiz of a lesson | The lesson                                  | - for this lesson, until one attempt | The same                             |
| Moderator without the group of a space         | As a member without the group               | As a member without the group        | By their right to see hidden members |
| Owner, admin                                   | Everything                                  | Everything                           | Everybody                            |
| Hidden member                                  | As a member                                 | As a member                          | They find themself                   |
| The person of a personal community             | Everything                                  | Everything                           | Themself                             |

### 2.2 When something changes

| Change                                                 | What the next question gives                                                                                                           |
| ------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------- |
| An access starts or ends, a space changes who reads it | The rule of now. The open tab forgets its search pages with the pages of the space (`history-spaces.ts`)                               |
| A person leaves or is removed                          | The answer for a person who is not a member                                                                                            |
| A lesson becomes a free preview, or stops              | It comes, or it goes                                                                                                                   |
| New questions in a quiz                                | The comments of the lesson close again until the next attempt                                                                          |
| An edit                                                | The new words. The old words find nothing, from the moment of the edit                                                                 |
| A delete, with or without a marker                     | Nothing, from the moment of the delete. An answer below a marker stays a result: "On a deleted post"                                   |
| An account is deleted                                  | Its posts and comments go or stay as [ADR 0043](../../adr/0043-delete-content-with-the-account.md) says, and the results with them     |
| A block                                                | No change, as in the feeds and the member list                                                                                         |
| A member hides from the list                           | They leave the member results. Their posts and comments stay, with their name                                                          |
| A lesson that opens later (#1441, not built)           | Its design puts the date in `PagePolicy::view` and the closed lessons in `SearchReach`: no result, no comment, no title before the day |
| A report                                               | No change until the team decides. When it deletes the item, as a delete                                                                |

### 2.3 The test that keeps it

`SearchReadsWhatThePageShowsTest` builds one community with each kind of space, item and reader above. Every item holds the same word. For each reader it compares the results with the policy of each item, one by one, and the numbers with the count of that list. A new kind without a line in it fails. `LessonCommentQuizTest` gets the search as a place that shows the words of a comment.

## 3. The index

One table, `search_entries`, with one row for each post, comment, lesson and page:

| Column                             | Meaning                                                                                                                         |
| ---------------------------------- | ------------------------------------------------------------------------------------------------------------------------------- |
| `community_id`, `space_id`         | Where it is. Both with a foreign key that deletes the row                                                                       |
| `kind`                             | `post`, `page` or `comment`, as a small number                                                                                  |
| `post_id`, `page_id`, `comment_id` | The item, with a foreign key that deletes the row. A comment on a lesson also has its `page_id`, one on an event its `event_id` |
| `written_at`                       | The date of creation of the item. An edit does not make an old post new                                                         |
| `words`                            | `tsvector`: the words of section 4 with their places, each word of the title once more with `^` before it, and one word `=12.3` |
| `version`                          | The number of the rules of section 4 that made the words                                                                        |

`=12.3` is "comment of community 12". It lets the index of the words cut to one community and one kind by itself, without an extension.

Indexes: GIN on `words`, with `fastupdate = off`; `(community_id, kind, written_at desc, id desc)`; a partial unique one on each of the item columns that names the row; `space_id`. The column `words` has a statistics target of 1,000.

**Why a table of its own.** The feeds read whole rows of `posts` and `comments`, and each pin or marker writes them. Words in these rows would make every feed heavier. The table is made from the content: it is in no export, and it can be deleted and built again.

**A section heading** has no row: it has no page to open.

### 3.1 How a question is answered

For each kind, the newest 500 texts that match, and the newest 500 with all the words in the title. Then the order of section 5. One word more is read, so the page knows that there are more: "500+".

A rare word and a common word need two ways. The index is fast for a rare word, and slow for a word of every third text, because it reads them all. So the server first looks at the newest 1,000 texts of the kind, about 2 ms:

- when few of them match, the index of the words gives the texts;
- when many match, the server walks from the newest text back, and stops at 501.

"Many" is a share of `sqrt(501 / number of texts of this kind)`: 3.5% for 400,000 comments, 11% for 40,000 posts. The number of texts is counted once a day.

### 3.2 Measures

PostgreSQL 18 with its default memory (128 MB), in the container of development. Made-up texts: 100,000 posts, 1,000,000 comments, 10,000 lessons and pages, 50,000 members, 40 communities. One community holds 40% of it, in 80 spaces.

The whole answer of the page: the reach, the three kinds with their numbers, the members, and the extracts. Each value is the median of 8 runs, in two rounds, and "worst" is the slowest run of both. The last four values of the small community come from one round. The other heavy work of the machine waited; load average 4 to 9 on 24 processors.

| Question                                              | Person in 3 communities, the large one | Person in 30 communities, the large one | A small one (2% of the texts) |
| ----------------------------------------------------- | -------------------------------------- | --------------------------------------- | ----------------------------- |
| A rare word (`kumquat`, 20 texts)                     | 56 to 65 ms, worst 80                  | 53 to 55 ms, worst 65                   | 25 to 31 ms                   |
| `backlink`, more than 500 comments                    | 63 to 67 ms, worst 72                  | 57 to 64 ms, worst 79                   | 29 to 32 ms                   |
| `template`, 2% of the texts                           | 181 to 195 ms, worst 212               | 185 to 194 ms, worst 203                | 44 to 52 ms                   |
| `obsidian`, 6% of the comments                        | 70 to 71 ms, worst 88                  | 69 to 83 ms, worst 105                  | 63 to 102 ms, worst 144       |
| `the`, `no`: in most texts                            | 172 to 191 ms, worst 232               | 188 to 207 ms, worst 260                | 71 to 96 ms                   |
| `weekly review`                                       | 74 to 82 ms, worst 89                  | 79 to 81 ms, worst 94                   | 43 ms                         |
| `obsidian template`, two common words                 | 118 to 134 ms, worst 154               | 121 to 125 ms, worst 157                | 86 ms                         |
| `"weekly review"`                                     | 51 to 62 ms, worst 63                  | 55 to 56 ms, worst 64                   | 23 ms                         |
| `"obsidian note"`, two very common words side by side | 263 to 334 ms, worst 388               | 284 to 297 ms, worst 350                | 32 ms                         |

1. A usual question takes 200 ms or less at the median, also in the large community. The slowest runs of the common words are at 200 to 260 ms. **A phrase of two very common words does not**: the places of the words are in the texts, not in the index.
2. The number of communities of a person changes nothing: a question is about one community.
3. The reach takes 30 to 45 ms of it in the large community (67 spaces, 332 graded quizzes without an attempt). This needs one change: `LessonCommentAccess::closedAmong` asks for the right on a space once, not once for each lesson. As it is today, the reach took 58 to 119 ms.
4. With other work on the machine (load 12 to 30), an earlier form of the same query took 2 to 7 times longer. The numbers say what the query costs, not what a small server gives.
5. The same question over all 30 communities, with every match counted: 2 ms for a rare word, 280 ms for `template`, 450 ms for `obsidian`, 1.5 s for `the`. It needs its own measure in its slice.

**The cost of a write.** 3,000 writes one after the other, each on the disk, two rounds:

| Write              | Without the search                | With it                           |
| ------------------ | --------------------------------- | --------------------------------- |
| A comment          | median 3.8 to 6.3 ms, p95 7 to 14 | median 4.5 to 4.6 ms, p95 9 to 12 |
| A post             | median 3.0 ms, p95 5 to 8         | median 3.9 to 4.1 ms, p95 7 to 9  |
| The row of an edit | -                                 | median 3.7 to 3.9 ms, p95 7 to 10 |

To make the words takes 0.05 ms for a comment, 0.3 ms for a post, 2 ms for a lesson, and 40 ms for a text of 50,000 characters. With `fastupdate` on, the default of a GIN index, one write in some thousands waited for up to 1.2 s. With it off, the worst was 164 ms, and a write without the search had 74 ms.

**The size.** 509 MB for 1,110,000 rows, and about 250 MB of indexes. The texts themselves, with their indexes, take 950 MB.

### 3.3 Who writes it

`App\Support\Search\SearchIndex` is the one writer: `put($item)` and `forget($items)`. It runs in the same transaction as the item:

- `put`: `CreatePost`, `UpdatePost`, `CreateComment`, `UpdateComment`, `CreatePage`, `UpdatePage`, `RenderContentAgain`;
- `forget`: `LeaveMarkers`. A row that is deleted takes its entry with it, by the foreign key;
- nothing: a pin, a reaction, a move of a lesson in its course.

A test lists every class that writes `body_html` of these tables, and fails for a new one that does not call the index.

### 3.4 The content that exists

`search:build` makes the rows that are missing and the rows of an older `version`, 500 items at a time. It runs every hour, and it is also a command. So an update needs no step from the operator, and a change of the rules of section 4 is one higher number.

It locks the items of its part (`FOR SHARE`) while it reads and writes them. An edit or a delete at the same moment waits some milliseconds, and the row is never older than its item. For 1,110,000 items the words take about 100 s to make, and we expect 5 minutes in all. A usual instance takes some seconds.

While the first run is not finished, the page says "The search is still reading older posts. Some results can be missing."

## 4. The words

**One class makes the words of a text and of a question: `App\Support\Search\SearchText`.** A community writes in several languages, often in one post. PostgreSQL has one dictionary for each language, and no text says its language. So the rules are the same for all of them.

1. The text is the one that the reader sees: the stored HTML without its marks. The code is in it. The address of a link, the description of a picture and the Markdown source are not.
2. Capitals and accents do not count: `idee` finds "idée", `soren` finds "Søren", `strasse` finds "Straße".
3. A word of the question finds each word that starts with it, from two signs on. "note" finds "notebook". A plural "s" is taken off a word of four letters or more: "notes" finds "note".
4. Every word must be in the text, in any order.
5. Quotes ask for these words side by side, and exactly these.
6. Chinese, Japanese and Thai put no space between words: their texts are cut in pairs of signs.
7. An emoji is a word. Its skin tone does not count.
8. A name of code is its parts side by side: `SpacePolicy::view`, `count_notes`, `v1.2.3`. `C++` and `C#` stay whole.

| Question                         | What it finds                                                                 |
| -------------------------------- | ----------------------------------------------------------------------------- |
| `idée`, `IDEE`, `l'idée`         | "idée", "Idées", "L'idée"                                                     |
| `rev`                            | "review", "revue". Not "preview": a part counts from the start of a word      |
| `review`                         | "review", "reviews", "reviewed". Not "revise"                                 |
| `weekly review`                  | Both words, anywhere in the title or the text                                 |
| `"weekly review"`                | The two words side by side                                                    |
| `"weekly review`, one quote only | The same                                                                      |
| `知識管理`                       | "知識管理を始める"                                                            |
| `SpacePolicy::view`              | "SpacePolicy::view", "SpacePolicy.viewLocked"                                 |
| `1.2.3`                          | "1.2.3". Not "v1.2.3"                                                         |
| `🌱`                             | The texts with this emoji                                                     |
| Nothing, spaces, `""`, `...`     | No search: the page before a question                                         |
| `a b c`                          | The texts with these three words, exactly                                     |
| 10,000 characters                | The first 100 characters and 10 words. "Only the first 100 characters count." |
| `' OR 1=1; --`, `foo & !bar:*`   | The words only. No sign of a question is a command                            |

A prototype of the class ran these cases and others, 44 in all.

**What we give up:** "ran" does not find "run", and "Garten" does not find "Gemüsegarten". A dictionary finds the first in one language, and gives wrong results in the others. Parts inside a word find the second, and also "start" for "art".

## 5. The order and the numbers

1. The texts with every word in the title.
2. Then the texts with the exact words, before those with a word that only starts so.
3. Then the newest first.

A comment has no title, so it has 2 and 3. A member comes in the order of the member list: the team first, then by username.

A number counts what this reader can open. Above 500 it is "500+", and the list of one kind says "These are the 500 best. Add a word to find fewer." The page never says how many texts were left out.

## 6. The page

`/community/{communitySlug}/search?query=weekly+review&kind=comments`. The question is in the address, as on the page "Members": a reload, "Back" and a link give the search again. A person who gets the link sees their own results.

**The way in** is "Search" with a magnifier in the header of each page of the community, for its members. Under 768 px it is the magnifier alone, with the name "Search".

| State                           | What the page has                                                                                                                                                                                           |
| ------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Before a question               | The focus in the field. "Find what the members of The Note Garden wrote, its lessons, and the members themselves.", and three examples: one word, two words, two words in quotes                            |
| Results of every kind           | "6 results for “weekly review”", the tabs "All", "Posts 2", "Comments 2", "Lessons and pages 2", "Members 1", and the first three of each kind with "Show all 12 posts". A kind without a result has no tab |
| Results of one kind             | 20 results, and "Load more"                                                                                                                                                                                 |
| A result                        | The title, up to two lines of the text around the words (three on a phone), the author, the date and the space. The words that match are bold and underlined, not only colored                              |
| A comment                       | "On" and the title of its item. It opens the item at the comment (`?comment=`)                                                                                                                              |
| A free lesson of a closed space | The page of the free lesson, with what this page says of the space                                                                                                                                          |
| Nothing found                   | "No result for “sourdough”", "Try one word in place of two, or only the start of a word." and the button "Ask in General"                                                                                   |
| Too many searches               | "Too many searches. Wait a minute, then try again." The question stays in the field                                                                                                                         |
| Too slow                        | "This search takes too long. Add a word." The server stops a search after 2 seconds                                                                                                                         |

**A new member who finds nothing** learns two things to try and has a place to ask. The button opens the first discussion space of the navigation where they can write. Without such a space there is no button. The text does not say why there is no result.

Keyboard and screen reader: the form has the role `search`. A search starts with Enter or the button, not at each letter. The line with the number is a status region, so it is read after each search, and the focus stays in the field. Each kind is a heading, and each result is a heading with one link. The extract has the direction of its own text (`dir="auto"`).

The extract is made for the rows on the screen only, from the stored HTML, in pieces of about 2,000 characters until the first one with a word: 0.2 ms for a usual text, 1.8 ms at the end of a text of 52,000 characters. The server sends it as parts, `{ text, match }`. No HTML of a member goes through it.

A clickable prototype with the components of the application, and pictures at 360 and 1280 px, light and dark, were made for the review of this design. No page is wider than its window.

## 7. The API

| Route                                                 | Abilities                                                      |
| ----------------------------------------------------- | -------------------------------------------------------------- |
| `GET /api/v1/communities/{community}/search/posts`    | `posts:read`                                                   |
| `GET /api/v1/communities/{community}/search/pages`    | `pages:read`                                                   |
| `GET /api/v1/communities/{community}/search/comments` | `posts:read`, `pages:read`, `events:read` and `resources:read` |
| `GET /api/v1/communities/{community}/members?query=`  | As today: the same search of members, now without accents      |

1. Parameters: `query`, `limit` (20, at most 50) and `offset`. An empty question, or one without a word, is a 422.
2. The answer has `data` and the usual `metadata.pagination`, whose `totalCount` is at most 500, and `metadata.isCapped`.
3. A result has the cuid, the type, the title and the extract in parts, the author, the date, the space, and the item of a comment. It has no text in full: the route of the item gives it.
4. For a free lesson of a closed space, the space has the fields of the free previews (`PreviewAccess`).
5. **No new ability**: a token finds only what it can read. A token without the abilities gets a 403.
6. A person who is not a member gets the answer of the other routes of the community.
7. **One budget, `searches`: 30 a minute for each account**, for the page and the API together. An answer of the page counts as one, with its four kinds. Over it: 429.
8. The page uses the same classes as the routes, and "Load more" calls the routes.

A route for each kind keeps the abilities on the route, as everywhere in `routes/api.php`. The members have one search, not two ([ADR 0056](../../adr/0056-the-member-directory-every-member-reads-the-member-list.md), point 14).

## 8. The members

`users.name_words` holds the words of the username and of the name, made by `SearchText`, with a GIN index. `CommunityMemberQuery` reads it in place of the three `LIKE` of today. So the directory, the member fields, the mentions and the search find "Søren" with `soren`, all at once.

It still reads the username and the name only. In a community of 50,000 members, the search of today took 174 to 234 ms for the number and the first five. From the words it took 0.1 to 10 ms.

## 9. Personal data

1. The application keeps no list of questions and counts none. The statistics keep the path of a page without its question. The session keeps the last address until the next one, as for every page.
2. The question is in the address, as on the page "Members". The guide of the operator says that the log of a web server can hold addresses.
3. `search_entries` holds words of the members. It has the life of the item: same transaction, same delete. It is in no export, because the item is. The record of processing gets a line.

## 10. What the later slices need

Nothing below changes the table, the reach or the words. Each one adds.

| Later                                      | What it adds                                                                                                                                     |
| ------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| Quick dialog (Ctrl or Cmd + K)             | A screen over the same routes, with a small answer for each kind and its own budget. The spaces come from the navigation that the browser has    |
| Filters: space, author, date, event status | `space_id` and `written_at` are in the table. The author is a column to add, with `search:build`. The list of spaces to choose from is the reach |
| All your communities                       | The reach of each one, and one query over all of them (3.2, point 5)                                                                             |
| Events and resources                       | Two values of `kind`, two columns, and their policies in `SearchReach`                                                                           |
| Chat (#1408)                               | One value of `kind`. Its reach is the chat space. Direct messages are not in this table: they belong to no space                                 |
| Public spaces for visitors                 | A reach for a person who is not signed in, and a limit for each address                                                                          |
| Lessons that open later (#1441)            | The closed lessons, in `SearchReach`                                                                                                             |
| The last searches                          | In the browser only, never on the server                                                                                                         |

## 11. The slices

| Slice                           | Size | After  | What it holds                                                                                                                                                                |
| ------------------------------- | ---- | ------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **S1**, the words and the index | M    | -      | `SearchText` with its table of cases, the migration, `SearchIndex` in each writer, `search:build` with its schedule. Nothing on a screen                                     |
| **S2**, the reach and the API   | M    | S1     | `SearchReach`, the query, the extract, the three routes, the budget, the stop after 2 seconds, the test of 2.3, OpenAPI and Bruno, one check for each space in `closedAmong` |
| **S3**, the members             | S    | S1     | `users.name_words`, `CommunityMemberQuery`, the build for the accounts that exist                                                                                            |
| **S4**, the page                | M    | S2, S3 | The page with its states and stories, the way in, the history of the tab, the browser tests at 360 and 1280 px                                                               |

S1 can ship alone: the index fills while nobody sees it. Each slice updates `roles-and-permissions.md`, `backend.md` and the state line of this design.

## 12. Hard cases

1. **An access ends between two pages of results.** "Load more" asks for the reach again. The list can then skip or repeat a result. The page keeps a result once.
2. **A result is deleted before the press.** The page of the item answers, as for any old link.
3. **The words are only in the title of a post, and the comment does not hold them.** The comment is no result: a comment is found by its own words.
4. **An answer below a deleted post** is still on its page, so it stays a result: "On a deleted post".
5. **A post that quotes a hidden member** is found by their name. The page shows the same text.
6. **A very long lesson.** PostgreSQL keeps the places of the first 16,383 words. A word after them is found, and a phrase there can be missed. A list of words has a limit of 1 MB: `SearchIndex` cuts the end of a text that is longer, and never refuses the post.
7. **A community of ten posts.** The number of texts is small, so the server walks through all of them. Same results.
8. **A question of one letter** finds this exact letter as a word, else every text would match.
9. **The index and the policy disagree** after a mistake in the code. The test of 2.3 is there for this. The page of the item asks its policy again in every case.
10. **A restored backup** brings the table with the items. `search:build` fills what is missing.

## 13. Questions for the owner

1. **One community at a time?** Recommended: yes. The page is in a community, and "All your communities" is a later slice.
2. **Comments on events and resources in the results now, before the events and the resources themselves?** Recommended: yes. A member does not know why a comment that they wrote would be missing.
3. **Visitors: no search in the first version, also for the public spaces?** Recommended: yes, no search. It needs a limit for each address first.
4. **Title first, then the newest?** Recommended: yes. The other way is a score, which nobody can explain and which depends on texts that the reader cannot open.
5. **Three routes and the member list of today, in place of one route for everything?** Recommended: yes, for the abilities of the tokens. The issue asked for one route.
6. **"Search" in the header of each page of a community?** Recommended: yes. The other place is a line in the navigation of the community, which a phone hides behind "Spaces".

## 14. The decision record, in draft

> **A search reads only what its reader can open, from one table of words**
>
> - Status: Proposed
> - Date: 2026-12-29
> - Issue: #123
>
> **Context.** The members need one search over posts, comments, lessons, pages and people. Each kind has its own reading rule, and a rule can change at any moment. The members of one community write in several languages. PostgreSQL is the only database.
>
> **Decision.**
>
> 1. `SearchReach` asks the policies what the reader opens, before the search. The query reads rows inside this reach only. Results, numbers and extracts come from these rows.
> 2. The table `search_entries` holds the words of each item, and no access. The item and its entry change in one transaction.
> 3. `SearchText` makes the words of a text and of a question, with the same rules for every language. No dictionary and no extension of PostgreSQL.
> 4. The order is: all the words in the title, the exact words, the newest. Each kind gives at most 500 results.
> 5. A token searches a kind with the ability that reads this kind.
>
> **Consequences.**
>
> 1. A new kind in the search needs its line in `SearchReach` and in `SearchReadsWhatThePageShowsTest`.
> 2. A new writer of a text calls `SearchIndex`.
> 3. A change of an access needs no work on the index. Each question pays for the reach.
> 4. The search does not know the forms of a word ("ran", "run").
> 5. The table takes about as much space as the texts.
>
> **Alternatives considered.**
>
> 1. A search server beside the application: one more service for each instance, and a copy of the content to keep right.
> 2. A column of words on `posts`, `comments` and `pages`: every feed and every small write gets heavier.
> 3. The access in the index: each change of a group, a space or a quiz writes many rows, and a late one is wrong.
> 4. Search first, then ask the policy for each result: the numbers and the pages of results are then wrong, and show that something was taken out.
> 5. One dictionary for each language: no text says its language, and one post can have two.
> 6. Parts inside a word (`pg_trgm`): an extension, and "art" then finds "start".
> 7. The extension `btree_gin` for the community and the kind: in our measure a rare word took 206 ms in place of 4 ms, because the database chose the wrong index.
