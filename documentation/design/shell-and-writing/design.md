# The way home, the menus, the footer and the writing fields (2026-12-29)

Status: Accepted (2026-12-29); every slice built (S1 and S2, W1 to W3). Tracking issues: #1580 (the menus, the names, the footer), #1581 (the writing fields).

A member is one press away from their start page, on every page. A menu holds one kind of thing. A page has one name. A person who writes sees the text, the button and who reads it, also with the keyboard of a phone open.

Every text between quotes is a word of the screen. "A phone" is a window under 960 px (`md`).

## 1. The way home and the menus (#1580)

1. **The way home.** For a member, the mark at the start of the header is the link to the start page, `/dashboard`, inside the application. On a phone it shows the mark with the word "Home", and on the start page itself with the name of the site. From 960 px it shows the logo. It is the first link of the navigation "Main", directly after "Skip to content". A visitor keeps the logo to `/`.
2. **The path under the header.** On a phone a member does not see its first step "Home": the header has it. Two other steps then fit in the line. A longer path shows its last step, after "Show the full path", which stands for the ones before. A path that holds only the title of the page goes away there. From 960 px the path is complete, and the page actions stand together at the end of the bar.
3. **The user menu** has everything about the person, in three groups. First "Notifications", "Your events", "Your programs" (for a person who started one) and "Your reports". Then "Account settings", "Notification settings", "Use the dark theme" and "Help". Then "Log out". A visitor keeps the button of the theme in the header.
4. **The bars icon** opens the spaces of a community, and nothing else.
5. **The header has room for one more control.** "Home" and at most three controls fit in one row at 320 px. "Search" of a community (#123) is the third one, before the bell. With large text, the word "Home" makes room first; a control that still has no room goes to a second row, and the page never gets wider than the window.
6. **A person without a verified address** sees only what opens for them: the mark and "Home" lead to `/`, there is no bell, the theme stays in the header, and the user menu has "Account settings", "Help" and "Log out".
7. **The footer.** The full footer, with the newsletter form, is on `/` only. Every other page has a compact one: "Help", the links of the instance, "Contact us", the legal pages, "Report content" for who needs it, "Source code", and the line of the publisher. A chat space on a phone has it behind "About this space"; an open conversation on a phone has none, the page of all conversations has it.
8. **The start page** is "Home" in the header, in the path, in the tab and in its title. "Your communities" stands above "Your programs". On a phone a community is a row of 56 px with its name, on a wide screen a card about 110 px high with two lines of its description. The search and the filter show from 12 communities.
9. **"Help"** is a page of the application, `/help`, for everybody: a visitor, a person without a verified address, a person without a shared community, a member and an owner read other parts of it, and each link opens for its reader. It is two presses away from every page. It names no community and says nothing about prices or plans. It needs no setting.
10. **The names.** "Account settings" and "Notification settings" are two tabs. "API tokens" is the last part of the account page. The addresses stay. The tab of the browser names the page or the item, its space and its community, and the day and hour of an event, an import and a report, so that two pages do not share one. Two posts with the same title in one space still do, and the views of one page ("Past" of "Your events").
11. **The form of the profile** asks before a link, "Log out" or a reload loses its changes. It also asks while the save is on its way, because the server can refuse it. Nothing asks about a password or a code: they are not words to keep.
12. **The contact page and the legal pages** show the header of a member to a member.

This changes three designs: "Your programs" is in the user menu, not in the main menu ([programs](../programs/design.md)); "Notifications" takes the place of "Catch up" in the user menu, and the card stays ([notifications](../notifications/design.md)); the start page says "Your communities" ([onboarding](../onboarding/design.md)).

### The words

| Place                 | Menu, path, tab and title                                                        |
| --------------------- | -------------------------------------------------------------------------------- |
| `/dashboard`          | Home                                                                             |
| `/user/profile`       | Account settings                                                                 |
| `/user/notifications` | Notification settings                                                            |
| `/notifications`      | Notifications                                                                    |
| `/user/api-tokens`    | API tokens                                                                       |
| `/events`             | Your events                                                                      |
| `/programs`           | Your programs                                                                    |
| `/user/reports`       | Your reports                                                                     |
| `/contact`            | Contact us                                                                       |
| `/help`               | Help                                                                             |
| `/`                   | The tab has the name of the site alone; the path of a visitor starts with "Home" |

## 2. The writing fields (#1581)

1. The text of a field has the font and the size of the published text, at least 16 px.
2. No line of code marks stands under a field. "Formatting help" opens a table: what you type, what people read.
3. Every field has a visible label. The message field of a chat has its label for screen readers, and a placeholder.
4. In little room (a field under 36rem wide, or a window under 30rem high), the tabs and the tools fold behind one button. The text and its send button are both in the window while the keyboard of the phone is open.
5. The buttons of a dialog stand in one row on a phone, when their words fit.
6. One Enter is a new line for the readers. An older text changes when it is made again for another reason.
7. Ctrl+Enter or Cmd+Enter presses the send button of a comment, a reply, an edit, a post, a page and a first direct message. The chat keeps its keys. The form of an event, the one of a resource and the lock screen have no such key.
8. A send button that is off says what is missing, once the person wrote something. An image or a video that waits in the box is missing too.
9. "Cancel" asks before it loses a changed reply or edit, and so does Escape. Escape closes one thing at a time.
10. One sentence at the field says who can read a new text. It follows the space while a person writes, and a screen reader hears a change once. It names no access group. A reply and an edit of a comment have it only where people outside the community read, and once their comment is deleted and the words go out as a new comment. An empty message field of a chat says it with its own words, and only a public chat has the line too.

### Who reads

| Where                                            | The sentence                                                                                     |
| ------------------------------------------------ | ------------------------------------------------------------------------------------------------ |
| A personal community                             | Only you can read this.                                                                          |
| A space for every member                         | Every member of Garden can read this. (In an open community: "…, and anyone can join.")          |
| A space for access groups                        | Only members with access to this space can read this.                                            |
| A free page or lesson of such a space            | Every member of Garden can read this page. (Or: "this lesson")                                   |
| A comment of a lesson whose quiz has a pass mark | Only the team and members who answered the quiz can read this.                                   |
| A public space                                   | Anyone on the internet can read this, with your name.                                            |
| An event of a public space with another host     | Anyone on the internet can read this.                                                            |
| A public chat                                    | Anyone with an account can read this, not only members.                                          |
| A draft of an event                              | The same sentence after "Once published, …"                                                      |
| The empty field of a chat                        | Write a note to yourself / Write to all members / Write to members with access / Write a message |

## 3. Rules for later screens

| #   | Rule                                                                                                                                     | Test                                      |
| --- | ---------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------- |
| 1   | A page has one name: menu, path, tab and title use the same word                                                                         | `page-names.spec.ts`                      |
| 2   | The header has "Home" and at most three controls for a member. A new entry goes in the user menu or in the drawer of the community       | `AppLayout.spec.tsx`                      |
| 3   | The bars icon means "the spaces of this community"                                                                                       | `AppLayout.spec.tsx`                      |
| 4   | The full footer is on `/` only                                                                                                           | `Footer.spec.tsx`                         |
| 5   | The compact footer always has "Help" and "Source code"; "Contact us" with a contact address                                              | `footer-links.spec.ts`, `Footer.spec.tsx` |
| 6   | From each page of a member, "Home" is the first control after "Skip to content"                                                          | `AppLayout.spec.tsx`                      |
| 7   | A link never loses the words of a form with room for a text in silence: the page asks, or the words are there when the person comes back | `leave-with-words.spec.ts`                |

## 4. The slices

| Slice | What                                                            | State |
| ----- | --------------------------------------------------------------- | ----- |
| S1    | The way home, the user menu, the compact footer, the start page | Built |
| W1    | The field: font, help, the fold on a phone, labels, one Enter   | Built |
| W2    | Ctrl+Enter                                                      | Built |
| S2    | "Help", the names of the pages of the account                   | Built |
| W3    | Who reads                                                       | Built |

## 5. Not part of this design

1. A list of all communities in the header: "Home" and one row are the same two presses.
2. A number of unread items for each community: #1583 is about what is new.
3. A bar at the bottom of a phone, or a header that stays while the page scrolls: they take room from the chat and from the keyboard.
4. A setting for an own help page: an instance has the links of its footer.
