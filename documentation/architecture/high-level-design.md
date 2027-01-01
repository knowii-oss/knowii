# High-level design

## Domain model

Everything a member writes or reads belongs to one community. The community is the boundary for data, URLs, permissions and real-time channels ([ADR 0004](../adr/0004-multi-community-scoping.md)).

```
User ──< CommunityMember >── Community ──< SpaceGroup ──< Space
 │        (role: admin,          │                         │ type: discussion | chat | pages | course | resources | link | events
 │         moderator, member)    │                         │ visibility, posting policy, position
 │                               │                         ├──< Post ──< Comment (one level of replies)
 │                               │                         ├──< ChatMessage (thread replies: parent)
 │                               │                         ├──< Page (ordered; lessons in course spaces)
 │                               │                         ├──< CommunityResource ──> Resource (resources spaces; comments as on posts, #1034)
 │                               │                         ├──< Event ──> host (User), cover (Upload) (events spaces, #1513)
 │                               │                         └── SpaceLockScreen (one per space: what the members without access read, #1421)
 │                               ├──< Conversation ──< ConversationParticipant (direct messages)
 │                               │         └──< DirectMessage
 │                               ├──< StorageAlert ("nearly full" or "full"; of the User for the personal communities, #1909)
 │                               ├──< MemberAlert ("nearly full" or "full": the members of the plan, #1910)
 │                               ├──< CommunityPlanGrant (a plan or an exemption that was given by hand, #1910)
 │                               └──< CommunityInvitation
 ├── UserProfile
 └── Reactions, Mentions, Uploads (one nullable foreign key per kind of item: post, comment, message, page, event, and a lock screen for the uploads; ADR 0014)
```

State on 2026-11-09: users, profiles, communities, members, invitations, space groups and spaces ([ADR 0012](../adr/0012-space-groups-and-typed-spaces.md)), resources spaces ([ADR 0015](../adr/0015-resources-space-type.md)), posts, comments (one level of replies), reactions, mentions, member pages and image uploads exist. The rest of the content of the spaces (chat messages, pages, conversations) is built for the MVP (milestones M1 to M4, see the GitHub milestones). This diagram shows the target of the MVP. Each feature updates this paragraph when it ships.

### Concepts

| Concept          | Meaning                                                                                                                                                                                                                                                                |
| ---------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Community        | A group of members with its own spaces. Visibility: `public`, `private` or `personal` (one member)                                                                                                                                                                     |
| Community member | The link between a user and a community, with a role. The owner of a community has all the rights                                                                                                                                                                      |
| Space group      | An ordered, named group of spaces in the navigation of a community                                                                                                                                                                                                     |
| Space            | A place in a community where members do one kind of thing. Its type decides what it holds                                                                                                                                                                              |
| Discussion space | Holds posts. Posts have comments, reactions and mentions                                                                                                                                                                                                               |
| Chat space       | Holds chat messages, in real time. A reply to a message starts a thread                                                                                                                                                                                                |
| Pages space      | Holds ordered Markdown pages (Start Here, guides, resource libraries)                                                                                                                                                                                                  |
| Course space     | Holds ordered lessons. A lesson is a page with an optional video                                                                                                                                                                                                       |
| Conversation     | Direct messages between 2 to 10 members of the same community                                                                                                                                                                                                          |
| Storage          | What the files of a community take: a sum over the rows of its images, course files and saved articles. The personal communities of an account share one storage ([ADR 0089](../adr/0089-the-storage-of-a-community-is-the-sum-of-its-stored-files.md))                |
| Plan             | Which tools the managers of a community have, and how much: the plan of its reasons, from the file of the instance. It never decides who reads. No file: no plans ([ADR 0090](../adr/0090-plans-are-configuration-and-open-tools-for-the-managers.md))                 |
| Resources space  | Holds useful links: articles, videos, books, tools. Replaces the resource collections ([ADR 0015](../adr/0015-resources-space-type.md))                                                                                                                                |
| Events space     | Holds dated events with one host, a start and an end (UTC, with the zone of the host), a meeting address or a place, and the states draft, published and cancelled. "Past" is derived from the end ([ADR 0053](../adr/0053-events-a-space-type-with-its-own-table.md)) |

## Request flow

1. A page load is an Inertia request. The Inertia controller (`app/Http/Controllers/Inertia`) loads the initial data, checks the `view` permission and renders a React page with props.
2. Every change goes through the REST API (`/api/v1`): the page calls the Knowii API client (`libs/common`), the API controller hands the input to an action, the action checks the permission, validates the input and writes. The UI never changes data through Inertia form posts. This keeps the API complete: anything the UI does, an API client can do ([ADR 0006](../adr/0006-actions-behind-contracts.md)).
3. The model events (created, updated, deleted) broadcast to the WebSocket channels. The pages that show the data listen and update without a reload.

```
Page (React) ──fetch──▶ API controller ──▶ Action (authorize, validate, write) ──▶ Model ──▶ PostgreSQL
                                                                                     │
Other browsers ◀──WebSocket── Reverb ◀── queue worker ◀── broadcast event ◀──────────┘
```

## Authorization

