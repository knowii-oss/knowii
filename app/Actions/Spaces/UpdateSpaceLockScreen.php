<?php

namespace App\Actions\Spaces;

use App\Constants;
use App\Contracts\Spaces\UpdatesSpaceLockScreens;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\Space;
use App\Models\SpaceLockScreen;
use App\Models\Upload;
use App\Models\User;
use App\Rules\MaxMarkdownImages;
use App\Support\Markdown;
use App\Support\PlainText;
use App\Support\RightOfNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Replaces the lock screen of a space and the switch "Show to members without access, with a lock" in one write (#1421,
 * ADR 0082). The switch is accepted on a space for access groups of a shared community only; the text is stored on any
 * space, as a draft while the switch is off. The text is Markdown, rendered without mention links and without video
 * players: the members without access read it.
 */
class UpdateSpaceLockScreen implements UpdatesSpaceLockScreens
{
    public const string SHOW_LOCKED_MESSAGE = 'Only a space for access groups can be shown with a lock';

    public const string IMAGE_MESSAGE = 'Choose an image uploaded in this community';

    /**
     * The message of a link of a way in that is not a full http or https address (design 6.5, point 4). WARNING: the same
     * words as WAY_IN_URL_MESSAGE (space-lock-screen.schema.ts)
     */
    public const string WAY_IN_URL_MESSAGE = 'Use an address that starts with http:// or https://';

    /**
     * The names of the fields as the editor shows them, for the messages that have no words of their own
     */
    private const array ATTRIBUTES = [
        'title' => 'title',
        'body' => 'text',
        'image_alt' => 'image description',
        'ways_in' => 'ways in',
        'ways_in.*' => 'way in',
        'ways_in.*.name' => 'name',
        'ways_in.*.text' => 'short text',
        'ways_in.*.url' => 'link',
    ];

    /**
     * The messages of the rules that a person meets in the editor, in the words of the editor (design 6.5, point 4).
     * WARNING: the same words as lockScreenFormSchema (space-lock-screen.schema.ts)
     *
     * @return array<string, string>
     */
    private static function messages(): array
    {
        return [
            'title.max' => 'The title is too long (maximum '.Constants::MAX_LENGTH_LOCK_SCREEN_TITLE.' characters)',
            'body.max' => 'The text is too long (maximum '.Constants::MAX_LENGTH_LOCK_SCREEN_BODY.' characters)',
            'image_alt.max' => 'The image description is too long (maximum '.Constants::MAX_LENGTH_LOCK_SCREEN_IMAGE_ALT.' characters)',
            'ways_in.max' => 'Add '.Constants::MAX_LOCK_SCREEN_WAYS_IN.' ways in at most',
            'ways_in.*.name.required' => 'Enter the name of the way in',
            'ways_in.*.name.max' => 'The name is too long (maximum '.Constants::MAX_LENGTH_WAY_IN_NAME.' characters)',
            'ways_in.*.text.max' => 'The short text is too long (maximum '.Constants::MAX_LENGTH_WAY_IN_TEXT.' characters)',
            'ways_in.*.url.required' => self::WAY_IN_URL_MESSAGE,
            'ways_in.*.url.url' => self::WAY_IN_URL_MESSAGE,
            'ways_in.*.url.max' => 'The link is too long (maximum '.Constants::MAX_LENGTH_SPACE_URL.' characters)',
        ];
    }

