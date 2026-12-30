<?php

namespace App\Support;

use App\Models\Community;
use App\Models\User;
use App\Support\Files\TextAddresses;
use App\Support\MarkdownGalleries\ImageGalleryExtension;
use App\Support\MarkdownHeadings\LowerHeadingsExtension;
use App\Support\MarkdownNewLines\NewLinesExtension;
use App\Support\MarkdownTasks\TaskNamesExtension;
use App\Support\MarkdownUploads\UploadImagesExtension;
use App\Support\MarkdownVideos\VideoEmbedExtension;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\Mention\Mention;
use League\CommonMark\Extension\Mention\MentionExtension;
use League\CommonMark\MarkdownConverter;

/**
 * Renders the Markdown that members write into HTML that is safe to show (ADR 0013).
 *
 * Raw HTML is escaped (never passed through), unsafe links (javascript:, vbscript:, file:, data: except images) are
 * removed, and links to other sites open in a new tab with rel="nofollow noopener noreferrer".
 * `@username` becomes a link to the member's profile when the username is a member of the community (#1177).
 * A YouTube or Vimeo link alone on its line becomes a click-to-load video (#1206, ADR 0031).
 * Images that follow each other form a gallery (#1207, ADR 0039).
 * An image that is an upload of this instance gets its size and its `srcset` (#1207, ADR 0040).
 * A text has no heading of level 1: the page has its own title (#1889).
 * A single Enter is a new line (#1581).
 * The box of a task has a name for a screen reader.
 */
final class Markdown
{
    /**
     * Characters of a username (Constants::ALLOWED_USER_USERNAME_CHARACTERS_REGEX), without delimiters.
     */
    public const string USERNAME_PATTERN = '[a-zA-Z0-9][a-zA-Z0-9-]{2,35}';

    private static ?MarkdownConverter $converter = null;

    /**
     * The host of the instance (`app.url`) in the kept converter: its links open in the same tab.
     */
    private static ?string $converterHost = null;

    /**
     * Members that `@username` may point to during the current rendering, by lowercase username.
     *
     * @var array<string, User>|null
     */
    private static ?array $mentionable = null;

    private static ?Community $mentionCommunity = null;

    /**
     * @var array<int, User> The members mentioned during the current rendering, by id
     */
    private static array $mentioned = [];

    /**
     * Whether the current rendering gives the images that are uploads their size and `srcset` (one query per text).
     */
    private static bool $imageSizes = true;

    /**
     * Whether the current rendering turns a video link alone on its line into a player. The converter is kept between
     * renderings, so the video extension reads this flag at render time.
     */
    private static bool $videos = true;

    /**
     * Whether the headings of the current rendering go under the title of the page
     */
    private static bool $lowersHeadings = true;

    /**
     * Whether a single line end of the current rendering is a new line for the readers
     */
    private static bool $newLines = true;

    /**
     * Render without mentions (`@name` stays text).
     *
     * @param  bool  $imageSizes  False to skip the query that finds the uploads of the images (a count of images needs none)
     * @param  bool  $videos  False to keep a video link as a link: the lock screen of a space has no player (#1421, ADR 0082)
     * @param  bool  $lowersHeadings  False for a text that holds the title of its page: a legal page (#1889)
     * @param  bool  $newLines  False for a text whose line ends are only a wrap of its source, not the ones that a person typed: a
     *                          captured article, a legal page (#1581)
     */
    public static function render(
        string $markdown,
        bool $imageSizes = true,
        bool $videos = true,
        bool $lowersHeadings = true,
        bool $newLines = true,
    ): string {
        $previousImageSizes = self::$imageSizes;
        $previousVideos = self::$videos;
        $previousLowersHeadings = self::$lowersHeadings;
        $previousNewLines = self::$newLines;
        self::$imageSizes = $imageSizes;
        self::$videos = $videos;
        self::$lowersHeadings = $lowersHeadings;
        self::$newLines = $newLines;

        try {
            // Also for the preview of a text that is not stored: its images have the address of the instance
            return trim(self::converter()->convert(TextAddresses::renew($markdown))->getContent());
        } finally {
            self::$imageSizes = $previousImageSizes;
            self::$videos = $previousVideos;
            self::$lowersHeadings = $previousLowersHeadings;
            self::$newLines = $previousNewLines;
        }
    }

