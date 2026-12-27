<?php

namespace App\Http\Controllers\API;

use App\Contracts\Spaces\UpdatesSpaceLockScreens;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceLockScreen;
use App\Models\User;
use App\Support\AccessReasonFor;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The lock screen of a space for access groups (#1421, ADR 0082): what its managers write for the members of the community
 * who cannot read the space, and the switch that shows the space to them with a lock. The people who manage the spaces and
 * read the space write it (the owner, the admins and the moderators with "manage spaces"); the members who see the space
 * locked read it. Any other space that the reader cannot read answers as every route under a space: 403 for a member of
 * the community, the answer of a space that does not exist for a person who is not a member.
 */
class SpaceLockScreenApiController extends Controller
{
    use ApiResponses;

    /**
     * Read the lock screen of a space.
     *
     * The members of the community who see the space locked read it, and the people who write it. Every reader: `space`
     * (the locked shape of the space: `cuid`, `name`, `slug`, `emoji`, `type`, `space_group_cuid` and `locked`, always
     * true), `title` (the name of the space when no title is written), `body_html` (the text, rendered without mention
     * links and without video players; empty when there is none), `image` (`url`, `width`, `height`, `srcset` (null when
     * the upload has no smaller version), `sizes` (the `sizes` of the image, null without `srcset`), `alt`; null when there
     * is no image) and `ways_in` (a list of `name`, `text` and
     * `url`, in their order). The people who write it also get `body` (the Markdown source), `image_upload_cuid`,
     * `show_locked` and `updated_at` (null when nothing was written yet). A member who reads the space and does not write
     * its lock screen gets 404: there is no lock screen for them. The lessons of the space that every member reads are at
     * `GET /communities/{community}/free-previews?space=`, with the cuid of this space. `metadata.access` (#1452): the access
     * groups that open the space and that the reader had, or that open for them later, each with its `group`, its `state`
     * (`starts`, `ended` or `had`) and `at`.
     *
     * @throws AuthenticationException
     */
    final public function show(Request $request, Community $community, Space $lockedSpace): JsonResponse
    {
        $user = self::user($request);
        if (! Gate::forUser($user)->any(['viewLocked', 'manageLockScreen'], $lockedSpace)) {
            throw (new ModelNotFoundException)->setModel(SpaceLockScreen::class);
        }

        return self::success('Lock screen', ['access' => AccessReasonFor::ofLockedSpace($user, $lockedSpace)], SpaceLockScreen::ofSpace($lockedSpace)->toResource()->withLargeFields());
    }

    /**
     * Replace the lock screen of a space and its switch.
     *
     * One write for both. `PUT` replaces the whole: a field that is not sent is
     * emptied. `show_locked: true` is accepted on a space for access groups of a shared community only (400 otherwise); the
     * text is stored on any space, as a draft while the switch is off. Answers the lock screen as its writers read it.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('show_locked', description: 'Show the space to the members without access, with a lock (a strict boolean). True only on a space for access groups of a shared community', required: true, type: 'boolean', example: true)]
    #[BodyParameter('title', description: 'One line of plain text, 100 characters at most; empty or null: the name of the space', required: false, type: 'string', example: 'The advanced course')]
    #[BodyParameter('body', description: 'The text, in Markdown, 5 000 characters at most. Rendered without mention links and without video players. Write it for the members of the community who cannot read the space', required: false, type: 'string')]
    #[BodyParameter('image_upload_cuid', description: 'The cuid of an image uploaded in this community (POST communities/{community}/uploads); null removes the image', required: false, type: 'string')]
    #[BodyParameter('image_alt', description: 'The text of the image, 125 characters at most; empty: a decorative image', required: false, type: 'string')]
    #[BodyParameter('ways_in', description: 'The ways in, 5 at most, in their order. Each item has exactly name (1 to 80 characters), text (0 to 200 characters of plain text) and url (an http or https address, 2 048 characters at most)', required: false, type: 'array')]
    final public function update(Request $request, Community $community, Space $lockedSpace): JsonResponse
    {
        $input = $request->only(['show_locked', 'title', 'body', 'image_upload_cuid', 'image_alt', 'ways_in']);
        $lockScreen = app(UpdatesSpaceLockScreens::class)->update(self::user($request), $lockedSpace, $input);

        return self::success('Lock screen saved', null, SpaceLockScreen::ofSpace($lockScreen->space->refresh())->toResource()->withLargeFields());
    }

    /**
     * @throws AuthenticationException
     */
    private static function user(Request $request): User
    {
        return $request->user() ?? throw new AuthenticationException;
    }
}