    final public function update(User $user, Space $space, array $input): SpaceLockScreen
    {
        // The people who manage the spaces and read this one (#1325)
        Gate::forUser($user)->authorize('manageLockScreen', $space);

        Log::info('Processing request to update the lock screen of a space', ['space' => $space->cuid]);

        $community = $space->community;

        PlainText::clean($input, ['title', 'image_alt']);
        if (is_array($input['ways_in'] ?? null)) {
            $input['ways_in'] = array_map(static function ($wayIn) {
                if (is_array($wayIn)) {
                    PlainText::clean($wayIn, ['name', 'text']);
                }

                return $wayIn;
            }, $input['ways_in']);
        }

        /** @var array{show_locked: bool, title?: string|null, body?: string|null, image_upload_cuid?: string|null, image_alt?: string|null, ways_in?: list<array{name: string, text: string|null, url: string}>} $validated */
        $validated = Validator::make($input, [
            'show_locked' => ['required', 'boolean:strict'],
            'title' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_LOCK_SCREEN_TITLE],
            'body' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_LOCK_SCREEN_BODY, new MaxMarkdownImages],
            'image_upload_cuid' => ['sometimes', 'nullable', 'string'],
            'image_alt' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_LOCK_SCREEN_IMAGE_ALT],
            // The whole list, in its order: a missing list is an empty one
            'ways_in' => ['sometimes', 'array', 'list', 'max:'.Constants::MAX_LOCK_SCREEN_WAYS_IN],
            // Exactly a name, a short text and an address: no other key
            'ways_in.*' => ['array:name,text,url'],
            'ways_in.*.name' => ['required', 'string', 'max:'.Constants::MAX_LENGTH_WAY_IN_NAME],
            'ways_in.*.text' => ['present', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_WAY_IN_TEXT],
            'ways_in.*.url' => ['required', 'string', Constants::RULE_WEB_ADDRESS, 'max:'.Constants::MAX_LENGTH_SPACE_URL],
        ], self::messages(), self::ATTRIBUTES)->validate();

        $showLocked = $validated['show_locked'];
        self::ensureSwitchAllowed($space, $showLocked);

        $imageId = self::imageId($space, $validated['image_upload_cuid'] ?? null);
        $body = blank($validated['body'] ?? null) ? null : (string) $validated['body'];
        $waysIn = array_map(static fn (array $wayIn): array => [
            'name' => $wayIn['name'],
            'text' => $wayIn['text'] ?? '',
            'url' => $wayIn['url'],
        ], $validated['ways_in'] ?? []);

        /** @var array{0: SpaceLockScreen, 1: bool} $written */
        $written = DB::transaction(function () use ($user, $space, $community, $validated, $body, $imageId, $waysIn, $showLocked): array {
            RightOfNow::lockSpace($user, $space, 'manageLockScreen');
            // The space is read again under the lock of its row: a change of visibility and a write of the lock screen at the
            // same moment both answer, one after the other, and two first writes of the lock screen give one row
            $current = Space::query()->whereKey($space->id)->lockForUpdate()->firstOrFail(['id', 'visibility', 'show_locked']);
            $space->visibility = $current->visibility;
            $space->show_locked = $current->show_locked;
            $space->syncOriginalAttributes(['visibility', 'show_locked']);
            self::ensureSwitchAllowed($space, $showLocked);
            $changed = $space->show_locked !== $showLocked;

            $lockScreen = SpaceLockScreen::query()->firstOrNew(['space_id' => $space->id], ['community_id' => $community->id]);
            $lockScreen->fill([
                'title' => $validated['title'] ?? null,
                'body' => $body,
                'body_html' => $body === null ? null : Markdown::render($body, videos: false),
                'image_upload_id' => $imageId,
                'image_alt' => $validated['image_alt'] ?? null,
                'ways_in' => $waysIn,
            ]);
            $lockScreen->save();
            $lockScreen->syncUploads();

            $space->update(['show_locked' => $showLocked]);

            return [$lockScreen, $changed];
        });
        [$lockScreen, $changed] = $written;

        // The navigation of the members without access changes; nobody gains or loses a read, so no live connection ends
        if ($changed) {
            SpaceTreeChanged::dispatch($community->cuid);
        }

        Log::info('Lock screen of a space updated', ['space' => $space->cuid, 'show_locked' => $showLocked]);

        return $lockScreen->setRelation('space', $space);
    }

    /**
     * Whether the space may show locked: a space for access groups of a shared community. The editor offers the switch only
     * then (design 6.5, point 4)
     */
    public static function switchAllowed(Space $space): bool
    {
        return $space->visibility === KnowiiSpaceVisibility::Groups && $space->community->visibility !== KnowiiCommunityVisibility::Personal;
    }

    /**
     * The switch is accepted on a space for access groups of a shared community only
     *
     * @throws ValidationException
     */
    private static function ensureSwitchAllowed(Space $space, bool $showLocked): void
    {
        if ($showLocked && ! self::switchAllowed($space)) {
            throw ValidationException::withMessages(['show_locked' => self::SHOW_LOCKED_MESSAGE]);
        }
    }

    /**
     * The image: an upload of the same community (from `POST communities/{community}/uploads`). Null removes it.
     */
    private static function imageId(Space $space, ?string $cuid): ?int
    {
        if ($cuid === null || trim($cuid) === '') {
            return null;
        }

        $id = Upload::query()->where('cuid', $cuid)->where('community_id', $space->community_id)->value('id');
        if (! is_int($id)) {
            throw ValidationException::withMessages(['image_upload_cuid' => self::IMAGE_MESSAGE]);
        }

        return $id;
    }
}
