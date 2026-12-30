# Naming conventions

Names are in English. One concept has one name everywhere: in the database, the PHP code, the TypeScript code, the API, the UI and this documentation. When the code and the UI need different words, write the mapping here.

## Domain words

| Use                      | Do not use                                        | Meaning                                                                                                                                                                                                                                          |
| ------------------------ | ------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| community                | group, workspace, tenant                          | The top-level boundary                                                                                                                                                                                                                           |
| personal community       | private space, own space, workspace               | The community of one person: nobody joins it (`KnowiiCommunityVisibility::Personal`, ADR 0033). The other ones are "shared". A new one is named "Nina's place"                                                                                   |
| member                   | participant (except in DMs)                       | A user in a community (`CommunityMember`)                                                                                                                                                                                                        |
| team                     | staff, managers (on the screen)                   | The owner, the admins and the moderators of a community. The code says "managers" for the ones who hold a right                                                                                                                                  |
| operator                 | administrator, admin (of a community)             | The person or organization that runs an instance of Knowii. The screens say "the operator of this site" or "the people who run this site"                                                                                                        |
| space group              | category, section                                 | A group of spaces in the navigation                                                                                                                                                                                                              |
| access group             | role, plan, tier, group (alone)                   | A set of members who can open the spaces that name it (`App\Models\AccessGroup`, ADR 0025). Not a space group                                                                                                                                    |
| space                    | channel, room, forum                              | A place of one type in a community                                                                                                                                                                                                               |
| post                     | thread, topic, article                            | An entry in a discussion space                                                                                                                                                                                                                   |
| comment                  | reply (for the first level)                       | A response to a post. A response to a comment is a reply (`parent_id`)                                                                                                                                                                           |
| chat message             | message (alone)                                   | A message in a chat space. A reply in a thread has a `parent_id`                                                                                                                                                                                 |
| conversation             | chat, DM thread                                   | A set of 2 to 10 members who exchange direct messages                                                                                                                                                                                            |
| direct message           | private message                                   | A message in a conversation                                                                                                                                                                                                                      |
| page                     | document, wiki page                               | An ordered Markdown page in a pages space                                                                                                                                                                                                        |
| lesson                   | chapter, module                                   | A page of a course space                                                                                                                                                                                                                         |
| event                    | meeting, session, webinar                         | A dated item of an events space (`App\Models\Event`, table `events`). Not a broadcast event of `app/Events/`                                                                                                                                     |
| host                     | organizer, owner (of an event)                    | The one member named on an event (`host_id`)                                                                                                                                                                                                     |
| reaction                 | like, vote                                        | A fixed emoji reaction by a member                                                                                                                                                                                                               |
| mention                  | tag, ping                                         | `@username` in a text                                                                                                                                                                                                                            |
| member tag               | label, badge, tag (alone)                         | A label that the managers of a community put on a member, "Founder" (`App\Models\MemberTag`, ADR 0060)                                                                                                                                           |
| invitation import        | bulk invite, mass invite, CSV import (alone)      | The invitations of one CSV file: a preview, then a log of each row (`App\Models\InvitationImport`, ADR 0061)                                                                                                                                     |
| invite link              | join link, share link, invitation link (for this) | An address that the managers share: anyone who holds it joins as a member, with its groups and tags (`App\Models\InviteLink`, ADR 0062)                                                                                                          |
| hidden member            | unlisted member, private member                   | A member whom the other members do not find in the member list, by their own choice (`users.show_in_member_list`, ADR 0063)                                                                                                                      |
| notification email group | list, topic, subscription                         | What "Stop emails like this" stops: replies and mentions, direct messages, important news, the weekly summary, events (`KnowiiNotificationEmailGroup`, ADR 0054)                                                                                 |
| onboarding               | welcome flow, welcome setup                       | The setting "New members" of a community: the access groups that every new member gets and the landing space (`UpdateOnboarding`, `/onboarding`, ADR 0083). The screens say "New members"                                                        |
| upload                   | attachment, file                                  | A file a member sent (images first)                                                                                                                                                                                                              |
| report                   | flag, complaint                                   | The notice of one person about one item (a post, a comment, a chat message, a direct message, a resource, an event or a member profile): a row of `reports` (`App\Models\Report`, ADR 0081). The screens also say "report" for a moderation case |
| moderation case          | ticket, review, report (in the code)              | One reported item, the reports of people on it and the decision of the team (`App\Models\ModerationCase`, ADR 0081). The screens say "report": the queue "Reports", a case page "Report on a post"                                               |
| new report               | alert, ticket                                     | The message to the people who may decide on a case when a person reports its item (the kind `report_new`, ADR 0081). The code calls these people "deciders"; the screens say "you moderate <community>"                                          |
| decision about you       | sanction, strike, verdict                         | The message to the author of an item when the team removed the item or the person (the kind `moderation_decision`, ADR 0081). The message to a person who reported is the result of a report (`report_result`)                                   |
| program                  | journey, path (alone), curriculum, track          | A path of a community to one outcome, above the spaces: stages with steps that point at what exists (`App\Models\Program`, ADR 0085)                                                                                                             |
| stage                    | section, module, phase, level                     | A part of a program, with one result that proves it is done (`App\Models\ProgramStage`). A section is a heading in a course                                                                                                                      |
| step                     | task, activity, unit                              | One entry of a stage: it points at a space, a page, an event, a resource or a web address (`App\Models\ProgramStep`). It never holds the content                                                                                                 |
| door                     | access, audience, gate                            | Who can start a program: every member, or the members of access groups (`programs.door`). It opens no space. The screens say "Who can start this program"                                                                                        |
| enrolment                | registration, subscription, participation         | The row of a member who started a program (`App\Models\ProgramEnrolment`). The screens say "Start this program" and "Your programs", never "enrolment"                                                                                           |
| mark (of a program)      | tick, check, completion                           | What a member marked as done beside the lessons: an item, a web address or the result of a stage (`App\Models\ProgramMark`). A lesson that is done is a row of `lesson_progress`                                                                 |
| cohort                   | batch, class, edition, group                      | One run of a program with its people, its dates and its spaces (later, its own decision record)                                                                                                                                                  |
| host of a cohort         | coach, teacher, facilitator                       | A member whom the managers name on a cohort, with rights on that cohort only (later). Say "host of an event" when both can be meant                                                                                                              |

