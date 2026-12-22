# Onboarding of new members: the release test

The release test of the [onboarding design](design.md), section 6.6, point 5. It belongs to each screen slice: a slice is done when the automated part is green, the keyboard script works without a pointer, and a person did the manual part. This file covers slice O5, the setting "New members" (#1398, [ADR 0083](../../adr/0083-new-members-get-marked-access-groups-and-a-landing-space.md)). Slice O6 adds the "Getting started" card.

Pass: no automated violation, and every step of the keyboard script works without a pointer.

## 1. Automated: axe in the Vitest specs, and the answers of the server

`npm run test:all` runs them. Each spec runs `axe-core` on the rendered screen and expects no violation. Two rules are off in the specs of the screens, by name: `color-contrast` (jsdom computes no colors: the contrast is checked in the browser) and `region` (a spec renders a part of a page, without the landmarks of the layout).

| Screen                    | Spec                                                                             | States that the check covers                                                                                                                                                                                              |
| ------------------------- | -------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| The setting "New members" | `apps/knowii/src/Components/Communities/NewMembersSetting.spec.tsx`              | Loading; a failed load; the stored setting with a group that a rule feeds; no access group; the open list of the spaces; the warning, with and without the sentence about a rule; saved; a refused group; a refused space |
| The access groups         | `apps/knowii/src/Components/Communities/AccessGroupsManager.spec.tsx`            | A marked group beside another one; the rule editor of a marked group                                                                                                                                                      |
| The note in a form        | `apps/knowii/src/Components/ui/Callout.stories.tsx` (through `stories.spec.tsx`) | Neutral; warning; with a title; a note that describes a field; a long text                                                                                                                                                |

`apps/knowii/src/Pages/Communities/Settings.spec.tsx` holds the place of the section, who gets it, and that each of the two sections follows a save in the other. Pest checks what the server answers: `tests/Feature/OnboardingSettingTest.php` holds the setting, its refusals and who gets the section.

## 2. The keyboard script

Do it with the keyboard only, in a desktop browser, signed in as the owner of a shared community with a space for the members, a space for access groups, and two access groups, "Free tier" and "Paid members". "Free tier" opens the space for access groups. Open the settings of the community. After each step, the focus must be visible. Steps 8 and 9 need a community that may use entitlement rules.

| Step | Keys                                                                                                              | What must happen                                                                                                                                                                                                                        |
| ---- | ----------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1    | Tab through "Who can join" to the section "New members"                                                           | The focus goes to the first checkbox of the access groups, then the next ones, the select "Landing space", "Save"                                                                                                                       |
| 2    | On "Landing space", Space; type the first letters of the space for access groups; Enter                           | The list opens with "The community home" first, then each space with its space group in brackets, and no link space. The space is chosen and the focus is on the select. The warning "Some new members cannot read this space..." shows |
| 3    | Shift+Tab to "Free tier", Space                                                                                   | The checkbox is checked and the warning goes away                                                                                                                                                                                       |
| 4    | Tab to a link of the page or of the header, Enter                                                                 | "Discard your changes?" opens with the focus on "Keep editing". Enter keeps the page and the two choices                                                                                                                                |
| 5    | Tab to "Save", Enter                                                                                              | "Save" is busy and keeps the focus, then "Saved" shows under it                                                                                                                                                                         |
| 6    | Tab to the section "Access groups"                                                                                | "Free tier" shows "Every new member" under its name, without a reload; "Paid members" does not                                                                                                                                          |
| 7    | Reload the page. Tab to a link, Enter                                                                             | The two choices are there. The page is left without a question                                                                                                                                                                          |
| 8    | In the section "Access groups", Tab to "Entitlement rules of Free tier", Enter                                    | The rule editor opens with the focus in its field. Under it: "Every new member gets this group. With an entitlement rule, new members no longer get it from the setting "New members"."                                                 |
| 9    | Type a key, Tab to "Save", Enter. Shift+Tab back to "New members"                                                 | "Every new member" is gone. In "New members", "Free tier" is not checked, Tab does not stop on it, and its line says "An entitlement rule feeds this group: new members do not get it from here."                                       |
| 10   | Check "Paid members". In another browser, as an admin, delete that group. In the first browser, change the select | Without a key, "Paid members" leaves the list, and the choice of the select stays                                                                                                                                                       |

A known behavior of the select: Enter on the closed select saves the form, as in the other forms. Space and the arrow keys open its list.

## 3. What a person still does

A script cannot do these. Do them before the release of a slice, and write the result in the pull request.

1. NVDA with a desktop browser: the section is read as a region "New members"; the checkboxes as the group "Access groups for every new member" with its hint; a group that a rule feeds as "unavailable" with its reason (in browse mode, as Tab does not stop on it); the warning when a choice brings it; "Saved" after a save; the refusal of a group when it shows.
2. VoiceOver on a phone (Safari): a swipe reaches each checkbox, the reason of a disabled one, the select, the warning and "Save" in the order of the page. Each checkbox with its label is 44 px high.
3. 360 px and 1920 px, and 400% zoom at a width of 1280 px: one column, no sideways scroll; a long name of a group wraps; a long name of a space is cut in the closed select and is complete in the list.
4. Both themes: the text of the warning, the disabled checkbox with its reason, and the errors keep their contrast.
5. Forced colors (a light and a dark contrast theme of Windows): the border of the warning, the checked and the disabled state of a checkbox, and the focus ring are visible.
