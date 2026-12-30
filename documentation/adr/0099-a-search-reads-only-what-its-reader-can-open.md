# 0099. A search reads only what its reader can open, from one table of words

- Status: Accepted. The words, the search of the members, the index of the texts, the routes of the search and its page are built
- Date: 2026-12-29
- Issue: #123
- Design: [Search of a community](../design/search/design.md)
- Amends: [0056](0056-the-member-directory-every-member-reads-the-member-list.md) (point 14: the search of the members reads words, without their accents)

## Context

The members need one search over posts, comments, lessons, pages and people. Each kind has its own reading rule, and a rule can change at any moment: a group, a free preview, a quiz. The members of one community write in several languages, often in one text. PostgreSQL is the only database ([ADR 0008](0008-postgresql-only.md)).

## Decision

1. `SearchReach` asks the policies what the reader opens, before the search. The reach names what is open, never what is closed. The query reads rows inside this reach only. Results, numbers and extracts come from these rows.
2. The table `search_entries` holds the words of each item, and no access. The item and its entry change in one transaction. `search:build` makes what is missing or old, and takes away what is too much, in small parts that can stop and go on. The item is the only foreign key of an entry: the community, the space and the lesson are plain columns, because an item goes with each of them.
3. `SearchText` makes the words of a text and of a question, with the same rules for every language. No dictionary and no extension of PostgreSQL. The names of the members use it too.
4. The order is: all the words in the title, the exact words, the newest. Each kind gives at most 500 results, and says "500+" when there are more.
5. An answer leaves at the next step of 100 ms, the same for each kind and each reader.
6. The search is for the members of the community. A token searches a kind with the abilities that read this kind, all of them.

## Consequences

1. A new kind in the search needs its line in `SearchReach` and in `SearchReadsWhatThePageShowsTest`.
2. A new writer of a text calls `SearchIndex`, and a new writer of a name writes `users.name_words`.
3. A change of an access needs no work on the index. Each question pays for the reach.
4. The lock of the item is the only one that a write of its words needs. An edit or a delete of a text waits at most for the end of the part of the build that holds this text. Code that moves an item to another space, or an event or a resource with comments, writes their entries again.
5. The search does not know the forms of a word ("ran", "run").
6. The table takes about as much space as the texts.

## Alternatives considered

1. A search server beside the application: one more service for each instance, and a copy of the content to keep right.
2. A column of words on `posts`, `comments` and `pages`: every feed and every small write gets heavier.
3. The access in the index: each change of a group, a space or a quiz writes many rows, and a late one is wrong.
4. Search first, then ask the policy for each result: the numbers and the parts of the list are then wrong.
5. One dictionary for each language: no text says its language, and one text can have two.
6. Parts inside a word (`pg_trgm`): an extension, and "art" then finds "start".
7. The extension `btree_gin` for the community and the kind: one more word in the list does the same without it, and in our measure a rare word took 206 ms in place of 4 ms.
8. A score for the order: nobody can explain it, and it counts the words of texts that the reader does not open.
