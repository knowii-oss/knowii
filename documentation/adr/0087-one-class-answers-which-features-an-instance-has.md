# 0087. One class answers which features an instance has

- Status: Accepted. Points 1 to 8 are built, with the programs as the first feature. Point 9 comes with the sales (#869)
- Date: 2026-12-27
- Issue: #1908
- Design: [Access, plans and sales](../design/access-plans-sales/design.md), section 3

## Context

An operator wants to run an instance without programs, or without payments. Later, a plan of a community decides about the same features ([ADR 0090](0090-plans-are-configuration-and-open-tools-for-the-managers.md)). A feature has pages, routes, jobs, commands, messages, abilities and words in the legal texts. If each of them reads a setting by itself, one of them is forgotten. The image caches the configuration and the routes at its start.

## Decision

1. `App\Enums\KnowiiFeature` is the list of the features that can be off. Everything is on by default. `FEATURES_OFF` names the ones that are off. An unknown name stops the start of the instance.
2. `App\Support\Features::exists(feature)` is the one answer. No other code reads the setting. A feature that needs another one is off with it.
3. Off means: 404 by the middleware `feature:<name>`, no entry in a menu, no message, no ability to choose, no words in the legal texts. The words of a legal text stay while the instance still stores personal data of the feature, because point 4 keeps the data and the text has to name what the instance holds. The routes stay registered, because the image caches them. So another method on such an address of the API answers 405, `OPTIONS` answers 200, and a 404 for a signed-in person is `no-store`, as for each route. `GET /features` tells everybody which features exist, without `plans` ([ADR 0090](0090-plans-are-configuration-and-open-tools-for-the-managers.md): only managers read about them), so this tells nothing more.
4. Off never deletes data, and never changes who reads a space. The exports hold the data always.
5. The tasks that end an access, end a payment or delete old data ask nothing and always run.
6. A token never holds an ability that its owner cannot see. It keeps an ability of a feature that is off, its page says "Off on this instance", the owner can take it away, and nobody can add it. The two permissions of the administrators of the instance (`instance:read`, `instance:write`) show "Your account cannot use this now".
7. `App\Support\FeatureParts` lists the routes, jobs, commands, kinds of messages, abilities and rights of each feature. One test walks it with each feature off. A command that an operator runs before a feature comes on, to see what it changes, can read the communities while the feature is off. It writes nothing (`plans:check`, ADR 0090).
8. The switches change with a deployment only. The API reads them (`GET /api/v1/features`) and does not write them.
9. "No new sales" is not a switch. It is the value `nobody` of the setting that says who sells (`SALES_BY`), and the value of an instance that has plans and does not set it. When payments are off while a purchase is still charging, the instance behaves as "no new sales" until the last one is done, and the health check says so.

## Consequences

1. A new feature that an operator can switch off adds one name and its parts, and the test covers it.
2. The names of features that are not built are there from the start, so an operator can choose before the release that brings them.
3. A change of a switch needs a restart.
4. An operator who switches payments off waits until the subscriptions ended, or ends them with a command.

## Alternatives considered

1. Switches in the database, with a screen: no screen of the instance exists, and the routes, the workers and the scheduler would have to agree while they run.
2. Routes that are not registered when a feature is off: the route cache would then depend on a setting, and the API document too.
3. A library for feature flags: it serves tests on a part of the users, and a stored answer for each one. An instance needs one answer for everybody.
4. A refusal to start when payments are off and a purchase is still charging: a wrong value would then stop the whole site.
