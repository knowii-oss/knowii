<?php

namespace App\Actions\Spaces;

use App\Contracts\Spaces\UpdatesSpaces;
use App\Enums\KnowiiSpaceNotificationLevel;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Spaces\SpaceTreeChanged;
use App\Jobs\PruneUnviewableNotifications;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use App\Support\LiveConnections;
use App\Support\PlainText;
use App\Support\Positions;
use App\Support\RightOfNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UpdateSpace implements UpdatesSpaces
{
    /**
     * Partial update of a space (PATCH). The type never changes: the content of a space depends on it.
     * Moving the space to another group puts it at the end of that group. The slug stays the same after a rename,
     * so links keep working.
     */
    final public function update(User $user, Space $space, array $input): Space
    {
        Log::info('Processing request to update a space', ['space' => $space->cuid]);

        $community = $space->community;

        Gate::forUser($user)->authorize('manageSpaces', $community);
        // A group space stays out of reach of the managers who cannot read it (#1325, ADR 0025)
        Gate::forUser($user)->authorize('view', $space);

        PlainText::clean($input, ['name', 'emoji'], ['description']);
        /** @var array{name?: string, description?: string|null, emoji?: string|null, visibility?: string, posting_policy?: string, space_group_cuid?: string, access_groups?: list<string>, url?: string, default_notification_level?: string|null, comments_enabled?: bool|int|string} $validated */
        $validated = Validator::make($input, [
            ...SpaceInputRules::editable(false),
            // What the members who did not choose get (#1475, ADR 0042): "Everything" or "Only what is for me". A manager
            // does not mute a space for the members: a mute is the choice of each member
            'default_notification_level' => ['sometimes', 'nullable', Rule::in([KnowiiSpaceNotificationLevel::All->value, KnowiiSpaceNotificationLevel::Mine->value])],
        ])->validate();
        SpaceInputRules::refusePublicInPersonalCommunity($community, $validated['visibility'] ?? null);

        // "Everything" is a stream of new posts or events: only a discussion space and an events space (#1513) have one as a
        // default, and a chat space is never at "Everything" by default
        if (($validated['default_notification_level'] ?? null) === KnowiiSpaceNotificationLevel::All->value && ! in_array($space->type, [KnowiiSpaceType::Discussion, KnowiiSpaceType::Events], true)) {
            throw ValidationException::withMessages(['default_notification_level' => 'Everything is the default of a discussion space or an events space only. A chat space is never at Everything by default']);
        }

        SpaceInputRules::refuseCommentsOfOtherTypes($space->type, $validated);

        // Only a link space has a URL (#1294, ADR 0026)
        if (array_key_exists('url', $validated) && $space->type !== KnowiiSpaceType::Link) {
            throw ValidationException::withMessages(['url' => 'Only a link space has a URL']);
        }

        $visibilityBefore = $space->visibility;
        $spaceGroupBefore = $space->space_group_id;

        DB::transaction(function () use ($user, $space, $community, $validated) {
            // The community before the space and the groups, as UpdateOnboarding, which takes all three
            // Who reads a space is a right, so this is the lock of a change of a right
            RightOfNow::lock($user, 'manageSpaces', $community);
            RightOfNow::lockSpace($user, $space, 'view');
            // The switch "show locked" is read again under the lock of the row (#1421): a change of visibility and a write of
            // the lock screen at the same moment both answer, one after the other
            $showLocked = Space::query()->whereKey($space->id)->lockForUpdate()->value('show_locked');
            $space->show_locked = $showLocked === true;
            $space->syncOriginalAttribute('show_locked');

            $changes = [];

            if (array_key_exists('name', $validated)) {
                $changes['name'] = trim($validated['name']);
            }

            foreach (['description', 'emoji'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $changes[$field] = CreateSpace::blankToNull($validated[$field]);
                }
            }

            if (array_key_exists('url', $validated)) {
                $changes['url'] = trim($validated['url']);
            }

            if (array_key_exists('default_notification_level', $validated)) {
                $changes['default_notification_level'] = $validated['default_notification_level'];
            }

            if (array_key_exists('comments_enabled', $validated)) {
                $changes['comments_enabled'] = filter_var($validated['comments_enabled'], FILTER_VALIDATE_BOOLEAN);
            }

            foreach (['visibility', 'posting_policy'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $changes[$field] = $validated[$field];
                }
            }

            // A space that leaves "groups" stops showing locked in the same write (#1421, ADR 0082): the check of the
            // database refuses a space that shows locked without the visibility "groups". Its lock screen stays as a draft
            if (array_key_exists('visibility', $changes) && $changes['visibility'] !== KnowiiSpaceVisibility::Groups->value) {
                $changes['show_locked'] = false;
            }

            if (array_key_exists('space_group_cuid', $validated) && $validated['space_group_cuid'] !== $space->spaceGroup->cuid) {
                // A delete of the group at the same moment ends first, and the group is then an error of the field
                $targetGroup = CreateSpace::findSpaceGroup($community, $validated['space_group_cuid'], 'for key share');
                $changes['space_group_id'] = $targetGroup->id;
                $changes['position'] = Positions::next($targetGroup->spaces());
            }

            $space->update($changes);
            // The free previews go with "groups" too (#1881, ADR 0086): every member reads the whole space then, and a space that
            // comes back to "groups" opens no lesson by itself. The dates of the pages stay
            if (array_key_exists('visibility', $changes) && $space->visibility !== KnowiiSpaceVisibility::Groups) {
                Page::query()->toBase()->where('space_id', $space->id)->where('free_preview', true)->update(['free_preview' => false]);
            }
            SpaceAccessGroups::sync($space, $validated['access_groups'] ?? null);
        });

        // Who can view the space changed: the notifications of the members who lost the access go away (#1474, ADR 0042), and
        // the live connections of the members end (ADR 0075)
        if ($space->visibility !== $visibilityBefore || $space->space_group_id !== $spaceGroupBefore || array_key_exists('access_groups', $validated)) {
            PruneUnviewableNotifications::dispatch($community, $space);
            LiveConnections::endForMembersOf($community);
        }

        SpaceTreeChanged::dispatch($community->cuid);

        return $space->refresh();
    }
}
