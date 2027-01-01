<?php

namespace App\Http\Resources;

use App\Models\AccessGroup;
use App\Models\Space;
use App\Support\PreviewAccess;
use App\Support\ReaderMembership;
use Illuminate\Http\Request;

/**
 * @mixin Space
 */
class SpaceResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: The fields MUST remain aligned with spaceSchema (space.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Space $space */
        $space = $this->resource;

        return [
            'cuid' => $this->cuid,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description ?? '', // Ensures the returned value is never null
            'emoji' => $this->emoji ?? '', // Ensures the returned value is never null
            'type' => $this->type,
            // Link spaces (#1294, ADR 0026): the page that the navigation opens; null for the other types
            'url' => $this->url,
            'visibility' => $this->visibility,
            'posting_policy' => $this->posting_policy,
            // The groups that open a "groups" space (#1241): cuid and name, when loaded, for the people who manage the spaces
            // only: the names of the groups are not for other members, outsiders and visitors (#1387)
            'access_groups' => $this->when(
                $this->relationLoaded('accessGroups') && $this->canManageSpaces($request),
                fn () => $this->accessGroups->reject(fn (AccessGroup $group): bool => $group->isOfCohort())->map(fn (AccessGroup $group) => ['cuid' => $group->cuid, 'name' => $group->name])->values()->all(),
            ),
            // What the members who did not choose get (#1475): null means the built-in default. For the people who manage
            // the spaces only
            'default_notification_level' => $this->when($this->canManageSpaces($request), fn () => $this->default_notification_level),
            // The members without access see the space with a lock (#1421, ADR 0082). A setting, for the people who manage the
            // spaces only: a policy decides whether a member sees the space locked, never this field
            'show_locked' => $this->when($this->canManageSpaces($request), fn () => $this->show_locked),
            // Whether people comment on its lessons or its pages (#1440, ADR 0097). A course and a pages space only, for the people
            // who manage the spaces, and on the answer about one space for the people who manage its pages
            'comments_enabled' => $this->when($this->type->holdsPages() && $this->managesComments($request), fn () => $this->comments_enabled),
            // How many of its lessons or pages are free previews (#1881, ADR 0086): they go when the space opens to every member.
            // For the people who manage the spaces only
            'free_previews_count' => $this->when($this->canManageSpaces($request), fn () => PreviewAccess::countOf($space)),
            // The place in the space group. The lists are in this order already: the number is for the people who manage the
            // spaces only
            'position' => $this->when($this->canManageSpaces($request), fn () => $this->position),
            // Chat spaces in the navigation (#1185): the messages that the member did not read yet
            'unread_count' => $this->when($this->unreadCount() !== null, fn () => $this->unreadCount()),
            // The dot and the level of the navigation (#1476): set by SpaceTree for a member only, absent for a visitor and an outsider
            'has_new' => $this->when($this->hasMarker('has_new'), fn () => $this->marker('has_new')),
            'notification_level' => $this->when($this->hasMarker('notification_level'), fn () => $this->marker('notification_level')),
            'space_group_cuid' => $this->relationLoaded('spaceGroup') ? $this->spaceGroup->cuid : $this->spaceGroup()->value('cuid'),
            // A space that the reader reads; the navigation gives a space that the reader sees locked with LockedSpaceResource
            // (`locked: true`, #1421, ADR 0082)
            'locked' => false,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function canManageSpaces(Request $request): bool
    {
        /** @var Space $space */
        $space = $this->resource;

        return ReaderMembership::managesSpaces($request, $space);
    }

    private function managesComments(Request $request): bool
    {
        /** @var Space $space */
        $space = $this->resource;

        return $this->canManageSpaces($request) || ($this->serializeLargeFields && ReaderMembership::managesPages($request, $space));
    }

    /**
     * Whether SpaceTree set the attribute on this space (it does for the spaces of a member of the community only)
     */
    private function hasMarker(string $key): bool
    {
        /** @var Space $space */
        $space = $this->resource;

        return array_key_exists($key, $space->getAttributes());
    }

    private function marker(string $key): bool|string|null
    {
        /** @var Space $space */
        $space = $this->resource;
        $value = $space->getAttributes()[$key] ?? null;

        return is_bool($value) || is_string($value) ? $value : null;
    }

    /**
     * Set by SpaceTree on the chat spaces of a member (#1185); null elsewhere
     */
    private function unreadCount(): ?int
    {
        /** @var Space $space */
        $space = $this->resource;
        $value = $space->getAttributes()['unread_count'] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }
}
