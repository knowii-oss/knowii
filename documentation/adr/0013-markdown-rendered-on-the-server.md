# 0013. Member content is Markdown, rendered to safe HTML on the server

- Status: Accepted
- Date: 2026-11-09
- Issue: #1174

## Context

Members write posts, comments, chat messages, direct messages and pages. The content must support basic formatting (bold, links, lists, code, tables), must never let a member inject HTML or scripts into another member's page, and must look the same in the editor preview, on the page, in emails and in the API.

## Decision

1. Members write **Markdown**. The source is stored as written (`body`), so it can be edited again.
2. The server renders it once, when it is saved, with `App\Support\Markdown` (league/commonmark: CommonMark and GitHub Flavored Markdown), and stores the HTML (`body_html`):
   - raw HTML in the Markdown is **escaped**, never passed through (`html_input: escape`),
   - unsafe links (`javascript:`, `vbscript:`, `file:`) are removed (`allow_unsafe_links: false`),
   - links to other sites open in a new tab with `rel="nofollow noopener noreferrer"`.
3. The front-end shows `body_html` with `<MarkdownContent>` (the only `dangerouslySetInnerHTML` of the app) and never renders Markdown itself.
4. The editor preview calls `POST /api/v1/markdown/preview`, which uses the same renderer, so the preview equals the result.
5. Extensions live in the same renderer. Mentions (#1177): `@username` becomes a link to the member page only when the username is a member of the community of the text (`Markdown::renderWithMentions()`, one query for the candidates); other `@names` stay text. Image uploads (#1178) come next.
6. An image in a text is an uploaded image or an image of an http(s) address (2026-12-18). The two image renderers (`InlineImageRenderer` and `ImageGalleryRenderer`, with `App\Support\MarkdownUploads\ImageAddress`) show an image only when its address is http, https or a path. Any other address (`data:`, `blob:`, `javascript:`, ...) shows the alternative text of the image as text: inside a sentence in its place, in a gallery after the grid. The Content Security Policy names the hosts of the images ([ADR 0007](0007-strict-content-security-policy.md)).
7. A page has one main title, its own (#1889, 2026-12-26). When a text has a heading of level 1, all its headings go one level down (`App\Support\MarkdownHeadings\LowerHeadingsExtension`; the lowest level is 6). A text that starts at level 2 stays as it is. The text of a legal page holds the title of its page: `LegalPages` renders it with `lowersHeadings: false`.
8. A single line end in a text that a person typed is a new line for the readers (#1581, 2026-12-29), as the field shows it (`App\Support\MarkdownNewLines\NewLinesExtension`). Only the output changes: images on lines that follow each other stay a gallery, and an image has its own line already. A text whose line ends are only a wrap of its source keeps the rule of Markdown, which joins them: a captured article and a legal page (`newLines: false`), and an import of such a text. A block that starts with a tag (`<note>`) shows as text, with its lines joined.
9. The box of a task (`- [x] milk`) has the name "Done" for a screen reader, checked or not (`App\Support\MarkdownTasks\TaskNamesExtension`, 2026-12-30).

## Consequences

1. Changing the renderer does not change stored HTML: re-render the stored Markdown with a command (to write when needed).
2. The Content Security Policy stays the second line of defense ([ADR 0007](0007-strict-content-security-policy.md)): even rendered HTML cannot load scripts or styles from other origins.
3. Tests cover the escaping of scripts, event handlers, iframes, styles and unsafe links (`tests/Unit/MarkdownTest.php`), and the addresses of the images (`tests/Feature/MarkdownImageAddressesTest.php`).
4. A change of the rule of point 6, 7 or 9 applies to the stored HTML after `php artisan content:render-again` (ADR 0040): an instance with content runs it after the upgrade. Point 8 needs no such run: a text of before keeps its look until it is made again for another reason.

## Alternatives considered

1. Render Markdown in the browser (react-markdown): every client (emails, API consumers, the MCP server) would need the same renderer and the same safety rules.
2. A rich-text (WYSIWYG) editor storing HTML: needs an HTML sanitizer on every input, and the stored format is harder to edit by hand and to export.
3. Render on each read: costs CPU on every page view for no gain.