1. Policies (`app/Policies`) hold the rules. The actions call `Gate::forUser($user)->authorize(...)`. Controllers never decide permissions themselves.
2. Community roles: owner (implicit), admin, moderator, member, with moderator rights that the owner and the admins switch per community ([ADR 0017](../adr/0017-roles-with-configurable-moderator-rights.md), [roles and permissions](roles-and-permissions.md)). Access groups (M2, #1241) add finer access to spaces. A person is in a group while at least one reason holds (added by a manager, an invitation, an invite link, a group of every new member, a rule), and each reason is kept ([ADR 0088](../adr/0088-each-access-keeps-its-reasons-and-one-row-says-who-is-in-a-group.md)).
3. The Inertia controllers pass a `permissions` object to the pages. The UI uses it only to show or hide controls. The server checks every action again.
4. WebSocket channels authorize in `routes/channels.php` with the same rules as the data they carry.

## Real time

Real time uses Reverb ([ADR 0009](../adr/0009-real-time-through-reverb.md)):

1. Private channels carry data events. A channel exists per community and per space or conversation, and its authorization equals the read permission of that data. The authorization is checked when a connection subscribes: when the access of an account ends or shrinks, its live connections end, and the page connects again with the present rights. The authorization of every channel is signed with the account, and one connection belongs to one account, so that the WebSocket server knows each connection by its account ([ADR 0075](../adr/0075-live-connections-end-with-the-access.md)).
2. Presence channels show who is online and carry typing indicators (client events, never stored).
3. A live update carries identifiers only: the page reads the item through the API, which checks the access of the reader now. It never names the person who made the change, and it does not come back to the page that made the change (the API client sends `X-Socket-ID`).
4. The payload never depends on the permissions of a member: the event only names what changed (`community.space_tree.changed`, `community.resource.created`) and the pages reload the data from the server. The WebSocket server limits the size (10 000 bytes) and the rate (30 a second) of the messages of a client.

## Security

1. Sessions: the front-end calls the API with the session cookie (Sanctum, stateful domains). API clients use tokens. A page names the account that opened it, and its requests are carried out for this account only ([ADR 0107](../adr/0107-a-page-belongs-to-the-account-that-opened-it.md)). The session cookie belongs to the one host of the instance (`__Host-` prefix, no domain) and has two names, one for a visitor and one for a sign-in ([ADR 0102](../adr/0102-a-request-writes-in-the-session-only-what-it-changed.md)), the API allows requests with cookies from its own origin only, and after a sign-in the application goes only to an address of its own host names ([ADR 0068](../adr/0068-the-cookies-belong-to-one-host.md)).
2. Content Security Policy: no `'unsafe-inline'` for scripts or styles, per-request nonces, no scheme-wide sources, a form sends its data to the application and to the sign-in provider only (`form-action`), no plugin and no base address ([ADR 0007](../adr/0007-strict-content-security-policy.md)).
3. Member content (Markdown) is rendered on the server with raw HTML escaped, then shown as HTML. Members never inject HTML, and an image in a text is an uploaded image or an image of an http(s) address ([ADR 0013](../adr/0013-markdown-rendered-on-the-server.md)).
4. Rate limits on public and write endpoints. Cloudflare Turnstile on public forms.
5. Uploaded images are decoded and re-encoded on the server (GD, WebP): metadata is dropped, the size and the pixel count are limited, and the files are served from the uploads disk, never executed.
6. Identifiers in URLs and APIs are cuid2 strings, never the integer keys ([ADR 0005](../adr/0005-cuid2-public-identifiers.md)). The shared page data holds the account and the profile as API resources.
7. The server fetches addresses given by members or by fetched pages (resources, cover images) only through `App\Support\SafeUrl`: http and https on ports 80 and 443, public IP addresses only (also after each redirect), the host pinned to the checked address, TLS verified, 10 MB at most (#1231).
8. Crawling (#104): `robots.txt` (a route, `config/robots.php`) refuses AI crawlers everywhere and every crawler in the member areas and the API. Signed-in pages and the API send `X-Robots-Tag: noindex, nofollow`; a test or private instance (`ROBOTS_ALLOW_INDEXING=false`) refuses all indexing. Cloudflare "Block AI bots" enforces it at the edge. Changed by #1487 ([ADR 0044](../adr/0044-public-spaces-for-visitors.md), "Indexing"): `robots.txt` no longer blocks `/community/` as a whole, and a community may let search engines index its public spaces; each page of a community carries its own decision. A page whose address holds a token, and an error page, are never indexed.

## Accounts

The platform keeps its own accounts (Jetstream). An external account service (for example the business system of the operator, which knows the purchases) is one optional OpenID Connect sign-in provider, enabled by instance configuration ([ADR 0010](../adr/0010-own-accounts-optional-oidc.md), [ADR 0045](../adr/0045-openid-connect-sign-in.md)). Its entitlements feed access groups through rules, only in the communities that the operator lists ([ADR 0047](../adr/0047-entitlement-rules-feed-access-groups.md)). The code names no service and no host of one instance: the contract that a provider implements is in [the external account service](external-account-service.md), and `tests/Unit/InstanceNeutralNamesTest.php` keeps the names of one instance out of the code.
