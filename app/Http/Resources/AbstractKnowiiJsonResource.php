<?php

namespace App\Http\Resources;

use App\ApiRoutes;
use App\Models\User;
use App\Support\ReaderMembership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Base class of the Knowii API resources. Models declare their resource with
 * #[UseResource], so code writes $model->toResource() and
 * $collection->toResourceCollection() (see documentation/architecture/backend.md).
 */
class AbstractKnowiiJsonResource extends JsonResource
{
    /**
     * Whether the large fields (Markdown sources, article bodies, base64 images) are serialized.
     */
    protected bool $serializeLargeFields = false;

    /**
     * Whether the Markdown source of the item may go with the large fields (`withSource()`)
     */
    protected bool $serializeSource = true;

    /**
     * Serialize the large fields too (for single-item responses and edit forms, not for lists).
     */
    final public function withLargeFields(bool $serializeLargeFields = true): static
    {
        $this->serializeLargeFields = $serializeLargeFields;

        return $this;
    }

    /**
     * Whether the Markdown source of the item goes with the large fields: a page passes whether its reader may edit the item
     * (ADR 0044). The rendered HTML goes to every reader.
     */
    final public function withSource(bool $serializeSource): static
    {
        $this->serializeSource = $serializeSource;

        return $this;
    }

    /**
     * Whether this answer holds the Markdown source of an item of the community: with the large fields, when the page did not
     * leave it out, and only for a member of the community (the editor of a member reads it; a visitor and a person who is
     * not a member get the HTML only, ADR 0044)
     */
    final protected function sendsSource(Request $request, int $communityId): bool
    {
        return $this->serializeLargeFields && $this->serializeSource && ReaderMembership::isMember($request, $communityId);
    }

    /**
     * Whether this answer holds the Markdown source of an item that a list sends (a comment, a chat message, a direct
     * message), with the rule of the source of a post (ADR 0044): in the API to the members of the community (the editor of
     * a member reads it there), on a page to its author only (the only reader who edits it). A visitor and a person who is
     * not a member never get it; every reader gets the HTML
     */
    final protected function sendsSourceOfListedItem(Request $request, int $communityId, ?int $authorId): bool
    {
        if (! ReaderMembership::isMember($request, $communityId)) {
            return false;
        }

        $reader = $request->user();

        return $request->is(ApiRoutes::BASE_PATH.'/*') || ($reader instanceof User && $authorId !== null && $reader->id === $authorId);
    }
}
