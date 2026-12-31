# 0102. A request writes in the session only what it changed

- Status: Accepted
- Date: 2026-12-31
- Pull request: #2035

## Context

A page sends several requests at the same moment. Each request reads the session at its start and writes it at its end. The store of the framework writes the whole session, so the request that ends last puts back every value that it read at its start. What another request wrote meanwhile is gone.

People saw this. A link of an invitation, opened directly after a sign-in, said "This invite link does not work" in 3 of 15 tries. The link was right: a request of the page before had ended later, and had written its older copy. The same can happen to the address after a sign-in, a step of a sign-in, and a message for the next page.

The framework has a lock for a session (`Route::block()`). It keeps the second request waiting until the first one ends, and it is set for each route.

## Decision

1. **With the driver `database`, a request writes only the values that it changed.** At its end it locks the row of the session, reads the session of that moment, puts its own changes on it, and writes it. The row is locked for the write only, never while a request runs.
2. For a value that two requests changed, the last one to write wins. A request removes only the value that it read, so it never removes a newer one.
3. A message for the next page (`flash()`, `keep()`, `reflash()`, the errors and the old input of a form) is always a change, also when its words are the same as before.
4. **A session that ended is not made again.** A request whose sign-in ended meanwhile writes nothing. A session whose time ends while a request runs stays for that request.
5. A new session id (a sign-in, a sign-out) is a session of its own, and its first request writes all of it.
6. The other drivers stay as the framework has them. `database` is the documented driver (`SELF_HOSTING.md`).
7. **An answer never takes the place of a session that the browser got meanwhile.** A sign-in, a sign-out, a new password and the end of a session give the browser a new id. The row of the id of before stays for a minute, with the word `replaced` and nothing of the person. A request that finds this row, or no row where it read one, writes nothing. Its answer sends no session cookie and no `XSRF-TOKEN`, and does not touch the cookie of "Remember me". So the cookies of the new session stay, whichever answer comes last. Every other answer sends the cookies: the request that made the new id, a first visit, a session whose time is over, and an id that the database does not know.
8. **A change that ends the other sessions of the account writes its own session in the same transaction** ([ADR 0066](0066-the-session-version-ends-the-other-sessions-of-an-account.md)). Another request of this browser finds both or none. Before a request ends a session of an earlier version, it reads the stored session again: when this browser made the change, its session goes on.
9. The row of a session names the account of the guard `web`, so it names nobody after a sign-out or the deletion of the account.
10. **A browser that has the cookies of its session does not get them with every answer.** An answer can be written before a sign-in and arrive after it, and the server cannot take it back. So a request that brought the id and the `XSRF-TOKEN` of its session gets them again only when a twelfth of the lifetime passed since the last time (10 minutes of 2 hours). The session keeps that moment (`knowii.cookies_sent_at`). For a person who does nothing, the cookies then end up to this time before the session.
11. **A session with a sign-in has a cookie with a name of its own**: the name of `SESSION_COOKIE` with `_account` at its end, so both names have the same prefix (`SharedSessions::accountCookie()`). The server reads that one first, and an answer writes the name that its session has at its end. So the answer to a visitor never writes the cookie of a sign-in, whichever answer comes last. A session at a step of a sign-in (before the second factor, or while the person is at the provider) has this name too. The answer to a sign-in or a sign-out writes the new name and takes the other one away. A browser that gets both, from the answer to another tab, loses the one that its session does not have with its next answer. This holds for `SESSION_DRIVER=database`, the only driver of the guide: with another one, the framework writes one cookie, the one of `SESSION_COOKIE`. The version before this rule does not know the second name: an update stops it before the new one starts, as the guide does.
12. When a browser sends both names, the session of the person takes the link of an invitation from the one of the visitor: the person opened it in another tab while they signed in.
13. A session with a sign-in that comes with the name of a visitor goes on, and its next answer gives it the other name. So nobody signs in again because of the two names.

## Consequences

1. No page has to know which other requests run. A new value of the session needs nothing.
2. Each web request makes one more query, and two at a first visit, in one short transaction. No difference in time was measured with 20 requests of one session at once.
3. Two requests that both count a value up at the same moment still lose one step, as before. A count belongs in a table.
4. The store notes the methods of the framework that change the session. `SharedSessionsTest` has the list of these methods, and fails when an update of the framework brings a new one.
5. Two first visits of one browser at the same moment each start a session, and the last answer wins: what the other one held (a page to go to, a message) is gone. A sign-in stays (point 11). `XSRF-TOKEN` has one name for both, so the slower answer still changes it, until the next answer to the person brings the right one. The check of a form asks for it only when the browser does not say where the request comes from (`Sec-Fetch-Site`).

## Alternatives considered

1. `Route::block()` for each route: a slow request keeps the whole page waiting, and a route without it brings the fault back.
2. A repair of the page of an invite link only: every other value of the session keeps the fault.
3. One row for each value: a new table and a new driver, for a gain that nobody needs.
