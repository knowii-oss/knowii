<?php

namespace App\Exceptions;

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiNoAccessKind;
use App\Models\Community;
use App\Support\JoinDoor;
use App\Support\PublicCommunity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Jetstream\Jetstream;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * A signed-in person who is not a member may not read a page of a community (#1561): the answer stays a 403, with a page
 * that says why and offers the next step, in every environment. Thrown by `NoAccess`, never for a visitor, a member or a
 * request that expects JSON: they keep the answer of before.
 *
 * The page names the community only when this person may see its public page (the rule of `PublicCommunity`), and then
 * sends only the public shape of the community, as the public page does. Else the props hold nothing of the community.
 * Never the name of the space, the post, the page, the resource or a member.
 *
 * A community that is public and open offers "Join" at each page that its members read (#1910, ADR 0044, "Who can join", point 7), also
 * without a public page: the page then gets the four fields that "Join" needs, with `is_full` when the community has no free place, or
 * `joins_paused_until` during a pause (JoinDoor), and nothing else. It is the same page for each of these
 * addresses, so it does not say whether there is something at this one. The settings with their
 * pages, the reports, the questions of the lessons and the direct messages never come here.
 *
 * The address of a program (`programs.show`, #1883) is a way in to every open community, also to a private one, with the same
 * fields and its own words. The caller reads no program before: a published program, a draft and an unknown one give the same page.
 */
final class NoAccessException extends AccessDeniedHttpException
{
    public function __construct(private readonly Community $community, private readonly KnowiiNoAccessKind $kind)
    {
        parent::__construct('Only the members of the community may read this page');
    }

    public function render(Request $request): Response
    {
        JsonResource::withoutWrapping();

        $door = $this->door();

        // WARNING: The props passed here must remain aligned with NoAccessPageProps (community.schema.ts)
        return Jetstream::inertia()->render($request, 'Communities/NoAccess', $door !== null ? [
            'kind' => $door->value,
            'community' => [...$this->joinShape(), ...JoinDoor::places($this->community, $request->user())],
        ] : [
            'kind' => ($this->kind === KnowiiNoAccessKind::Program ? KnowiiNoAccessKind::Community : $this->kind)->value,
            'community' => PublicCommunity::showsPublicPage($request->user(), $this->community) ? $this->community->toResource() : null,
        ])->toResponse($request)->setStatusCode(Response::HTTP_FORBIDDEN);
    }

    /**
     * The way in that the page offers, or null. The form of the address decides, and never what is there: a link to a program of an open
     * community, or any page for the members of a community that is public too. A private community without a public page stays without a name
     */
    private function door(): ?KnowiiNoAccessKind
    {
        return match (true) {
            ! $this->community->isOpen() => null,
            $this->kind === KnowiiNoAccessKind::Program => KnowiiNoAccessKind::Program,
            $this->community->visibility === KnowiiCommunityVisibility::Public => KnowiiNoAccessKind::Open,
            default => null,
        };
    }

    /**
     * What a person who is not a member reads of an open community at its door. The list is built from nothing: a new field of the
     * community is never in it by itself. No description, no picture, no count and no team: the managers of a community without a
     * public page wrote them for its members
     *
     * @return array{cuid: string, name: string, slug: string, join_policy: string}
     */
    private function joinShape(): array
    {
        return [
            'cuid' => $this->community->cuid,
            'name' => $this->community->name,
            'slug' => $this->community->slug,
            'join_policy' => $this->community->joinPolicy()->value,
        ];
    }
}
