<?php

namespace App\Http\Controllers\API;

use App\Constants;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Support\Markdown;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * Markdown preview for the editors: the same rendering as the saved content (App\Support\Markdown).
 */
class MarkdownApiController extends Controller
{
    use ApiResponses;

    /**
     * Render Markdown to safe HTML.
     */
    #[BodyParameter('markdown', description: 'Markdown to render', required: true, type: 'string')]
    #[BodyParameter('community_cuid', description: 'Community of the text: @username of its members become links', required: false, type: 'string')]
    #[BodyParameter('videos', description: 'False renders as the text of a lock screen: a video link stays a link, and no mention becomes a link (default true: a video link alone on its line becomes a player)', required: false, type: 'boolean')]
    final public function preview(Request $request): JsonResponse
    {
        /** @var array{markdown: string|null, community_cuid?: string|null, videos?: bool} $validated */
        $validated = Validator::make($request->only(['markdown', 'community_cuid', 'videos']), [
            'markdown' => ['present', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_POST_BODY],
            'community_cuid' => ['sometimes', 'nullable', 'string'],
            'videos' => ['sometimes', 'boolean:strict'],
        ])->validate();

        $markdown = $validated['markdown'] ?? '';
        $community = filled($validated['community_cuid'] ?? null) ? Community::where('cuid', $validated['community_cuid'])->first() : null;
        // The text of a lock screen (#1421): no video player and no mention link, as its save renders it
        if (($validated['videos'] ?? true) === false) {
            return self::success('Preview', null, ['html' => Markdown::render($markdown, videos: false)]);
        }

        // Mentions only resolve for members of the community
        $html = $community !== null && Gate::check('view', $community)
            ? Markdown::renderWithMentions($markdown, $community)->html
            : Markdown::render($markdown);

        return self::success('Preview', null, ['html' => $html]);
    }
}
