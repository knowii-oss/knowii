<?php

namespace App\Http\Resources;

use App\Enums\KnowiiFeature;
use App\Enums\KnowiiModerationGround;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Models\User;
use App\Support\CommunityRoles;
use App\Support\Conversations;
use App\Support\Features;
use App\Support\InstanceValues;
use App\Support\InvitationGrants;
use App\Support\JoinDoor;
use App\Support\LessonQuestions;
use App\Support\ModerationCases;
use App\Support\ProgramAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** @mixin Community **/
class CommunityResource extends AbstractKnowiiJsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Community $community */
        $community = $this->resource;
        $user = $request->user();
        $isMember = $user instanceof User && $user->belongsToCommunity($community);

        // Someone who is not a member (a visitor, a signed-in outsider) reads the public spaces of the community and
        // gets what the reader needs, nothing else: no moderator rights, no member count, no direct message setting
        // (#1387, ADR 0044)
        if (! $isMember) {
            return [
                'cuid' => $this->cuid,
                'name' => $this->name,
                'slug' => $this->slug,
                'description' => $this->description ?? '', // Ensures the returned value is never null
                'visibility' => $this->visibility,
                // Who can join (#1486): the page and the API clients know whether to offer "Join"
                'join_policy' => $community->joinPolicy(),
                'is_member' => false,
                // Nobody new can join for some days, or the plan has no free place (#1910): the pages then say it in the place of "Join"
                ...$community->isOpen() ? JoinDoor::places($community, $user) : [],
            ];
        }

        // With one read of the role: whether the person reads the queue of the reports ("delete content" and, with a token,
        // `moderation:read`), and whether they see the entry "Programs" (null: the token has no `programs:read`, or the instance
        // has no programs, #1908). Then the lesson comments that wait for an answer (#1440): null for a person who manages no
        // course or pages space with comments, for whom nothing is read, and for a token without `pages:read`
        [$readsCases, $showsPrograms, $lessonComments] = $this->serializeLargeFields
            ? CommunityRoles::withKnownReader($user, $community, static fn (): array => [
                InvitationGrants::tokenAllows($user, 'moderation:read') && Gate::forUser($user)->allows('viewAny', [ModerationCase::class, $community]),
                Features::exists(KnowiiFeature::Programs) && InvitationGrants::tokenAllows($user, 'programs:read') ? ProgramAccess::showsPrograms($user, $community) : null,
                InvitationGrants::tokenAllows($user, 'pages:read') ? LessonQuestions::waitingCount($user, $community) : null,
            ])
            : [false, null, null];
        // One look at the clock: at its last moment, a pause is there or not
        $pausedUntil = $this->serializeLargeFields ? $community->joinsPausedUntil() : null;

        return [
            'cuid' => $this->cuid,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description ?? '', // Ensures the returned value is never null
            'visibility' => $this->visibility,
            // Who can join: by invitation or open (#1486)
            'join_policy' => $community->joinPolicy(),
            // Until when nobody new can join (#1910), only during a pause: for the people who can end it, with the large fields
            'joins_paused_until' => $this->when(
                $pausedUntil !== null && Gate::forUser($user)->allows('manageJoinPolicy', $community),
                fn () => $pausedUntil?->toIso8601ZuluString(),
            ),
            // Every right with its value, also the defaults (#1240, ADR 0017)
            'moderator_permissions' => $this->moderatorPermissions(),
            // Only when the users are counted (loadCount('users')): the owner is not in the pivot, so + 1 (#1135)
            'member_count' => $this->whenCounted('users', fn (int $count) => $count + 1),
            // Whether the current user belongs to the community (#1187: presence is for members only)
            'is_member' => true,
            // Direct messages (#1186): whether members can write them, and (pages of the community only) what the member did not read
            'direct_messages_enabled' => $community->allowsDirectMessages(),
            // Search engines may index the public spaces (#1487): for the members, never part of the public shape
            'indexing_enabled' => $community->allowsIndexing(),
            'unread_direct_messages' => $this->when(
                $this->serializeLargeFields,
                fn () => Conversations::unreadTotal($user, $community),
            ),
            // The entry "Programs" of the navigation (#1862), with the large fields; with a token, only with `programs:read`
            'shows_programs' => $this->when($showsPrograms !== null, $showsPrograms),
            // The owner, and whether the owner also runs the platform (#1394, design 6.2 point 7): the report dialog says, before
            // a send, that the team cannot decide on the content of the owner. For a member, with the large fields only: never
            // a visitor, a person who is not a member or a list, and never the address of the account
            'owner' => $this->when($this->serializeLargeFields, fn () => $community->owner->toResource(AuthorResource::class)),
            'owner_runs_platform' => $this->when($this->serializeLargeFields, fn () => InstanceValues::isOperatorAccount($community->owner)),
            // The open reports that the member may decide on (#1394, design 6.4 point 1), with the large fields: for a person
            // who reads the queue ("delete content") and, with a token, only with `moderation:read`. Absent for everyone else
            'open_moderation_cases' => $this->when(
                $readsCases,
                fn () => ModerationCases::openCount($user, $community),
            ),
            // The entry "Lesson comments" of the navigation and its number (#1440, ADR 0097), with the large fields. Absent for a
            // person who gets no entry
            'lesson_comments_waiting' => $this->when($lessonComments !== null, $lessonComments),
            // What each rule of a removal forbids, by the value of the rule (#1480): the author reads the same sentence in the
            // statement. For the same people as the count above
            'moderation_rules' => $this->when(
                $readsCases,
                static fn (): array => KnowiiModerationGround::explanations(),
            ),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
