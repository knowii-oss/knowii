<?php

namespace App\Http\Resources;

use App\Models\Community;
use App\Models\User;
use App\Support\NotificationMailChoices;
use Illuminate\Http\Request;

/**
 * The settings of the notification email of an account (#1393, ADR 0084), for the account only: a view of the user, not its
 * profile.
 *
 * @mixin User
 */
class NotificationEmailSettingsResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: aligned with notificationEmailSettingsSchema (email-settings.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->resource;
        $choices = NotificationMailChoices::of($user);
        $groups = [];
        foreach (NotificationMailChoices::SETTINGS_GROUPS as $group) {
            $groups[$group->value] = ! in_array($group, $choices->stoppedGroups, true);
        }

        return [
            'rhythm' => $choices->rhythm->value,
            'quiet_hours' => ['from' => $choices->quietFrom, 'until' => $choices->quietUntil],
            'groups' => $groups,
            'paused_until' => $choices->isPausedAt(now()->toImmutable()) ? $choices->pausedUntil : null,
            'stopped_communities' => array_values(Community::query()->whereKey($choices->stoppedCommunityIds)->orderBy('name')->orderBy('id')->get(['cuid', 'name', 'slug'])
                ->map(static fn (Community $community): array => ['cuid' => $community->cuid, 'name' => $community->name, 'slug' => $community->slug])
                ->all()),
            'time_zone' => $choices->zone,
        ];
    }
}
