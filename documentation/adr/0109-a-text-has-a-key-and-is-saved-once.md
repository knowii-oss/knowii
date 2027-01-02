# 0109. A text has a key, and is saved once

- Status: Accepted
- Date: 2027-01-02
- Issue: [#1981](https://github.com/knowii-oss/knowii/issues/1981)

## Context

A person sends a text, and the answer does not come: the network broke, or the server was slow. The page cannot know whether the text is saved. It keeps the words, and the person presses again.

The server must then know whether a request is a new text or a second try of the same one. The words alone do not tell it: a person can write "Thanks" two times and mean it.

## Decision

1. **Each new text has a key,** in the header `Idempotency-Key`. It holds for a post, a comment, a chat message (also in a live room), a direct message and a resource, on the web and in the API. The page makes the key and sends the same one with each try. The header is optional: without it, each request is a new text.
2. **A second try gives the first result.** The same key of the same person, with the same words in the same place, gets the item of the first try, as it is now, with the status 201. Nothing is saved again, and nobody is told again.
3. **The same key for something else gets a 409.** The text has other words or goes to another place, or what the first try saved is gone. `metadata.saved_cuid` names the first item when the person can read it in this place. The page shows that item, keeps the words of now, and sends them with a new key at the next press.
4. **A second try has the rules of a first one:** the sign-in, the limits, the validation and the rights come before the key. A key gives no right, and the key of one person says nothing about the one of another person.
5. **The keys are in a table, `sent_texts`, and not in the cache.** The line of a key is written in the transaction that saves the text, so both are there or none. A try that failed leaves its key free. Of two tries at the same moment, the second one waits for the end of the first one.
6. **A line holds no words:** a code (HMAC) of the key, a code of the text with its place, the `cuid` of the item and the time. A key counts for 24 hours, and `retention:prune` deletes its line each day. The line goes with the account.
7. **The page ends a key when it knows the result:** the text is saved, or the answer is a 409. After every other answer the key stays, also when the person changes a word. A person who empties the field, or discards the text, writes another text after that, with another key. It lives in the same place as its text, so a post that the browser keeps has its key after a reload.
8. **One place on each side.** `App\Support\TextKey` on the server, `apiTextRequest()` on the page. A new route that saves a text of a person takes a `TextKey`, and `TextKeyTest` has the list of these routes.

## Consequences

1. A text with a key costs one more statement, and a second try one more read.
2. A client of the API can send a request again after a lost answer, when it sends the key.
3. A changed word after a lost answer asks the person for one more press. In return, a second text never comes by itself.
4. What follows a new text (live updates, notifications, jobs) stands behind `wasRecentlyCreated` in its action.

## Alternatives considered

1. The cache: it can be empty or away, and it is not in the transaction of the text. A key could be there without its text, or a text without its key.
2. Compare the words with the last texts of the person: two equal texts can both be meant, and a changed word would make a second text.
3. The key as a column of each item: five tables and five rules, and the key would stay as long as the item.
4. Keep the whole answer and send it again: it would hold the words, and it could show what the person may not read any more.
5. A middleware for all the writes: it would not be in the transaction of the action. A save of an existing item gives the same result two times already.
