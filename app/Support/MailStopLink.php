<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Models\Community;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * The stop link of a notification email (#1478, ADR 0054, owner decision 7): a permanent signed address of `mail.stop.show`
 * with the cuid of the account, the groups of the mail (one mail can hold several, #1393) and, for a mail about one
 * community, its cuid. It is never a stored token. One builder for the `List-Unsubscribe` header and the footer link, so they
 * cannot differ. The signature covers the path and the query, not the method: the same address serves the GET of the page
 * and the one-click POST (RFC 8058). It is signed with `APP_KEY` (`APP_PREVIOUS_KEYS` keeps the old links valid after a
 * change of the key). A notification mail builds it when it is sent, never in its queued job (ADR 0064 point 11).
 *
 * After an action, the server gives the address of the result (result()): it holds what the page did and when. The page
 * reads its state from this address and never from the choices of the account, so a link has one answer for every account
 * (#1393, ADR 0084).
 */
final readonly class MailStopLink
{
    public const string RESULT_STOPPED = 'stopped';

    public const string RESULT_UNDONE = 'undone';

    public const string SEPARATOR = ',';

    /**
     * The groups of the mail, in the order of the enum: one list of groups has one address
     *
     * @var list<KnowiiNotificationEmailGroup>
     */
    public array $groups;

    /**
     * @param  list<KnowiiNotificationEmailGroup>  $groups
     */
    public function __construct(public string $userCuid, array $groups, public ?string $communityCuid = null)
    {
        $this->groups = KnowiiNotificationEmailGroup::inOrder($groups);
    }

    /**
     * @param  list<KnowiiNotificationEmailGroup>  $groups
     */
    public static function for(User $user, array $groups, ?Community $community = null): self
    {
        return new self($user->cuid, $groups, $community?->cuid);
    }

    /**
     * The link of a request whose signature is checked. Null when it names no account, no group, or a group that does not
     * exist
     */
    public static function fromRequest(Request $request): ?self
    {
        [$user, $value, $community] = [$request->query('user'), $request->query('group'), $request->query('community')];
        $groups = [];
        foreach (is_string($value) ? explode(self::SEPARATOR, $value) : [] as $name) {
            $group = KnowiiNotificationEmailGroup::tryFrom($name);
            if ($group === null) {
                return null;
            }
            $groups[] = $group;
        }

        return ! is_string($user) || $user === '' || $groups === [] ? null : new self($user, $groups, is_string($community) ? $community : null);
    }

    /**
     * The moment of the action that the address holds, or null
     */
    public static function momentOf(Request $request): ?CarbonImmutable
    {
        $at = $request->query('at');

        return is_string($at) && ctype_digit($at) ? CarbonImmutable::createFromTimestamp((int) $at) : null;
    }

    /**
     * The address of a result still shows it, and the undo still acts: the action was less than Constants::MAIL_STOP_UNDO_HOURS
     * ago
     */
    public static function isFresh(CarbonInterface $at): bool
    {
        return $at->greaterThan(now()->subHours(Constants::MAIL_STOP_UNDO_HOURS));
    }

    /**
     * The link of the mail
     */
    public function address(): string
    {
        return URL::signedRoute('mail.stop.show', $this->parameters());
    }

    /**
     * The page after an action of the page: RESULT_STOPPED or RESULT_UNDONE
     */
    public function result(string $result, CarbonInterface $at): string
    {
        return URL::signedRoute('mail.stop.show', $this->parameters() + ['result' => $result, 'at' => $at->getTimestamp()]);
    }

    /**
     * The undo of the stop of this moment. The address says nothing about the state before the stop: the row of the group
     * holds it (#1393, ADR 0084)
     */
    public function undo(CarbonInterface $at): string
    {
        return URL::signedRoute('mail.stop.undo', $this->parameters() + ['at' => $at->getTimestamp()]);
    }

    /**
     * @return array{user: string, group: string, community?: string}
     */
    private function parameters(): array
    {
        $values = array_map(static fn (KnowiiNotificationEmailGroup $group): string => $group->value, $this->groups);

        return ['user' => $this->userCuid, 'group' => implode(self::SEPARATOR, $values)] + ($this->communityCuid === null ? [] : ['community' => $this->communityCuid]);
    }
}
