# Locked spaces: the release test

The release test of the [locked spaces design](design.md), section 6.6, point 4. It belongs to each screen slice: a slice is done when the automated part is green, the keyboard script works without a pointer, and a person did the manual part. This file covers slice 2, the lock page, and slice 3, the navigation entry with the marks of #1579 (#1421, [ADR 0082](../../adr/0082-a-space-for-access-groups-can-show-locked.md)). Slice 4 (the editor) adds its steps here.

Pass: no automated violation, and every step of the keyboard script works without a pointer.

## 1. Automated: axe in the Vitest specs, and the answers of the server

`npm run test:all` runs them. Each spec runs `axe-core` on the rendered screen and expects no violation. Two rules are off, by name: `color-contrast` (jsdom computes no colors: the contrast is checked in the browser) and `region` (a spec renders a part of a page, without the landmarks of the layout).

| Screen              | Spec                                                                            | States that the check covers                                                                                                                                                                           |
| ------------------- | ------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| The lock screen     | `apps/knowii/src/Components/Spaces/LockScreen.spec.tsx`                         | A full lock screen (a title that differs from the name, an image, a text, three ways in, one of them without an http or https address); an empty one; a text and no way in                             |
| The lock page       | `apps/knowii/src/Pages/Spaces/Locked.spec.tsx`                                  | The page in the community shell, for a member; the channels that it joins (the community and the member, never the space)                                                                              |
| The navigation      | `apps/knowii/src/Components/Spaces/SpaceNavigation.spec.tsx`                    | A navigation with every kind of entry: a locked space (the current one), a locked link space, a public space with its globe, a chat space with a count, a space with the new content dot, a link space |
| The new content dot | `apps/knowii/src/Components/ui/NewDot.stories.tsx` (through `stories.spec.tsx`) | The dot alone, in the row of a link, in the current row                                                                                                                                                |

Pest checks what the server answers: `tests/Feature/LockedSpacesTest.php` holds every page under a locked space for a member, with an item that exists, an item that does not, and an item of another space; the props; the production environment. For slice 3 it holds the navigation of every community page, `GET .../space-groups?include=locked`, and every read of a member that must stay without the locked space (section 5 of the design).

## 2. The keyboard script

Do it with the keyboard only, in a desktop browser, signed in as a member of a community who is outside the access groups of a space that its managers show locked, with a lock screen that has a text, an image and two ways in. Steps 1 to 7 start from the address of the space, typed in the address bar; steps 8 to 11 start from the navigation (slice 3). After each step, the focus must be visible.

Until slice 4 brings the editor, write the lock screen and turn the switch on with `PUT .../spaces/{lockedSpace}/lock-screen`: the Bruno request `documentation/api/Spaces - Lock screen - Replace.bru`, with a token of the owner. Step 7 sends it again with `show_locked: true` and no other field.

| Step | Keys                                                                                                 | What must happen                                                                                                                                                                              |
| ---- | ---------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1    | Type the address of the space, Enter                                                                 | The lock page opens. The title of the tab is "<name of the space> - <name of the community>". The heading of level 1 is the title of the lock screen                                          |
| 2    | Tab through the page                                                                                 | The focus goes through the header, the navigation of the community, the links of the text, then each way in, in their order. No button, no field, no "Join"                                   |
| 3    | Tab to the first way in, Enter                                                                       | The address of the way in opens in a new tab. The page of the lock screen stays in its tab                                                                                                    |
| 4    | Type the address of a post of the space (one that exists, then one that does not), Enter             | The same lock page, with nothing of the post                                                                                                                                                  |
| 5    | Keep the page open. In another browser, as the owner, add the member to an access group of the space | Without a key, the page becomes the space with its content                                                                                                                                    |
| 6    | As the owner, remove the member from the group                                                       | Without a key, the page becomes the lock page again                                                                                                                                           |
| 7    | As the owner, write a lock screen with no text and no way in                                         | After a reload, the page says "This space is open to some members only." and "Ask the team of the community how to get access."; Tab reaches "the team of the community", Enter opens "About" |
| 8    | Open the home of the community. Tab through the navigation                                           | The locked space is in its place in the order of the managers, with its emoji, its name and a lock at the end: no dot, no number. The spaces that the member reads show no lock               |
| 9    | Tab to the locked space, Enter                                                                       | The lock page opens; its entry in the navigation is the current one                                                                                                                           |
| 10   | As the owner, turn the switch off (`show_locked: false`)                                             | Without a key, the space leaves the navigation                                                                                                                                                |
| 11   | On a phone width (360 px), open the "Spaces" drawer, Tab to the locked space, Enter                  | The drawer closes and the lock page opens                                                                                                                                                     |

## 3. What a person still does

A script cannot do these. Do them before the release of a slice, and write the result in the pull request.

1. NVDA with a desktop browser. The lock page: one heading of level 1, the line "Locked: you do not have access to this space." read as text, the image with its description (or skipped when it is decorative), "Ways in" as a heading of level 2, "list, 2 items", each way in as a link with its name and "(opens in a new tab)", then its short text.
2. VoiceOver on a phone (Safari). The same page. A swipe reaches every link in the order of the page; each link of a way in is 44 px high.
3. Forced colors (the contrast themes of Windows). The lock line keeps its icon and its words, each way in keeps its border and its focus ring.
4. 400% zoom at a width of 1280 px (the same as 320 px), and 360 px and 1920 px: one column, the image at the full width, the ways in one under the other, no sideways scroll, no text cut (a long name of a way in wraps).
5. Both themes: the text, the links and the lock line keep their contrast.
6. The navigation with NVDA: the locked space is read as "<name>, locked, link"; a public space as "<name>, visitors can read this, link" (for a member only); a space with new content as "<name>, New content, link". The tooltip of the dot ("New since your last visit") and of the globe ("Visitors can read this") show on a pointer hover.
7. The navigation in forced colors: the lock, the globe and the new content dot keep their shape (the dot is a filled circle in the color of the text). In both themes the dot is a solid accent circle (`secondary-text`) with a ring in the color of the page, also on the current row and on a hover. Its fill has 3:1 or more against every surface of both themes, and against a row under the pointer or current (`contrast.spec.ts` checks it from the tokens); measure it once in the browser on the sidebar and in the drawer.
8. The navigation at 360 px: each entry, the locked ones too, is 44 px high or more (Front-end rule 9). Write the result: the entries of the navigation share their look with the other menus, which point 3 of #1579 changes.