## PHP

| Element             | Convention                                                                             | Example                                                |
| ------------------- | -------------------------------------------------------------------------------------- | ------------------------------------------------------ |
| Model               | Singular, PascalCase                                                                   | `Space`, `SpaceGroup`, `ChatMessage`                   |
| Table               | Plural, snake_case                                                                     | `spaces`, `space_groups`, `chat_messages`              |
| Pivot or link table | Both names, singular first, snake_case                                                 | `community_members`, `conversation_participants`       |
| Foreign key         | `<singular>_id`                                                                        | `space_group_id`, `author_id` (role name allowed)      |
| Order column        | `position` (integer, 0-based, gaps allowed)                                            | `spaces.position`                                      |
| Public identifier   | `cuid` (string, unique)                                                                | every table                                            |
| URL slug            | `slug`, unique in its parent                                                           | `spaces.slug` unique per community                     |
| Enum                | `Knowii<Concept>` in `app/Enums`, string-backed                                        | `KnowiiSpaceType`                                      |
| Action              | Verb + noun, in `app/Actions/<Domain>/`                                                | `CreateSpace`, `ReorderSpaces`                         |
| Contract            | Third-person verb + plural noun, `app/Contracts/`                                      | `CreatesSpaces`, `ReordersSpaces`                      |
| API controller      | `<Model>ApiController` in `Http/Controllers/API`                                       | `SpaceApiController`                                   |
| Inertia controller  | `<Model>Controller` in `Http/Controllers/Inertia`                                      | `SpaceController`                                      |
| API resource        | `<Model>Resource` in `app/Http/Resources`, declared on the model with `#[UseResource]` | `SpaceResource`                                        |
| Policy              | `<Model>Policy`; abilities in camelCase                                                | `SpacePolicy::update`, `CommunityPolicy::manageSpaces` |
| Event               | `<Model><PastTenseVerb>` in `app/Events/<Models>/`                                     | `SpaceCreated`                                         |
| Constant            | `UPPER_SNAKE_CASE` in `App\Constants`                                                  | `MAX_LENGTH_SPACE_NAME`                                |
| API route constant  | `UPPER_SNAKE_CASE` in `App\ApiRoutes`                                                  | `COMMUNITY_SPACES`                                     |
| Test file           | `<Subject>Test.php`                                                                    | `CreateSpaceTest.php`, `SpaceApiControllerTest.php`    |

