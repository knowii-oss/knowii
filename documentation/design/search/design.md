# Search of a community, first slice (2026-12-29)

Status: Accepted (2026-12-29); all four slices built: S1 (the words and the members), S2 (the index), S3 (the reach and the API) and S4 (the page). Tracking issue: #123. Decision record: [ADR 0099](../../adr/0099-a-search-reads-only-what-its-reader-can-open.md).

A member types a few words and finds what they can open with them: posts, comments, lessons, pages and members. One page, one field.

Decided by the owner on 2026-12-19, and respected here: the first version is one page over posts, comments, pages, lessons and members, with the full-text search of PostgreSQL and the access rules. The quick dialog, the filters and the search of the chat come later.

Every text between quotes is a word of the screen. The decisions of the owner on this design are in section 13.

## 1. Facts about `main` at `0178491c`

1. `SpacePolicy::view` is the one reading rule of a space. `ReadableSpaces::among` asks it for a set of spaces with a fixed number of queries.
2. `PagePolicy::view` is the rule of the space, or the free preview ([ADR 0086](../../adr/0086-a-page-can-be-a-free-preview-by-its-own-reading-rule.md)). `PreviewAccess::readableBy` gives the free pages of a person.
3. A comment belongs to a post, a lesson or a page, an event or a resource. Its rule is the one of that item. Under a lesson with a graded quiz it is `PagePolicy::viewComments` ([ADR 0097](../../adr/0097-comments-on-lessons-open-after-the-quiz-and-have-two-switches.md)): a member reads the comments after one attempt. `LessonCommentAccess` answers for a set.
4. A draft event is for its host, the owner and the admins, and it never holds a comment (`SetEventState`, `CommentRefusals`).
5. A deleted post or comment that has answers stays as a marker, without words and without an author (`LeaveMarkers`, [ADR 0050](../../adr/0050-a-delete-keeps-the-replies-of-other-people.md)). Every other delete removes the row.
6. A block changes direct messages, group conversations and notifications. It changes no feed, no comment and no member list ([ADR 0056](../../adr/0056-the-member-directory-every-member-reads-the-member-list.md)).
7. A member can hide from the member list ([ADR 0063](../../adr/0063-a-member-chooses-to-be-in-the-member-list-of-their-communities.md)). Their posts and comments keep their name. `CommunityMemberQuery` is the one query of every member list, and its search looks at the start of a username and of each word of a name. An accent counts there today.
8. An item never moves to another space or community.
9. PostgreSQL is the only database ([ADR 0008](../../adr/0008-postgresql-only.md)), and no extension of it is in use.

## 2. The rule: what an answer can say

**A search answers as if everything that the reader cannot open did not exist.** This is true for a result, a number, an extract, the order and "No result".

It holds by the way the question is asked, in two steps:

1. **The reach.** Before the search, the policies say what this person reads in this community now: the open spaces, the free pages, and the lessons whose comments are open to them. It names what is open, never what is closed: what it does not know gives no result. `App\Support\Search\SearchReach` is the one place. It holds no rule of its own: it asks the classes of the table below.
2. **The query** reads only rows inside the reach, in the same statement that compares the words. Numbers and extracts are made from the rows that come out, never before.

| Kind                  | Rule of its page                                | What `SearchReach` asks                                                                 |
| --------------------- | ----------------------------------------------- | --------------------------------------------------------------------------------------- |
| Post                  | `PostPolicy::view`                              | `ReadableSpaces::among`                                                                 |
| Lesson, page          | `PagePolicy::view`                              | `ReadableSpaces::among`, and `PreviewAccess::readableBy`                                |
| Comment on a post     | `PostPolicy::view`                              | `ReadableSpaces::among`                                                                 |
| Comment on a lesson   | `PagePolicy::viewComments`                      | `ReadableSpaces::among`, and `LessonCommentAccess::openIn`. A free preview adds nothing |
| Comment on an event   | The rule of its space: a draft holds no comment | `ReadableSpaces::among`                                                                 |
| Comment on a resource | The rule of its space                           | `ReadableSpaces::among`                                                                 |
| Member                | The member list                                 | `CommunityMemberQuery::for`, with the reader                                            |

What follows from the rule:

1. No answer says that something is closed: no "3 more in a locked space", no name of a locked space, no "Ask for access". A locked space stays in the navigation, where it is today.
2. No "Did you mean". A proposal would come from the words of everybody.
3. The order uses the words and the date of the result itself, never how rare a word is in the community.
4. "No result" has the same words for each reader. "Ask in General" names a space where this reader can write.
5. The index holds no access. A change of an access is right at the next question, with nothing to repair.
6. The time belongs to the rule. An answer leaves at the next step of 100 ms, the same for each kind and each reader. "This search takes too long" has the same words for each reader.

### 2.1 Reader by reader

"-" is no result, no number and no extract.

