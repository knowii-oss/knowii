<?php

namespace App\Http\Resources;

use App\Models\AccessGroup;
use App\Models\User;
use App\Support\AccessReasonFor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * A member of an access group with the reasons why they are in it (#1452, ADR 0088). AccessReasonFor decides what the reader
 * gets of each reason.
 *
 * @mixin User
 */
class AccessGroupMembershipResource extends AbstractKnowiiJsonResource
{
    private ?AccessGroup $group = null;

    private ?User $reader = null;

    /**
     * The group that the reasons are for, and who reads them
     */
    private function readBy(User $reader, AccessGroup $group): static
    {
        $this->reader = $reader;
        $this->group = $group;

        return $this;
    }

    /**
     * One member of the group with their reasons
     */
    final public static function forMember(User $reader, AccessGroup $group, User $member): self
    {
        AccessReasonFor::load(new Collection([$member]), $group, $reader);

        return self::make($member)->readBy($reader, $group);
    }

    /**
     * @param  Collection<int, User>  $members
     */
    final public static function listFor(User $reader, AccessGroup $group, Collection $members): AnonymousResourceCollection
    {
        AccessReasonFor::load($members, $group, $reader);

        return self::collection($members->map(static fn (User $member): self => self::make($member)->readBy($reader, $group)));
    }

    /**
     * WARNING: aligned with accessGroupMemberSchema (access-group.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->resource;

        return [
            ...$user->toResource(AuthorResource::class)->toArray($request),
            // Without a reader, nothing of a reason goes out
            ...($this->reader === null || $this->group === null ? ['reasons' => [], 'ended_reasons' => []] : AccessReasonFor::managed($user, $this->group, $this->reader)),
        ];
    }
}
