<?php

namespace App\Contracts\Notifications;

use App\Models\Community;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * The data of the "Catch up" card (#1476, ADR 0048, design 5.5): at most 5 lines, in this order, each with what the client
 * needs to show two lines of text and to open the item.
 *
 * - `needs_you`: up to 2 open notifications of levels 0 and 1 of the member in the community, newest first
 * - `announcement`: up to 2 posts of other members in the discussion spaces where only the moderators post, since the date
 * - `thread`: 1 line for the thread with the most new comments since the date, among the posts that the member follows and
 *   the posts of the spaces at "Everything"
 *
 * A `needs_you` line about an event that the member answered (#1482) also gives `notification_kind`, `event_change`,
 * `event_starts_at` and `event_ends_at`, so that the card writes what happened ("Cancelled: <title>"); they are null for
 * every other line, but for the `notification_kind` of a new owner (#1910) and of a replay that is gone (#1941), which says
 * where the line leads to. A `needs_you` line about a report or a decision on a report (#1480), a full storage (#1909) or
 * a full community (#1910) gives its whole text in `message`, null for every other line.
 *
 * `has_more` is true when a source holds more than what is shown. The answer never holds a count of missed things. Every
 * line passes the reading rule of the member, and nothing of an author whom the member blocked shows. No text is stored.
 *
 * @phpstan-type Target array{post_slug: ?string, post_cuid: ?string, comment_cuid: ?string, chat_message_cuid: ?string, thread_cuid: ?string, resource_cuid: ?string, resource_slug: ?string, page_slug: ?string, event_cuid: ?string, event_slug: ?string, report_cuid: ?string, decision_cuid: ?string, moderation_case_cuid: ?string, storage_alert_cuid?: ?string, access_group_cuid: ?string, ownership_offer_cuid?: string, member_alert_cuid?: string, program_slug?: string, cohort_slug?: string}
 * @phpstan-type Line array{kind: 'needs_you'|'announcement'|'thread', message: ?string, title: ?string, excerpt: string, space: array{cuid: string, slug: string, name: string}|null, author: array{cuid: string, name: string, username: string, avatar_url: string|null}|null, date: CarbonInterface, target: Target, notification_kind: ?string, event_change: ?string, event_starts_at: ?CarbonInterface, event_ends_at: ?CarbonInterface, access: ?array{group: array{cuid: string, name: string}, ends_at: ?string}, in_the_replay: ?bool}
 */
interface BuildsCatchUp
{
    /**
     * @param  array<mixed>  $input  `since`: a date `YYYY-MM-DD`, not in the future, at most 366 days back
     * @return array{lines: list<Line>, has_more: bool}
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function build(User $user, Community $community, array $input): array;
}