| Reader                                         | Posts, pages and lessons                                                                     | Comments                                                                                        | Members                              |
| ---------------------------------------------- | -------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------- | ------------------------------------ |
| Visitor, not signed in                         | The sign-in page, then back to the question                                                  | The same                                                                                        | The same                             |
| Signed in, not a member                        | The page without access, as the member list (403), also when the community has public spaces | The same                                                                                        | The same                             |
| Member                                         | The spaces for all members                                                                   | The same spaces                                                                                 | Without the hidden members           |
| Member in an access group                      | And the spaces of the group                                                                  | And those of the group                                                                          | The same                             |
| Member without the group of a space            | Its free previews only                                                                       | -                                                                                               | The same                             |
| Member who did not answer the quiz of a lesson | The lesson                                                                                   | - for this lesson, until one attempt                                                            | The same                             |
| Moderator without the group of a space         | As a member without the group                                                                | As a member without the group                                                                   | By their right to see hidden members |
| Moderator with the group of a space            | Everything in it                                                                             | Everything in it, also under a graded quiz that they did not answer, when they manage its pages | The same                             |
| Owner, admin                                   | Everything                                                                                   | Everything                                                                                      | Everybody                            |
| Hidden member                                  | As a member                                                                                  | As a member                                                                                     | They find themself                   |
| The person of a personal community             | Everything                                                                                   | Everything                                                                                      | Themself                             |

### 2.2 When something changes