## API

1. Paths are plural nouns in kebab-case ([ADR 0011](../adr/0011-rest-api-design-guide.md)), nested under the community: `/api/v1/communities/{community}/space-groups/{spaceGroup}`.
2. Path parameters are cuid values. Slugs are for the page URLs only.
3. Methods: `GET` reads, `POST` creates or runs a command, `PATCH` updates, `DELETE` deletes. A command that is not a CRUD operation is a sub-resource: `POST .../spaces/reorder`.
4. JSON fields are snake_case in requests and responses (`space_group_cuid`, `created_at`). Query parameters are camelCase (`sort=-createdAt`).
5. The API follows the NBB REST API Design Guide, with the deviations listed in [ADR 0011](../adr/0011-rest-api-design-guide.md): pagination with `limit` and `offset`, sorting with `sort`, the status codes of the guide.

## Web routes

1. Page URLs use slugs, nested under the community: `/community/{communitySlug}/space/{spaceSlug}`.
2. Route names are `<plural>.<action>` in kebab-case: `spaces.show`, `space-groups.index`. The front-end refers to them through constants in `constants.ts` (`SPACE_URL`).

## WebSockets

1. Channel names are dot-separated, lowercase, with snake_case words: `community.{communityCuid}`, `community.{communityCuid}.space.{spaceCuid}`. Each channel and each of its parameters is a constant in `App\Constants` and in `use-socket.ts`.
2. Event names (`broadcastAs`) are `<scope>.<model>.<past_tense_verb>` in lowercase snake_case: `community.space.created`, `space.post.deleted`.
3. Client events (typing) start with `client-`, as the Pusher protocol requires: `client-typing`.

## TypeScript and React

| Element                | Convention                                 | Example                                             |
| ---------------------- | ------------------------------------------ | --------------------------------------------------- |
| React component file   | PascalCase, one component per file         | `SpaceNavigation.tsx`                               |
| Component test         | Same name, `.spec.tsx`                     | `SpaceNavigation.spec.tsx`                          |
| Page                   | `Pages/<Area>/<Name>.tsx`                  | `Pages/Spaces/Show.tsx`                             |
| Schema file            | kebab-case, `.schema.ts`                   | `space.schema.ts`, `create-space-request.schema.ts` |
| Hook                   | `use<Thing>`, file `use-<thing>.ts`        | `useSocket`, `use-socket.ts`                        |
| Type from a Zod schema | PascalCase, schema in camelCase + `Schema` | `Space`, `spaceSchema`                              |
| Constant               | `UPPER_SNAKE_CASE`                         | `MAX_LENGTH_SPACE_NAME`                             |

## Git

1. Branches: `<type>/<issue number>-<short-name>`, for example `feat/1173-spaces`, `fix/1183-csp-explicit-hosts`.
2. Commits: Conventional Commits with an allowed scope (see `commitlint.config.js`): `feat(ui): ...`, `fix(sec): ...`. The message says what changed and why.
3. One pull request per feature, merged with a rebase merge, so the history keeps the conventional commits for the changelog.

## ADRs

`documentation/adr/NNNN-<kebab-case-title>.md`, numbered in order, never renumbered. See the [ADR guide](../adr/README.md).
