# 0107. A page belongs to the account that opened it

- Status: Accepted
- Date: 2026-12-31
- Extends: [ADR 0066](0066-the-session-version-ends-the-other-sessions-of-an-account.md) and [ADR 0075](0075-live-connections-end-with-the-access.md), which end what an account has open

## Context

A browser has one sign-in for all its tabs, and a page stays open for hours. In the same browser another person can sign in, or the same person with a second account. The session cookie then belongs to the account of now, and each open page shows the account of before.

A person who presses a button acts as the account whose name and words the page shows. So the server must know which account that is.

## Decision

1. **Each request of a page names the account of the page,** in the header `X-Knowii-Account`: the `cuid` that the page shows. The client of the API, the visits and the forms of Inertia, axios and the sign-in of the live connection send it. A page of a visitor names nobody.
2. **The server carries the request out for this account only.** `AnswerOnlyTheAccountOfThePage` is in the groups `web` and `api`. It comes right after the end of an outdated session, and before the sign-in check, the limits and the items of the route, so a refusal uses up no try and says nothing about an item. It holds for reads too: a page never mixes what two people may see.
3. **A page of another account gets a 401.** For the page, its own account is not signed in any more, so what each part does at the end of a sign-in is right here too: a live room says that the person is out, a chat and a form keep the typed words. `metadata.signed_in_as` holds the name of the account of the session, which this browser can read on every page.
4. **When nobody is signed in,** a page of an account gets a 401 from the whole API, also for what visitors read, for a part of a page that visitors read, and for a load that no person asked for (point 5). The other addresses keep their own sign-in check: the sign-out and the way to the sign-in go on.
5. **A visit to a whole page is a link to it.** Its answer is the address (409 with `X-Inertia-Location`): the browser loads it in full, as a page of the account of now. A load that no person asked for (`X-Knowii-Background`, every `async` visit) gets the 401 instead: it never takes a page with typed words away.
6. **A request without the header goes on as before:** a page from before an update, a link, a download and a file that the browser asks for by itself, and a client with a token. Each of them is for the account of the request. The header gives no right, and its absence neither.
7. **The person reads it in one message that stays:** "This browser is signed in with another account now: Cem", that nothing goes out any more, and one link that leads on. The page and its words stay until they press it. The message shows once for the loads of the page itself, and again for each press, in the place of the message that the refused action has of its own. It goes when the server answers for the account of the page again, or when another page opens: a question about typed words can keep the person here, and the way on stays. "Sign in" leads back to this page for the person who presses it, and for no other sign-in of this browser.
8. **The page finds out by itself** when it comes back into view: the bell asks for its count then (`NotificationsProvider`), and nothing more is sent for this. The page closes its live connection then, with its channels and its presence. It opens the connection again at the first answer for its own account, and reads what it missed. A live channel that got a 401 waits for this answer too.
9. **Nothing new can forget it.** `PageAccountTest` asks every route that has a session for the refusal. `page-account.spec.ts` reads the source of the front end: a request goes through one of the ways of point 1, or stands in a short list with its reason.

## Consequences

1. Sign-in, sign-out and two-factor authentication need no rule of their own: the page before them is a page of a visitor, or has the account of the session.
2. A live connection that was open before ends when its account signs out or when its sessions are ended (ADR 0075). When a session only runs out, the page closes it at the first refusal (point 8). Its messages hold identifiers only, and each read after them has the rule of this decision.
3. An account that was deleted, or whose sessions ended, is the case of point 4.
4. On an address of the instance that hides itself (`HideInstanceRoutes`), the refusal is the 404 that everybody else reads.
5. New code calls the API through `apiRequest()` or its client, and never through `fetch` alone.

## Alternatives considered

1. Tell the other tabs at a sign-in through the storage of the browser: a tab can miss it, and the server must refuse in any case.
2. A session for each tab: a link in a new tab would ask for a sign-in.
3. Load every open page again at once: the typed words would go.
4. A status of its own, 409 or 412: each part of the front end would need a second way for the same end of a sign-in.
5. A page of a visitor names "nobody": the answer to a sign-in, and each page in the middle of one, would be refused. A visitor has no rights to act with, and after a sign-in the page acts for the person who just signed in.
6. A new address "who am I": each page would ask it beside its real requests, and the answer can be old a moment later.