| Change                                                 | What the next question gives                                                                                                         |
| ------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------ |
| An access starts or ends, a space changes who reads it | The rule of now. The open tab forgets its search pages with the pages of the space (`history-spaces.ts`)                             |
| A person leaves or is removed                          | The answer for a person who is not a member                                                                                          |
| A lesson becomes a free preview, or stops              | It comes, or it goes                                                                                                                 |
| New questions in a quiz                                | The comments of the lesson close again until the next attempt                                                                        |
| An edit                                                | The new words. The old words find nothing, from the moment of the edit                                                               |
| A delete, with or without a marker                     | Nothing, from the moment of the delete. An answer below a marker stays a result: "On a deleted post"                                 |
| An account is deleted                                  | Its posts and comments go or stay as [ADR 0043](../../adr/0043-delete-content-with-the-account.md) says, and the results with them   |
| A block                                                | No change, as in the feeds and the member list                                                                                       |
| A member hides from the list                           | They leave the member results. Their posts and comments stay, with their name                                                        |
| A lesson that opens later (#1441, not built)           | Its design puts the date in `PagePolicy::view` and the open lessons in `SearchReach`: no result, no comment, no title before the day |
| A report                                               | No change until the team decides. When it deletes the item, as a delete                                                              |

### 2.3 The test that keeps it

`SearchReadsWhatThePageShowsTest` builds one community with each kind of space, item and reader above. Every item holds the same word, and there is a draft event. For each reader it compares the results with the policy of each item, one by one, and the numbers with the count of that list. A new kind without a line in it fails. `LessonCommentQuizTest` gets the search as a place that shows the words of a comment.

## 3. The index

One table, `search_entries`, with one row for each post, comment, lesson and page:

| Column                             | Meaning                                                                                                                         |
| ---------------------------------- | ------------------------------------------------------------------------------------------------------------------------------- |
| `community_id`, `space_id`         | Where it is, as plain numbers without a foreign key                                                                             |
| `kind`                             | `post`, `page` or `comment`, as a small number                                                                                  |
| `post_id`, `page_id`, `comment_id` | The item: one of the three, with a foreign key that deletes the row                                                             |
| `lesson_id`                        | The lesson or page of a comment on it, for the rule of the quiz, without a foreign key                                          |
| `written_at`                       | The date of creation of the item. An edit does not make an old post new                                                         |
| `words`                            | `tsvector`: the words of section 4 with their places, each word of the title once more with `^` before it, and one word `=12.3` |
| `version`                          | The number of the rules of section 4 that made the words. 0: the text changed since (3.3)                                       |

`=12.3` is "comment of community 12". It lets the index of the words cut to one community and one kind by itself, without an extension.

Indexes:

1. GIN on `words`, with `fastupdate = off`;
2. `(community_id, kind, written_at desc, id desc)`;
3. unique on `post_id`, on `page_id` and on `comment_id`, each where the column is not null.

**The item is the only foreign key.** An item goes with its lesson, its space and its community, so its entry goes too, also when a comment, an event or a resource stands between them. A test reads the keys of the items, and other tests delete each of these and look for an entry that stayed. Nothing in the application moves an item to another space; a write of an entry stores the place of its item again all the same, and a test finds code that moves one. With more foreign keys, a write would also need the rows of the community, the space and the lesson, and a delete of one of these could take the entry before the item.

The foreign keys delete by the columns of 3. Each of these columns needs an index whose only condition is that the column is not null: an index with a condition on `kind` does not serve a delete. A test reads the plan of each of these deletes. The column `words` has a statistics target of 1,000.

**Why a table of its own.** The feeds read whole rows of `posts` and `comments`, and each pin or marker writes them. Words in these rows would make every feed heavier. The table is made from the content: it is in no export, and it can be deleted and built again.

**A section heading** has no row: it has no page to open.

### 3.1 How a question is answered

For each kind, the server first asks for the newest 500 that match. When this list is full, an older and better text can be missing in it, so it asks for the start of the order too: the newest 500 with all the words in the title, the newest 500 with the exact words, and the newest 500 with both. When it is not full, the others are inside it. Then the order of section 5, and the first 500 of it. Each list reads one text more, so the page knows that there are more: "500+".

Each list asks for the whole question. "In the title" is one more condition, never another question: a phrase that is not in the text is no result, also when its words are in the title.

A rare word and a common word need two ways. The index is fast for a rare word, and slow for a word of every third text, because it reads them all. So the server first looks at the newest 1,000 texts of the kind, about 2 ms, and decides for each list:

- when few of them match, the index of the words gives the texts;
- when many match, the server walks from the newest text back and stops at 501. The walk has an end: twice the number of texts that the sample makes expect (2 × 501 × 1,000 / matches in the sample). When it ends before 501, the index gives the texts: a word can be frequent this week and rare before.

"Many" is a third of `sqrt(501 / number of texts of this kind)`, because a text of the walk costs much less than one through the index: 1.2% for 400,000 comments, 4% for 40,000 posts. The number of texts is counted once a day. A kind with 1,000 texts or fewer, or whose number is not known yet, always takes the index.

### 3.2 Measures

PostgreSQL 18 with its default memory (128 MB), in the container of development. Made-up texts: 100,000 posts, 1,000,000 comments, 10,000 lessons and pages, 50,000 members, 40 communities. One community holds 40% of it, in 80 spaces. The index was made by the build of 3.4.

The numbers are the ones of the code as built (S3), through the routes of the API, in the whole application, before the wait for the step of 100 ms. The limits were written before the run. Each number is the median of 8 runs. The first round had a quiet machine (load average 1 to 5 on 24 processors). In the second round, other work took a large part of it (load average 16 to 23).

The three kinds in one search, 3 results of each with their extracts, as the page asks for them, without the members. A cell has the quiet round with its slowest run, and then the busy round:

| Question            | The large community, a reader of all 80 spaces | The same, a reader of 54 spaces | A small community (2% of the texts) |
| ------------------- | ---------------------------------------------- | ------------------------------- | ----------------------------------- |
| `kumquat`           | 107 ms, worst 130; 81 ms                       | 92 ms, worst 100; 154 ms        | 22 ms, worst 24; 51 ms              |
| `backlink`          | 105 ms, worst 119; 113 ms                      | 112 ms, worst 135; 106 ms       | 30 ms, worst 35; 70 ms              |
| `summit`            | 89 ms, worst 99; 97 ms                         | 99 ms, worst 130; 107 ms        | 30 ms, worst 32; 62 ms              |
| `cat`               | 130 ms, worst 146; 140 ms                      | 194 ms, worst 226; 186 ms       | 66 ms, worst 72; 127 ms             |
| `news`              | 142 ms, worst 175; 127 ms                      | 139 ms, worst 165; 172 ms       | 68 ms, worst 74; 92 ms              |
| `template`          | 159 ms, worst 173; 150 ms                      | 189 ms, worst 191; 274 ms       | 44 ms, worst 109; 90 ms             |
| `category`          | 168 ms, worst 186; 175 ms                      | 187 ms, worst 202; 195 ms       | 54 ms, worst 136; 110 ms            |
| `obsidian`          | 171 ms, worst 202; 337 ms                      | 144 ms, worst 164; 147 ms       | 58 ms, worst 60; 126 ms             |
| `note`              | 184 ms, worst 203; 457 ms                      | 272 ms, worst 294; 510 ms       | 98 ms, worst 177; 219 ms            |
| `the`               | 143 ms, worst 174; 364 ms                      | 141 ms, worst 171; 353 ms       | 82 ms, worst 96; 159 ms             |
| `no`                | 138 ms, worst 147; 315 ms                      | 128 ms, worst 153; 228 ms       | 174 ms, worst 191; 246 ms           |
| `weekly review`     | 114 ms, worst 172; 265 ms                      | 92 ms, worst 98; 279 ms         | 42 ms, worst 44; 83 ms              |
| `"weekly review"`   | 88 ms, worst 133; 206 ms                       | 67 ms, worst 77; 205 ms         | 18 ms, worst 104; 49 ms             |
| `obsidian template` | 355 ms, worst 368; 1126 ms                     | 257 ms, worst 303; 715 ms       | 67 ms, worst 68; 87 ms              |
| `"obsidian note"`   | 562 ms, worst 800; 505 ms                      | 310 ms, worst 1114; 543 ms      | 28 ms, worst 114; 38 ms             |
| `qqqqq`             | 199 ms, worst 357; 137 ms                      | 82 ms, worst 96; 155 ms         | 16 ms, worst 16; 38 ms              |

| One route, 20 results                 | Limit, median | Quiet round: median, worst | Busy round: median, worst |
| ------------------------------------- | ------------- | -------------------------- | ------------------------- |
| A usual question, the large community | 200 ms        | 22 to 160 ms, 283 ms       | 34 to 241 ms, 293 ms      |
| Two common words, the large community | 400 ms        | 73 to 185 ms, 212 ms       | 127 to 793 ms, 991 ms     |
| Every question, the small community   | 200 ms        | 13 to 114 ms, 249 ms       | 28 to 254 ms, 325 ms      |

1. A usual question stays under 200 ms on its route, and under 300 ms for the three kinds together. **Two common words together take longer, for a person who reads the whole large community**: up to 562 ms for the three kinds, and 1.1 s with other heavy work on the machine. Each of the two is in many texts, and the index has to compare them all. No question reached the stop of 2 seconds.
2. **The results are the right ones.** For 20 questions, three readers and three kinds, the first 500 were the same, in the same order, as in a plain read of every text that the reader can open.
3. The number of communities of a person changes nothing: a search asks for the reach in one community.
4. The reach takes 45 to 80 ms of it in the large community (80 spaces, 388 graded lessons without an attempt), and 13 ms in the small one. `LessonCommentAccess` asks for the right on a space once, not once for each lesson.
5. A request needs at most 8 MB of memory. With other work on the machine, a search took up to about 3 times longer. The numbers say what a search costs, not what a small server gives.
6. One question over all 30 communities, with every match counted, in an earlier form: 2 ms for a rare word, 280 ms for `template`, 450 ms for `obsidian`, 1.5 s for `the`. It needs its own measure in its slice.

**The cost of a write.** 3,000 writes one after the other, each on the disk, two rounds:

| Write              | Without the search                | With it                           |
| ------------------ | --------------------------------- | --------------------------------- |
| A comment          | median 3.8 to 6.3 ms, p95 7 to 14 | median 4.5 to 4.6 ms, p95 9 to 12 |
| A post             | median 3.0 ms, p95 5 to 8         | median 3.9 to 4.1 ms, p95 7 to 9  |
| The row of an edit | -                                 | median 3.7 to 3.9 ms, p95 7 to 10 |

To make the words takes 0.05 ms for a comment, 0.3 ms for a post, 2 ms for a lesson, and 40 ms for a text of 50,000 characters. With `fastupdate` on, the default of a GIN index, one write in some thousands waited for up to 1.2 s. With it off, the worst was 164 ms, and a write without the search had 74 ms. The search rows of a deleted lesson or comment go in less than 1 ms.

**The size.** 680 MB for 1,110,000 rows, and 309 MB of indexes. The texts themselves, with their indexes, take 950 MB.

### 3.3 Who writes it

`App\Support\Search\SearchIndex` is the one writer: `put($item)` and `forget($items)`. It runs in the same transaction as the item:

- `put`: `CreatePost`, `UpdatePost`, `CreateComment`, `UpdateComment`, `CreatePage`, `UpdatePage`, and `RenderContentAgain`, which has one transaction for each item that it changes, and reads the text under its lock;
- `forget`: `LeaveMarkers`. A row that is deleted takes its entry with it, by the foreign key;
- `outdate`: `ChangeFileAddresses`. It changes the addresses of the images in many texts with one statement, and such an address can be a word that a reader sees, in a block of code. The next `search:build` makes these words again;
- nothing: a pin, a reaction, a move of a lesson in its course.

`put` reads the item as it is stored, after the write: so one change of the title and one of the text at the same moment both count.

**A write never fails because of the index.** When the database refuses the words of a text, the text gets an entry without words, and the log names the item. The words of before are gone in every case.

**What waits.** Only a transaction that holds the item writes its entry or takes it away. So the lock of the item is the only one:

1. A new text never waits for `search:build`, and neither does a comment on a text or a reaction to it.
2. An edit or a delete of a text waits at most for the end of the part of `search:build` that holds this text (3.4). This part has 25 texts at most, and 50 KB of HTML, or it is one longer text.
3. `put` takes the lock of the item by itself (`FOR NO KEY UPDATE`): a save that changes nothing writes no row, and so it holds nothing before.

A test lists every class that writes `body_html` of these tables, and fails for a new one that does not call the index. The names of the members have their own writers (section 8).

Two places say how far the words are, because a list must know whether it can trust them. `users.name_words_version`, as the column `version` of `search_entries`, says which rules made the words of a row, so `search:build` finds what is missing or old. `search_builds` has one row for each part of the search (`members` today) with the version that every row has, so a question reads one row to know it, and not every account. It says what the last run found: the words of a text that `outdate` touched since are made again by the next run, an hour later at most.

### 3.4 The content that exists

`search:build` makes the rows that are missing and the rows of an older `version`, in small parts, from the newest item back: a part ends at 25 items, or before the item that brings its HTML over 50 KB. A longer text is a part of its own. It also takes away the rows of an item that became a marker. It reads 5,000 items in one step, with one statement that finds what is missing, old or too much. It runs every hour, never twice at the same time, and it is also a command. So an update needs no step from the operator, and a change of the rules of section 4 is one higher number.

With the words of a text one by one (S3), one run for the 1,110,000 texts of 3.2 and 50,000 accounts took 20 minutes, with other work on the machine, and its process needed 42 MB at most.

**It can stop at any moment and go on.** Each part is one transaction, and the next run looks for what is still missing.

**Its locks are the ones of its items**, from the read of their texts to the end of the part (`FOR SHARE SKIP LOCKED`). So a part waits for nobody. An item that a person is changing is left out: its own write makes its row, or the next run does. An item that got long after the step that made the part is left out too.

**The time.** For the 1,110,000 texts of 3.2, one run took 10 minutes and another one 15, with other work on the machine. A usual instance takes some seconds. A run with nothing to do took 2 seconds. This was with 100 items in one part:

| 100 items | Median       | Worst  |
| --------- | ------------ | ------ |
| Posts     | 92 to 146 ms | 873 ms |
| Lessons   | 424 ms       | 751 ms |
| Comments  | 34 ms        | 255 ms |

As built, with 200,000 texts (40,000 posts, 5,000 lessons, 155,000 comments) and 50,000 accounts, with other work on the machine (load average 5 to 19 on 24 processors): 161 seconds, and 348 seconds at a load of 22 to 31, with parts of up to 100 KB. A run with nothing to do took 1.1 seconds.

| One part, as built                       | Median        | Worst  |
| ---------------------------------------- | ------------- | ------ |
| 25 posts                                 | 28 ms         | 111 ms |
| Lessons, 50 KB                           | 47 ms         | 153 ms |
| 25 comments                              | 12 ms         | 90 ms  |
| One post of 50,000 signs, usual words    | 40 to 49 ms   | 205 ms |
| One post of 50,000 signs, only rare ones | 124 to 319 ms | 569 ms |

While the build wrote such long posts, two other processes asked for the lock of an edit on them, again and again: median 1 ms, worst 446 ms.

A write with its words took 1.3 to 1.9 ms more than without them (the median of 3,000 comments and of 3,000 posts, two rounds), and an edit of a post 1.8 to 2.5 ms more. A post of 50,000 characters took 24 to 73 ms more. The table took 171 MB and its indexes 68 MB, for texts that take 209 MB: 1.8 KB of words for a post, 5.4 KB for a lesson, 0.4 KB for a comment.

**The search works for each new text from the first moment**, because its own write makes its row. The old texts come from the newest to the oldest. The build writes in the database which `version` is complete. Until then the page says "The search is still reading older posts. Some results can be missing."

## 4. The words

**One class makes the words of a text and of a question: `App\Support\Search\SearchText`.** A community writes in several languages, often in one post. PostgreSQL has one dictionary for each language, and no text says its language. So the rules are the same for all of them.

1. The text is the one that the reader sees: the stored HTML without its marks. The code is in it. The address of a link, the description of a picture and the Markdown source are not. A new line, a cell of a table and a picture end a word; a bold part inside a word does not. The extract uses the same function. A very long text is read up to a limit: its first 100,000 signs, twice the longest text that a member can write.
2. Capitals and accents do not count: `idee` finds "idée", `soren` finds "Søren", `strasse` finds "Straße".
3. A word of the question finds each word that starts with it, from two signs on. "note" finds "notebook". A plural "s" is taken off a word of four letters or more: "notes" finds "note".
4. Every word must be in the text, in any order.
5. Quotes ask for these words side by side, and exactly these.
6. A word with a hyphen or an apostrophe is its parts, and also one word: "e-mail" and `email` find each other, and so do "O'Brien" and `obrien`. The short words beside an apostrophe are left out of a question: `l d j m t s n c qu` before it, `s t d m re ll ve` after it. So `l'idée` asks for "idée", and `we're` for "we".
7. Chinese, Japanese and Thai put no space between words: their texts are cut in pairs of signs, and the last sign counts alone too. The scripts of India keep their words whole.
8. An emoji is a word. Its skin tone does not count.
9. A name of code is its parts side by side: `SpacePolicy::view`, `count_notes`, `v1.2.3`. `C++` and `C#` stay whole.

| Question                         | What it finds                                                                                 |
| -------------------------------- | --------------------------------------------------------------------------------------------- |
| `idée`, `IDEE`, `l'idée`         | "idée", "Idées", "L'idée"                                                                     |
| `rev`                            | "review", "revue". Not "preview": a part counts from the start of a word                      |
| `review`                         | "review", "reviews", "reviewed". Not "revise"                                                 |
| `weekly review`                  | Both words, anywhere in the title or the text                                                 |
| `"weekly review"`                | The two words side by side                                                                    |
| `"weekly review`, one quote only | The same                                                                                      |
| `知識管理`                       | "知識管理を始める"                                                                            |
| `識`                             | "個人の知識"                                                                                  |
| `email`, `e-mail`                | "email", "e-mail"                                                                             |
| `we're`                          | "we", "we're". Not "review"                                                                   |
| `SpacePolicy::view`              | "SpacePolicy::view", "SpacePolicy.viewLocked"                                                 |
| `1.2.3`                          | "1.2.3". Not "v1.2.3"                                                                         |
| `🌱`                             | The texts with this emoji                                                                     |
| Nothing, spaces, `""`, `...`     | No search: the page before a question                                                         |
| `a b c`                          | The texts with these three words, exactly                                                     |
| 10,000 characters                | The first 100 characters and 10 words of them. "Only the first words of this question count." |
| `' OR 1=1; --`, `foo & !bar:*`   | The words only. No sign of a question is a command                                            |

A prototype of the class ran these cases and others against PostgreSQL.

**What we give up:** "ran" does not find "run", and "Garten" does not find "Gemüsegarten". A dictionary finds the first in one language, and gives wrong results in the others. Parts inside a word find the second, and also "start" for "art". A name of code is not cut at its capitals: `username` does not find `getUserName`. And "Müller" is found with `muller`, not with `mueller`.

## 5. The order and the numbers

1. The texts with every word in the title.
2. Then the texts with the exact words, before those with a word that only starts so.
3. Then the newest first.

A comment has no title, so it has 2 and 3. A member comes in the order of the member list: the team first, then by username.

A number counts what this reader can open. Above 500 it is "500+", and the list of one kind says "These are the first 500. Add a word to find fewer." The page never says how many texts were left out.

## 6. The page

`/community/{communitySlug}/search?query=weekly+review&kind=comments`. The question is in the address, as on the page "Members": a reload, "Back" and a link give the search again. A person who gets the link sees their own results.

The address also holds the number of loaded results (`&shown=60`, at most 500). "Back" from a result gives them again, at the same place, with the rights of now.

**The way in** is "Search" with a magnifier in the header of each page of the community, for its members. Under 960 px it is the magnifier alone, with the name "Search".

| State                           | What the page has                                                                                                                                                                                                                                                                                                      |
| ------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Before a question               | The focus in the field. "Find what the members of The Note Garden wrote, its lessons, and the members themselves.", and three examples: one word, two words, two words in quotes                                                                                                                                       |
| Results of every kind           | "6 results for “weekly review”", the tabs "All", "Posts 2", "Comments 2", "Lessons and pages 2", "Members 1", and the first three of each kind with "Show all 12 posts". A kind without a result has no tab. A tab says its kind: "12 posts for “weekly review”". "Show all" opens it, and the focus goes to this line |
| Results of one kind             | 20 results, and "Load more"                                                                                                                                                                                                                                                                                            |
| While the index is not complete | Under the field, one sentence more: "The search is still reading older posts. Some results can be missing." The search works for everything that is new                                                                                                                                                                |
| A result                        | The title, up to two lines of the text around the words (three on a phone), the author, the date and the space. The words that match are bold and underlined, not only colored                                                                                                                                         |
| A comment                       | "On" and the title of its item. It opens the item at the comment (`?comment=`)                                                                                                                                                                                                                                         |
| A free lesson of a closed space | The page of the free lesson, with what this page says of the space                                                                                                                                                                                                                                                     |
| Nothing found                   | "No result for “sourdough”", "Try one word in place of two, or only the start of a word." and the button "Ask in General"                                                                                                                                                                                              |
| Too many searches               | "Too many searches. Wait a minute, then try again." The question stays in the field                                                                                                                                                                                                                                    |
| Too slow                        | "This search takes too long. Add a word." The server stops a search after 2 seconds                                                                                                                                                                                                                                    |

**A new member who finds nothing** learns two things to try and has a place to ask. The button opens the first discussion space of the navigation where they can write. Without such a space there is no button. The text does not say why there is no result.

Keyboard and screen reader: the form has the role `search`. A search starts with Enter or the button, not at each letter. The line with the number is a status region, so it is read after each search, and "No result" is read once. With a keyboard the focus stays in the field. On a touch screen it goes to the line with the number, so the keyboard closes and the results show. Each kind is a heading, and each result is a heading with one link to the item. The extract has the direction of its own text (`dir="auto"`).

The extract is made for the rows of the answer only, from the stored HTML, in pieces of 1,000 signs until the first one with a match: 2 ms for a text of 900 characters, 9 ms at the end of a text of 50,000. It has 240 signs at most, and a cut is never inside a sign. The first match is at most 100 signs after its start (50 after Chinese, Japanese or Korean, whose signs are wide), so the lines of the page show it. A long text gets a simple extract when time is short: its start. The server sends it as parts, `{ text, match }`. No HTML of a member goes through it.

A clickable prototype with the components of the application, and pictures at 360 and 1280 px, light and dark, were made for the review of this design. No page is wider than its window.

## 7. The API

| Route                                                 | Abilities                                                      |
| ----------------------------------------------------- | -------------------------------------------------------------- |
| `GET /api/v1/communities/{community}/search/posts`    | `posts:read`                                                   |
| `GET /api/v1/communities/{community}/search/pages`    | `pages:read`                                                   |
| `GET /api/v1/communities/{community}/search/comments` | `posts:read`, `pages:read`, `events:read` and `resources:read` |
| `GET /api/v1/communities/{community}/members?query=`  | As today: the same search of members, now without accents      |

1. Parameters: `query`, `limit` (20, at most 50) and `offset`. An empty question, or one without a word, is a 422, and so is a search that the server stops after 2 seconds. `offset` ends at 500.
2. The answer has `data` and the usual `metadata.pagination`, whose `totalCount` is at most 500, `metadata.isCapped`, and `metadata.isComplete`: false while the search still reads older texts.
3. A result has the cuid, the type, the address, the title (`title`, and in parts in `title_parts`), the extract in parts, the author, the date, the space, and the item of a comment (`is_deleted`: "On a deleted post"). It has no text in full: the route of the item gives it.
4. For a free lesson of a closed space, the space has the fields of the free previews (`PreviewAccess`).
5. **No new ability**: a token finds only what it can read. The route of the comments needs its four abilities together. The middleware `ability` passes with any of its names, so the route has it four times, once for each ability. A test calls the route with each token that misses one of the four: 403.
6. A person who is not a member gets 403, as at the member list, also when the community has public spaces.
7. **One budget, `searches`: 30 a minute for each account**, for the page and the API together. An answer of the page counts as one, with its four kinds. Over it: 429.
8. The page uses the same classes as the routes, and "Load more" calls the routes.
9. Every answer leaves at the next step of 100 ms (section 2, point 6), in one place for the page and the routes. The page asks for its kinds in one request, so it waits once.

A route for each kind keeps the abilities on the route, as everywhere in `routes/api.php`. The members have one search, not two ([ADR 0056](../../adr/0056-the-member-directory-every-member-reads-the-member-list.md), point 14).

## 8. The members

`users.name_words` holds the words of the username and of the name, made by `SearchText`, with a GIN index. `CommunityMemberQuery` reads it in place of the three `LIKE` of today. So the directory, the member fields, the mentions and the search find "Søren" with `soren`, all at once. It still reads the username and the name only.

A list of names helps while a person types, so four rules of section 4 differ: one letter is enough, a plural "s" stays, quotes mean nothing, and the short word beside an apostrophe counts in the question, because it is a part of the name. In the search of texts, that word stays left out.

| Question in a list of names | Who it finds                                |
| --------------------------- | ------------------------------------------- |
| `d'angelo`                  | "D'Angelo", "Dangelo". Not "Angelo Rossi"   |
| `dangelo`, `angelo`         | "D'Angelo"                                  |
| `d'a`                       | "D'Angelo". Not "Ada Rossi"                 |
| `o'd`                       | "O'Donnell". Not "O'Brien" or "Olive Rossi" |
| `obrien`, `O'Brien`         | "O'Brien", "Obrien"                         |

`CreateNewUser` and `UpdateUserProfileInformation` write it with the name or the username, in the same write: the model `User` makes the words when one of the two changes, so the seeders and every later writer do too. A test changes each of the two and finds the person by the new one only. `search:build` fills the accounts that exist, each hour, in 10 seconds for 100,000. `users.name_words_version` tells it which accounts still need their words, and its row `members` in `search_builds` tells the lists when all of them are done (3.3). Until then `CommunityMemberQuery` keeps the search of today, so a person without words is still found by the name as it is written.

A text without a word (`%`) finds nobody, and the list says it as for any other word: "No member found".

In a community of 50,000 members, on an instance with 100,000 accounts, the search of before took 178 to 434 ms for the number and the first 20 (the median of 9 runs, load average 7 to 8 on 24 processors). From the words, in the same run:

| Question    | People found           | Before        | From the words |
| ----------- | ---------------------- | ------------- | -------------- |
| `zzz`       | 0                      | 229 to 333 ms | 2 to 4 ms      |
| `marie dup` | 200                    | 178 to 434 ms | 12 to 14 ms    |
| `person49`  | 555                    | 212 to 305 ms | 12 to 23 ms    |
| `dupont`    | 2,002                  | 198 to 253 ms | 14 to 22 ms    |
| `a`         | 5,000                  | 229 to 258 ms | 24 to 29 ms    |
| `søren`     | 5,000                  | 184 to 396 ms | 24 to 38 ms    |
| `soren`     | 5,000 (before: nobody) | 190 to 320 ms | 22 to 28 ms    |
| No question | 50,002                 | 204 to 294 ms | 48 to 69 ms    |

The index alone does not give this. The query also joins the people of the community, so the database can start from the names that match; with the condition of before (`users.id in (...)`) it read every member, in more than 125 ms for one word. In a community of 22 people on the same instance, a search took 1 to 3 ms before, and takes 2 to 5 ms now. The index takes 7 MB for 100,000 accounts.

## 9. Personal data

1. The application keeps no list of questions and counts none. The statistics keep the path of a page without its question. The session keeps the last address until the next one, as for every page.
2. The question is in the address, as on the page "Members". The guide of the operator says that the log of a web server can hold addresses.
3. `search_entries` holds words of the members. It has the life of the item: same transaction, same delete. `users.name_words` has the life of the account. Neither is in an export, because the texts and the names are. The privacy policy and its template name the words in the list of the collected data, in the pull request of the slice.

## 10. What the later slices need

Nothing below changes the reach or the words. A filter by author, the events and the resources add a column; `search:build` fills it.

| Later                                      | What it adds                                                                                                                                  |
| ------------------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------- |
| Quick dialog (Ctrl or Cmd + K)             | A screen over the same routes, with a small answer for each kind and its own budget. The spaces come from the navigation that the browser has |
| Filters: space, author, date, event status | `space_id` and `written_at` are in the table. The author is a column to add. The list of spaces to choose from is the reach                   |
| All your communities                       | The reach of each one, and one query over all of them (3.2, point 6)                                                                          |
| Events and resources                       | Two values of `kind`, two columns, and their policies in `SearchReach`: a draft event is closed to most readers                               |
| Chat (#1408)                               | One value of `kind`. Its reach is the chat space. Direct messages are not in this table: they belong to no space                              |
| Public spaces for visitors                 | A reach for a person who is not signed in, and a limit for each address                                                                       |
| Lessons that open later (#1441)            | The open lessons, in `SearchReach`                                                                                                            |
| The last searches                          | In the browser only, never on the server                                                                                                      |

## 11. The slices

| Slice                             | Size | After | What it holds                                                                                                                                                                                            |
| --------------------------------- | ---- | ----- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **S1**, the words and the members | S    | -     | `SearchText` with its table of cases, `users.name_words` with its writers, `CommunityMemberQuery`, `search:build` for the accounts. Every list of members then finds a name without its accents          |
| **S2**, the index                 | M    | S1    | The table, `SearchIndex` in each writer, `search:build` for the texts with its schedule and its locks. Nothing on a screen                                                                               |
| **S3**, the reach and the API     | M    | S2    | `SearchReach`, the lists of 3.1, the extract, the three routes, the budget, the steps of 100 ms, the stop after 2 seconds, the test of 2.3, OpenAPI and Bruno, one check for each space in `closedAmong` |
| **S4**, the page                  | M    | S3    | The page with its states and stories, the way in, the history of the tab, the browser tests at 360 and 1280 px                                                                                           |

S1 and S2 can each ship alone: the members get S1 at once, and the index of S2 fills while nobody sees it. S3 has this test: 600 new texts with "category" and one old text with "cat"; the question `cat` gives the old one first. Each slice updates `roles-and-permissions.md`, `backend.md` and the state line of this design.

## 12. Hard cases

1. **An access ends between two pages of results.** "Load more" asks for the reach again. The list can then skip or repeat a result. The page keeps a result once.
2. **A result is deleted before the press.** The page of the item answers, as for any old link.
3. **The words are only in the title of a post, and the comment does not hold them.** The comment is no result: a comment is found by its own words.
4. **An answer below a deleted post** is still on its page, so it stays a result: "On a deleted post".
5. **A post that quotes a hidden member** is found by their name. The page shows the same text.
6. **A very long lesson.** PostgreSQL keeps the places of the first 16,383 words. A word after them is found, and a phrase there can be missed. A list of words has a limit of 1 MB: `SearchIndex` cuts the end of a text that is longer, and never refuses the post.
7. **A community of ten posts.** The index gives the texts. Same results.
8. **A question of one letter** finds this exact letter as a word, else every text would match.
9. **The index and the policy disagree** after a mistake in the code. The test of 2.3 is there for this. The page of the item asks its policy again in every case.
10. **A restored backup** brings the table with the items. `search:build` fills what is missing and takes away what is too much.

## 13. Decided (2026-12-29)

1. A search is about one community at a time. "All your communities" is a later slice.
2. The comments on events and resources are in the results now, before the events and the resources themselves.
3. No search in the first version for a visitor, and none for a signed-in person who is not a member of the community, also for its public spaces.
4. The title first, then the exact words, then the newest. No score.
5. Three routes and the member list of today, in place of one route for everything. Each route asks for each of its abilities by itself.
6. "Search" is in the header of each page of a community.

The way of working in short, and the other ways with the reason against each, are in [ADR 0099](../../adr/0099-a-search-reads-only-what-its-reader-can-open.md).