    public static function imageSizesEnabled(): bool
    {
        return self::$imageSizes;
    }

    public static function videosEnabled(): bool
    {
        return self::$videos;
    }

    public static function lowersHeadings(): bool
    {
        return self::$lowersHeadings;
    }

    public static function newLinesStay(): bool
    {
        return self::$newLines;
    }

    /**
     * Render with the mentions of the members of a community, and return the mentioned members.
     */
    public static function renderWithMentions(string $markdown, Community $community): RenderedMarkdown
    {
        self::$mentionable = self::mentionableMembers($markdown, $community);
        self::$mentionCommunity = $community;
        self::$mentioned = [];

        try {
            $html = self::render($markdown);

            return new RenderedMarkdown($html, self::mentionedMembers());
        } finally {
            self::$mentionable = null;
            self::$mentionCommunity = null;
            self::$mentioned = [];
        }
    }

    /**
     * The members of the community whose username appears after an @ in the text (one query).
     *
     * @return array<string, User>
     */
    private static function mentionableMembers(string $markdown, Community $community): array
    {
        preg_match_all('/(?<![\w@\/])@('.self::USERNAME_PATTERN.')/', $markdown, $matches);
        $usernames = array_values(array_unique(array_map('strtolower', $matches[1])));

        if ($usernames === []) {
            return [];
        }

        $members = User::query()
            ->whereIn(\DB::raw('lower(username)'), $usernames)
            ->where(function ($query) use ($community) {
                $query->where('id', $community->owner_id)
                    ->orWhereIn('id', $community->users()->select('users.id'));
            })
            ->get();

        $result = [];
        foreach ($members as $member) {
            $result[strtolower($member->username)] = $member;
        }

        return $result;
    }

    /**
     * The members that the mention callback linked during the current rendering.
     *
     * @return list<User>
     */
    private static function mentionedMembers(): array
    {
        return array_values(self::$mentioned);
    }

    private static function linkMention(Mention $mention): ?Mention
    {
        $member = self::$mentionable[strtolower($mention->getIdentifier())] ?? null;

        if ($member === null || self::$mentionCommunity === null) {
            // Not a member of the community (or rendering without mentions): the text stays as written
            return null;
        }

        self::$mentioned[$member->id] = $member;
        $mention->setUrl(route('members.show', ['communitySlug' => self::$mentionCommunity->slug, 'username' => $member->username], false));
        $mention->data->set('attributes/class', 'mention');

        return $mention;
    }

    private static function converter(): MarkdownConverter
    {
        $appUrl = config('app.url');
        $urlHost = is_string($appUrl) ? parse_url($appUrl, PHP_URL_HOST) : null;
        $appHost = is_string($urlHost) ? $urlHost : null;

        // The converter is kept for the address that it was built with, never for another one
        if (self::$converter !== null && self::$converterHost === $appHost) {
            return self::$converter;
        }

        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
            'external_link' => [
                'internal_hosts' => $appHost !== null ? [$appHost] : [],
                'open_in_new_window' => true,
                'nofollow' => 'external',
                'noopener' => 'external',
                'noreferrer' => 'external',
            ],
            'mentions' => [
                'member' => [
                    'prefix' => '@',
                    'pattern' => self::USERNAME_PATTERN,
                    'generator' => static fn (Mention $mention): ?Mention => self::linkMention($mention),
                ],
            ],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new GithubFlavoredMarkdownExtension);
        $environment->addExtension(new ExternalLinkExtension);
        $environment->addExtension(new MentionExtension);
        $environment->addExtension(new VideoEmbedExtension);
        $environment->addExtension(new ImageGalleryExtension);
        $environment->addExtension(new UploadImagesExtension);
        $environment->addExtension(new LowerHeadingsExtension);
        $environment->addExtension(new NewLinesExtension);
        $environment->addExtension(new TaskNamesExtension);

        self::$converterHost = $appHost;

        return self::$converter = new MarkdownConverter($environment);
    }
}
