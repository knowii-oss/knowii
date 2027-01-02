<?php

namespace App\Actions\Users;

use App\Constants;
use App\Contracts\Users\ExportsUsers;
use App\Enums\KnowiiCohortState;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiReplayState;
use App\Enums\KnowiiReportItemKind;
use App\Exceptions\StorageUnavailableException;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\ChatMessage;
use App\Models\ChatRead;
use App\Models\Cohort;
use App\Models\CohortHost;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\CommunityJoinBlock;
use App\Models\CommunityMember;
use App\Models\CommunityPlanGrant;
use App\Models\CommunityResource;
use App\Models\EmailSuppression;
use App\Models\Event;
use App\Models\EventAnswer;
use App\Models\InvitationImportRow;
use App\Models\InviteLinkUse;
use App\Models\LessonProgress;
use App\Models\MailDelivery;
use App\Models\MailDeliveryItem;
use App\Models\MemberTag;
use App\Models\Mention;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\NotificationEmailChoice;
use App\Models\NotificationEmailCommunityStop;
use App\Models\NotificationEmailSetting;
use App\Models\NotificationFollow;
use App\Models\NotificationSpaceLevel;
use App\Models\OwnershipOffer;
use App\Models\Page;
use App\Models\Post;
use App\Models\ProgramEnrolment;
use App\Models\ProgramMark;
use App\Models\QuizResult;
use App\Models\Reaction;
use App\Models\RecordingPerson;
use App\Models\Replay;
use App\Models\ReplayRequest;
use App\Models\Report;
use App\Models\RoomSession;
use App\Models\Space;
use App\Models\SpaceVisit;
use App\Models\Upload;
use App\Models\User;
use App\Models\UserEntitlement;
use App\Models\UserIdentity;
use App\Support\ExportFolder;
use App\Support\ExportRoom;
use App\Support\Files\FilePlaces;
use App\Support\Files\TextAddresses;
use App\Support\ItemReaders;
use App\Support\JsonExportFile;
use App\Support\LegalPages;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use ZipArchive;

/**
 * Exports the data of a member to one zip file (#1343): the copy of the data that the privacy policy promises (section
 * 8, GDPR art. 12(3), 15 and 20). The operator runs `php artisan users:export` on the request of the member.
 *
 * - JSON files with `format_version` 1, the avatar and the uploaded images, and a README.
 * - Only what is about the member or what the member wrote. Never what other members wrote: a comment shows the
 *   cuid and the title of its post, a direct message shows only the messages of the member.
 * - Public identifiers are cuids. Never the internal ids, the password hash, the tokens, the two-factor secrets, the
 *   session payload, the "remember me" token nor the rendered HTML (derived from the Markdown).
 * - The file is a copy of personal data: `retention:prune` deletes it after `retention.exports_days`.
 *
 * @phpstan-import-type Row from JsonExportFile
 */
final class ExportUser implements ExportsUsers
{
    private const int CHUNK = 200;

    /**
     * The communities that the lists name, by internal id: the cuid, the name and the slug
     *
     * @var array<int, array{cuid: string, name: string, slug: string}|null>
     */
    private array $communities = [];

    /**
     * The stored files to put in the zip file: the entry name, with the temporary copy
     *
     * @var array<string, string>
     */
    private array $files = [];

    private ExportFolder $folder;

    private bool $withPlans = false;

    final public function export(User $user): string
    {
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $user->username) ?? 'member';
        $archive = 'user-'.$name.'-'.now()->format('Ymd-His').'.zip';
        $this->files = [];
        $this->communities = [];
        $this->withPlans = $this->plansOf($user)->exists();
        $this->folder = ExportFolder::open();

        try {
            // No row has the size of an avatar
            [$disk, $path] = $this->avatarOf($user);
            $avatar = $disk === null ? 0 : (int) FilePlaces::find($disk, $path)?->size();
            app(ExportRoom::class)->assertRoom((int) Upload::query()->where('user_id', $user->id)->sum('size_bytes') + $avatar);

            $json = [
                'account.json' => [$this->accountHead($user), [
                    'connected_accounts' => $this->connectedAccounts($user),
                    'entitlements' => $this->entitlements($user),
                    'email_choices' => $this->emailChoices($user),
                    'email_community_stops' => $this->emailCommunityStops($user),
                ]],
                'memberships.json' => [[], [
                    'memberships' => $this->memberships($user),
                    'owned_communities' => $this->ownedCommunities($user),
                    'access_groups' => $this->accessGroups($user),
                    'member_tags' => $this->memberTags($user),
                    'invitations' => $this->invitations($user),
                    'invitations_sent' => $this->invitationsSent($user),
                    'invitation_import_rows' => $this->invitationImportRows($user),
                    'join_blocks' => $this->joinBlocks($user),
                    'ownership_offers' => $this->ownershipOffers($user),
                    'invite_link_uses' => $this->inviteLinkUses($user),
                ]],
                'activity.json' => [[], [
                    'lessons_done' => $this->lessonsDone($user),
                    'quiz_results' => $this->quizResults($user),
                    'programs' => $this->programs($user),
                    'program_marks' => $this->programMarks($user),
                    'cohorts_led' => $this->cohortsLed($user),
                    'cohorts' => $this->cohorts($user),
                    'cohort_places' => $this->cohortPlaces($user),
                    'event_answers' => $this->eventAnswers($user),
                    'live_sessions' => $this->liveSessions($user),
                    ...(RecordingPerson::query()->exists() ? ['recordings' => $this->recordings($user)] : []),
                    ...(ReplayRequest::query()->exists() ? ['replay_requests' => $this->replayRequests($user)] : []),
                    'chat_space_read_markers' => $this->chatSpaceReadMarkers($user),
                    'conversation_read_markers' => $this->conversationReadMarkers($user),
                    'blocked_members' => $this->blockedMembers($user),
                    'mentions_of_you' => $this->mentions($user),
                    'notifications' => $this->notifications($user),
                    'notification_follows' => $this->notificationFollows($user),
                    'notification_levels' => $this->notificationLevels($user),
                    'space_visits' => $this->spaceVisits($user),
                    'api_tokens' => $this->apiTokens($user),
                    'sessions' => $this->sessions($user),
                    'invitation_mails' => $this->invitationMails($user),
                    'mail_deliveries' => $this->mailDeliveries($user),
                    ...($this->withPlans ? ['plans_given_or_ended' => $this->plansGivenOrEnded($user)] : []),
                ]],
                'posts.json' => [[], ['posts' => $this->posts($user)]],
                'comments.json' => [[], ['comments' => $this->comments($user)]],
                'pages.json' => [[], ['pages' => $this->pages($user)]],
                'events.json' => [[], ['events' => $this->events($user)]],
                'chat-messages.json' => [[], ['chat_messages' => $this->chatMessages($user)]],
                'direct-messages.json' => [[], ['direct_messages' => $this->directMessages($user)]],
                'reactions.json' => [[], ['reactions' => $this->reactions($user)]],
                'resources.json' => [[], ['resources' => $this->resources($user)]],
                'uploads.json' => [[], ['uploads' => $this->uploads($user)]],
                'reports.json' => [[], [
                    'reports_you_sent' => $this->reportsSent($user),
                    'reports_about_you' => $this->reportsAboutYou($user),
                    'decisions_about_you' => $this->decisionsAboutYou($user),
                    'decisions_you_made' => $this->decisionsYouMade($user),
                ]],
            ];

            foreach ($json as $file => [$head, $lists]) {
                JsonExportFile::write($this->folder->path.'/'.$file, $head, $lists);
            }

            $this->zip(array_keys($json));
            $path = $this->folder->finish($archive);
        } catch (StorageUnavailableException $e) {
            throw $e->ofAnExport();
        } finally {
            $this->folder->close();
            $this->files = [];
            $this->communities = [];
        }

        Log::info('User exported', ['user' => $user->cuid]);

        return $path;
    }

    /**
     * The account and the profile
     *
     * @return array<string, Row>
     */
    private function accountHead(User $user): array
    {
        $profile = $user->profile()->first();
        $profileRow = [];
        if ($profile !== null) {
            $profileRow = [
                'cuid' => $profile->cuid,
                'name' => $profile->name,
                'username' => $profile->username,
                'headline' => $profile->headline,
                'email' => $profile->email,
                'bio' => $profile->bio,
                'location' => $profile->location,
                'phone' => $profile->phone,
            ];
            foreach (Constants::SOCIAL_MEDIA_LINK_PROPERTIES as $field) {
                $value = $profile->getAttribute($field);
                $profileRow[$field] = is_string($value) ? $value : null;
            }
            $profileRow['field_visibility'] = $profile->fieldVisibility();
            $profileRow['created_at'] = $this->date($profile->created_at);
            $profileRow['updated_at'] = $this->date($profile->updated_at);
        }

        return [
            'account' => [
                'cuid' => $user->cuid,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'email_verified_at' => $this->date($user->email_verified_at),
                // A new address that waits for its confirmation (#1706, ADR 0058), as it is stored, with the time of the request
                'pending_email' => is_string($pending = $user->getRawOriginal('pending_email')) ? $pending : null,
                'pending_email_requested_at' => $this->date($user->pending_email_requested_at),
                'two_factor_authentication' => $user->two_factor_confirmed_at !== null,
                'show_online_status' => $user->showsOnlineStatus(),
                // #1466: whether the other members find the member in the member list of their communities
                'show_in_member_list' => $user->showsInMemberList(),
                // Where I am (#1476, ADR 0048): the zone that the member chose, the date of the last visit (nobody else reads it) and
                // the switch of the pop-ups
                'time_zone' => $user->timeZone(),
                'last_visit_on' => $this->lastVisitOn($user),
                'notification_popups' => $user->showsNotificationPopups(),
                'avatar' => $this->collectAvatar($user),
                'created_at' => $this->date($user->created_at),
                'updated_at' => $this->date($user->updated_at),
            ],
            'profile' => $profileRow,
            // The suppression of the notification email after a report of the mail provider (#1478, ADR 0054)
            'email_delivery' => $this->emailDelivery($user),
            'email_settings' => $this->emailSettings($user),
        ];
    }

    /**
     * The accounts of OpenID Connect providers that the member connected (#1385, ADR 0045): the issuer, the identifier
     * of the member's own account at the provider (the subject: it is their data) and the dates. Never a token: none is
     * stored.
     *
     * @return Generator<int, Row>
     */
    private function connectedAccounts(User $user): Generator
    {
        foreach (UserIdentity::query()->where('user_id', $user->id)->lazyById(self::CHUNK) as $identity) {
            yield [
                'cuid' => $identity->cuid,
                'issuer' => $identity->issuer,
                'subject' => $identity->subject,
                'linked_at' => $this->date($identity->linked_at),
                'last_used_at' => $this->date($identity->last_used_at),
                'entitlements_checked_at' => $this->date($identity->entitlements_checked_at),
            ];
        }
    }

    /**
     * The entitlement keys that the sign-in provider reported for the member (#1386, ADR 0047): the issuer and the key. Only
     * the keys: no grant, source or date of the provider is stored.
     *
     * @return Generator<int, Row>
     */
    private function entitlements(User $user): Generator
    {
        foreach (UserEntitlement::query()->where('user_id', $user->id)->orderBy('issuer')->orderBy('key')->lazyById(self::CHUNK) as $entitlement) {
            yield [
                'issuer' => $entitlement->issuer,
                'key' => $entitlement->key,
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function memberships(User $user): Generator
    {
        foreach (CommunityMember::query()->where('user_id', $user->id)->lazyById(self::CHUNK) as $member) {
            yield [
                'cuid' => $member->cuid,
                ...$this->place($member->community_id, null),
                'role' => $member->role->value,
                // The "Getting started" card of the community (#1398): open, hidden or done, or null without a card
                'getting_started' => $member->getting_started?->value,
                'joined_at' => $this->date($member->created_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function ownedCommunities(User $user): Generator
    {
        foreach ($user->ownedCommunities()->lazyById(self::CHUNK) as $community) {
            yield [
                'cuid' => $community->cuid,
                'name' => $community->name,
                'slug' => $community->slug,
                'created_at' => $this->date($community->created_at),
            ];
        }
    }

    /**
     * The access groups of the member and why they have each one (#1452, ADR 0088), with the reasons that ended: so a group that
     * the member is not in any more is here too, without `joined_at`. No other person is named.
     *
     * @return Generator<int, Row>
     */
    private function accessGroups(User $user): Generator
    {
        $joined = $user->accessGroups()->ofPeople()->get()->keyBy('id');
        $grants = $user->accessGroupGrants()->whereNull('cohort_id')->with('accessGroup')->orderBy('starts_at')->orderBy('id')->get()->groupBy('access_group_id');
        $groups = [
            ...$joined->all(),
            ...array_filter(array_map(static fn ($reasons): ?AccessGroup => $reasons->first()?->accessGroup, $grants->diffKeys($joined)->all())),
        ];
        foreach ($groups as $group) {
            $current = $joined->get($group->id);
            yield [
                'cuid' => $group->cuid,
                'name' => $group->name,
                ...$this->place($group->community_id, null),
                'joined_at' => $current === null ? null : $this->pivotDate($current),
                'reasons' => array_map(fn (AccessGroupGrant $grant): array => [
                    'kind' => $grant->kind->value,
                    'starts_at' => $this->date($grant->starts_at),
                    'ends_at' => $this->date($grant->ends_at),
                    'access_days' => $grant->access_days,
                    'note' => $grant->note,
                    'ended_at' => $this->date($grant->endedAt()),
                ], array_values($grants->get($group->id)?->all() ?? [])),
            ];
        }
    }

    /**
     * The tags that the managers of a community put on the member (#1389, ADR 0060), of both visibilities: the member
     * reads here also the tags that no screen shows them. No other person is named.
     *
     * @return Generator<int, Row>
     */
    private function memberTags(User $user): Generator
    {
        foreach ($user->memberTags()->orderBy('member_tags.id')->get() as $tag) {
            yield [
                'cuid' => $tag->cuid,
                'name' => $tag->name,
                'visibility' => $tag->visibility->value,
                ...$this->place($tag->community_id, null),
                'tagged_at' => $this->pivotDate($tag),
            ];
        }
    }

    /**
     * The invitations sent to the email address of the member, compared without the case (an invitation stores the
     * address in lower case, an account can hold capitals), with the access groups and the member tags that each gives at
     * the join (#1390): both visibilities of a tag, the person has a right to their data (ADR 0060 decision 14)
     *
     * @return Generator<int, Row>
     */
    private function invitations(User $user): Generator
    {
        $invitations = CommunityInvitation::query()
            ->whereRaw('lower(email) = lower(?)', [$user->email])
            ->with(['accessGroups' => static fn ($query) => $query->orderByRaw('lower(access_groups.name)'), 'memberTags' => static fn ($query) => $query->orderByRaw('lower(member_tags.name)')]);
        foreach ($invitations->lazyById(self::CHUNK) as $invitation) {
            yield [
                'cuid' => $invitation->cuid,
                ...$this->place($invitation->community_id, null),
                'email' => $invitation->email,
                'role' => $invitation->role->value,
                'access_groups' => $invitation->accessGroups->map(static fn (AccessGroup $group): array => ['cuid' => $group->cuid, 'name' => $group->name])->values()->all(),
                'access_days' => $invitation->access_days,
                'member_tags' => $invitation->memberTags->map(static fn (MemberTag $tag): array => ['cuid' => $tag->cuid, 'name' => $tag->name])->values()->all(),
                // The join hides the member from the member lists (#1396)
                'hidden_from_member_list' => $invitation->hidden_from_member_list,
                // A report of the mail provider on the invitation email (#1478): when, and `hard` or `soft`
                'bounced_at' => $this->date($invitation->bounced_at),
                'bounce_type' => $invitation->bounce_type?->value,
                'created_at' => $this->date($invitation->created_at),
            ];
        }
    }

    /**
     * The invitations that the member sent and that nobody accepted yet (#1452): the address that they gave and what they chose. Never what the mail
     * provider reported or the choice of an import: both are data of the person whom they invited
     *
     * @return Generator<int, Row>
     */
    private function invitationsSent(User $user): Generator
    {
        foreach (CommunityInvitation::query()->where('invited_by_id', $user->id)->with(['accessGroups', 'memberTags'])->lazyById(self::CHUNK) as $invitation) {
            yield [
                'cuid' => $invitation->cuid,
                ...$this->place($invitation->community_id, null),
                'email' => $invitation->email,
                'role' => $invitation->role->value,
                'access_groups' => $invitation->accessGroups->map(static fn (AccessGroup $group): array => ['cuid' => $group->cuid, 'name' => $group->name])->values()->all(),
                'access_days' => $invitation->access_days,
                'member_tags' => $invitation->memberTags->map(static fn (MemberTag $tag): array => ['cuid' => $tag->cuid, 'name' => $tag->name])->values()->all(),
                'created_at' => $this->date($invitation->created_at),
            ];
        }
    }

    /**
     * The rows of the imports of invitations from a file with the address of the member, compared without the case (#1390,
     * ADR 0061): the community, the date, the result and the reason. No name of another person
     *
     * @return Generator<int, Row>
     */
    private function invitationImportRows(User $user): Generator
    {
        $rows = InvitationImportRow::query()->whereRaw('lower(email) = lower(?)', [$user->email])->with('invitationImport');
        foreach ($rows->lazyById(self::CHUNK) as $row) {
            yield [
                ...$this->place($row->invitationImport->community_id, null),
                'email' => $row->email,
                'hidden_from_member_list' => $row->hidden_from_member_list,
                'outcome' => $row->outcome->value,
                'reason' => $row->reason?->value,
                'created_at' => $this->date($row->created_at),
                'sent_at' => $this->date($row->sent_at),
            ];
        }
    }

    /**
     * The communities where a manager removed the member: they cannot join them again by themselves (#1486)
     *
     * @return Generator<int, Row>
     */
    private function joinBlocks(User $user): Generator
    {
        foreach (CommunityJoinBlock::query()->where('user_id', $user->id)->lazyById(self::CHUNK) as $block) {
            yield [
                ...$this->place($block->community_id, null),
                'removed_at' => $this->date($block->created_at),
            ];
        }
    }

    /**
     * The open questions about a new owner of a community (#1910): who asked, who was asked, and until when. Of the other person, the
     * username
     *
     * @return Generator<int, Row>
     */
    private function ownershipOffers(User $user): Generator
    {
        $offers = OwnershipOffer::query()->where(fn ($query) => $query->where('user_id', $user->id)->orWhere('owner_id', $user->id))->whereNotNull('user_id')->where('ends_at', '>', now())->with(['owner', 'member']);
        foreach ($offers->lazyById(self::CHUNK) as $offer) {
            yield [
                ...$this->place($offer->community_id, null),
                'asked_by' => $offer->owner->username,
                'member' => $offer->member?->username,
                'accept_member_role' => $offer->accept_member_role,
                'created_at' => $this->date($offer->created_at),
                'ends_at' => $this->date($offer->ends_at),
            ];
        }
    }

    /**
     * The joins of the member through an invite link (#1391, ADR 0062): the community, the link (its cuid and its name) and
     * the date. Never the token nor the address of the link
     *
     * @return Generator<int, Row>
     */
    private function inviteLinkUses(User $user): Generator
    {
        foreach (InviteLinkUse::query()->where('user_id', $user->id)->with('inviteLink')->lazyById(self::CHUNK) as $use) {
            yield [
                ...$this->place($use->inviteLink->community_id, null),
                'invite_link' => $use->inviteLink->cuid,
                'invite_link_name' => $use->inviteLink->name,
                'joined_at' => $this->date($use->created_at),
            ];
        }
    }

    /**
     * The title only while the person can read the lesson
     *
     * @return Generator<int, Row>
     */
    private function lessonsDone(User $user): Generator
    {
        $gate = Gate::forUser($user);
        foreach (LessonProgress::query()->where('user_id', $user->id)->with(['space.community', 'space.accessGroups', 'space.spaceGroup.accessGroups', 'page'])->lazyById(self::CHUNK) as $progress) {
            yield [
                ...$this->place($progress->community_id, $progress->space, $gate->allows('view', $progress->space)),
                'page' => $progress->page->cuid,
                // A free lesson is readable without its space (#1881)
                'page_title' => $gate->allows('view', $progress->page->setRelation('space', $progress->space)) ? $progress->page->title : null,
                'completed_at' => $this->date($progress->completed_at),
            ];
        }
    }

    /**
     * The programs that the person started (#1864). A program that is a draft again keeps its cuid here, without its title:
     * its words are for the people who write it
     *
     * @return Generator<int, Row>
     */
    private function programs(User $user): Generator
    {
        $gate = Gate::forUser($user);
        foreach (ProgramEnrolment::query()->where('user_id', $user->id)->with(['program.community', 'lastStep', 'lastPage'])->lazyById(self::CHUNK) as $enrolment) {
            yield [
                ...$this->place($enrolment->community_id, null),
                'program' => $enrolment->program->cuid,
                'program_title' => $gate->allows('view', $enrolment->program) ? $enrolment->program->title : null,
                'last_step' => $enrolment->lastStep?->cuid,
                // The lesson that was open last, when the step is a whole course (#1865)
                'last_lesson' => $enrolment->lastPage?->cuid,
                'started_at' => $this->date($enrolment->started_at),
                'last_activity_at' => $this->date($enrolment->last_activity_at),
                'completed_at' => $this->date($enrolment->completed_at),
            ];
        }
    }

    /**
     * The cohorts that the person leads (#2062). The row goes with the membership
     *
     * @return Generator<int, Row>
     */
    private function cohortsLed(User $user): Generator
    {
        foreach (CohortHost::query()->where('user_id', $user->id)->with('cohort.program')->orderBy('cohort_id')->get() as $host) {
            yield [...$this->cohort($host->cohort), 'added_at' => $this->date($host->added_at)];
        }
    }

    /**
     * The cohorts that the person entered (#2063): the date of their yes with the number of the text that they read, and the end
     *
     * @return Generator<int, Row>
     */
    private function cohorts(User $user): Generator
    {
        foreach (CohortMember::query()->where('user_id', $user->id)->with('cohort.program')->orderBy('id')->get() as $member) {
            yield [
                ...$this->cohort($member->cohort),
                'entered_at' => $this->date($member->entered_at),
                'notice_at' => $this->date($member->notice_at),
                'notice_version' => $member->notice_version,
                'ended_at' => $this->date($member->ended_at),
                'end_reason' => $member->end_reason?->value,
            ];
        }
    }

    /**
     * The places that a host keeps for the person (#2063), also the ones that they declined. One in a draft is not said yet, here as on the pages
     *
     * @return Generator<int, Row>
     */
    private function cohortPlaces(User $user): Generator
    {
        foreach (CohortPlace::query()->where('user_id', $user->id)->whereRelation('cohort', 'state', '!=', KnowiiCohortState::Draft)->with('cohort.program')->orderBy('id')->get() as $place) {
            yield [...$this->cohort($place->cohort), 'given_at' => $this->date($place->given_at), 'declined_at' => $this->date($place->declined_at)];
        }
    }

    /**
     * @return Row
     */
    private function cohort(Cohort $cohort): array
    {
        return [
            ...$this->place($cohort->community_id, null),
            'cohort' => $cohort->cuid,
            'title' => $cohort->title,
            'program' => $cohort->program->cuid,
            'starts_on' => $cohort->starts_on->toDateString(),
            'ends_on' => $cohort->ends_on->toDateString(),
        ];
    }

    /**
     * The pages, the events, the resources, the spaces and the web addresses that the person marked as done in a program (#1864,
     * #1865), and the stages whose result they said they have. The title only while the person can read the item, or see the
     * program of the address or of the stage. The title of a stage is its result
     *
     * @return Generator<int, Row>
     */
    private function programMarks(User $user): Generator
    {
        $gate = Gate::forUser($user);
        foreach (ProgramMark::query()->where('user_id', $user->id)->with([...array_merge(...array_map(static fn (string $space): array => [$space.'community', $space.'accessGroups', $space.'spaceGroup.accessGroups'], ['page.space.', 'space.', 'event.space.', 'communityResource.space.'])), 'event.community', 'step.stage.program.community', 'stage.program.community'])->lazyById(self::CHUNK) as $mark) {
            [$page, $event, $resource, $step, $stage] = [$mark->page, $mark->event, $mark->communityResource, $mark->step, $mark->stage];
            $space = $mark->space ?? $page->space ?? $event->space ?? $resource?->space;
            // The rule of an event is its own: a draft is for few people
            $isReadable = $space !== null && $gate->allows('view', $space) && ($event === null || $gate->allows('view', $event));
            yield [
                ...$this->place($mark->community_id, $space, $isReadable),
                'page' => $page?->cuid,
                'event' => $event?->cuid,
                'resource' => $resource?->cuid,
                // The whole space, as a chat: `space` above is also the one of a page, an event or a resource
                'is_whole_space' => $mark->space !== null,
                'step' => $step?->cuid,
                'stage' => $stage?->cuid,
                'title' => match (true) {
                    // A free page is readable without its space (#1881)
                    $page !== null && $space !== null => $gate->allows('view', $page->setRelation('space', $space)) ? $page->title : null,
                    $space !== null => $isReadable ? $event->title ?? $resource->name ?? $space->name : null,
                    $step !== null => $gate->allows('view', $step->stage->program) ? $step->title : null,
                    $stage !== null => $gate->allows('view', $stage->program) ? $stage->result : null,
                    default => null,
                },
                'marked_at' => $this->date($mark->marked_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function quizResults(User $user): Generator
    {
        foreach (QuizResult::query()->where('user_id', $user->id)->with('quiz.page.space')->lazyById(self::CHUNK) as $result) {
            yield [
                'cuid' => $result->cuid,
                ...$this->place($result->community_id, $result->quiz->page->space),
                'quiz' => $result->quiz->cuid,
                'page' => $result->quiz->page->cuid,
                'best_score' => $result->best_score,
                'last_score' => $result->last_score,
                'last_answers' => $result->last_answers,
                'attempts' => $result->attempts,
                'passed_at' => $this->date($result->passed_at),
                'updated_at' => $this->date($result->updated_at),
            ];
        }
    }

    /**
     * The answers of the member to events (#1515, ADR 0053): the event by its cuid and its title, and the answer. Never
     * the host, never another member.
     *
     * @return Generator<int, Row>
     */
    private function eventAnswers(User $user): Generator
    {
        foreach (EventAnswer::query()->where('user_id', $user->id)->with('event.space')->lazyById(self::CHUNK) as $answer) {
            yield [
                'cuid' => $answer->cuid,
                ...$this->place($answer->community_id, $answer->event->space),
                'event' => $answer->event->cuid,
                'event_title' => $answer->event->title,
                'answer' => $answer->answer?->value,
                'created_at' => $this->date($answer->created_at),
                'updated_at' => $this->date($answer->updated_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function chatSpaceReadMarkers(User $user): Generator
    {
        foreach (ChatRead::query()->where('user_id', $user->id)->with('space')->lazyById(self::CHUNK) as $read) {
            yield [
                ...$this->place($read->space->community_id, $read->space),
                'last_read_message' => $this->messageCuid($read->last_read_message_id),
                'updated_at' => $this->date($read->updated_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function conversationReadMarkers(User $user): Generator
    {
        foreach ($user->conversations()->get() as $conversation) {
            $pivot = $conversation->relationLoaded('pivot') ? $conversation->getRelation('pivot') : null;
            $lastRead = $pivot instanceof Pivot ? $pivot->getAttribute('last_read_message_id') : null;

            yield [
                'conversation' => $conversation->cuid,
                ...$this->place($conversation->community_id, null),
                'last_read_message' => is_int($lastRead) ? $this->messageCuid($lastRead) : null,
                'updated_at' => $this->pivotDate($conversation, 'updated_at'),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function blockedMembers(User $user): Generator
    {
        foreach ($user->blockedUsers()->get() as $blocked) {
            yield [
                'user' => $blocked->cuid,
                'username' => $blocked->username,
                'blocked_at' => $this->pivotDate($blocked),
            ];
        }
    }

    /**
     * The places where other members mentioned the member: the item only, never its text
     *
     * @return Generator<int, Row>
     */
    private function mentions(User $user): Generator
    {
        foreach (Mention::query()->where('user_id', $user->id)->with(['post', 'comment', 'chatMessage'])->lazyById(self::CHUNK) as $mention) {
            [$type, $item] = match (true) {
                $mention->post_id !== null => ['post', $mention->post?->cuid],
                $mention->comment_id !== null => ['comment', $mention->comment?->cuid],
                default => ['chat_message', $mention->chatMessage?->cuid],
            };

            yield [
                ...$this->place($mention->community_id, null),
                'item_type' => $type,
                'item' => $item,
                'created_at' => $this->date($mention->created_at),
            ];
        }
    }

    /**
     * The notifications of the member (#1474, ADR 0042): the kind, the community, the items by cuid and the dates. Never
     * a text of content and never the name of the member who caused them. A line about a decision on a report (#1480) names
     * the report of the member, or the decision about them, as `reports.json` does. A line about a new report names the community
     * only: the case is about other people. A line about a full storage (#1909) or a full community (#1910) has its numbers,
     * and the one about a question to a new owner has no more than its community.
     *
     * @return Generator<int, Row>
     */
    private function notifications(User $user): Generator
    {
        $reports = Report::query()->where('reporter_id', $user->id)->get(['id', 'cuid', 'moderation_case_id'])->keyBy('moderation_case_id');
        foreach (Notification::query()->where('user_id', $user->id)->with(['post:id,cuid', 'comment:id,cuid', 'chatMessage:id,cuid', 'event:id,cuid', 'moderationCase:id,cuid', 'storageAlert', 'accessGroupGrant:id,access_group_id', 'accessGroupGrant.accessGroup:id,cuid', 'memberAlert', 'cohort:id,cuid'])->lazyById(self::CHUNK) as $notification) {
            yield [
                'cuid' => $notification->cuid,
                'kind' => $notification->kind->value,
                ...$this->place($notification->community_id, null),
                'post' => $notification->post?->cuid,
                'comment' => $notification->comment?->cuid,
                'chat_message' => $notification->chatMessage?->cuid,
                'event' => $notification->event?->cuid,
                'access_group' => $notification->accessGroupGrant?->accessGroup->cuid,
                'report' => $notification->kind === KnowiiNotificationKind::ReportResult ? $reports->get($notification->moderation_case_id)?->cuid : null,
                'moderation_decision' => $notification->kind === KnowiiNotificationKind::ModerationDecision ? $notification->moderationCase?->cuid : null,
                // How much the storage took when the person was told that it is nearly full or full (#1909)
                'storage' => $notification->storageAlert?->only(['percent', 'used_bytes', 'limit_bytes']),
                // How many members the community had when the person was told that it is nearly full or full (#1910). Only such a line has it
                ...$notification->memberAlert === null ? [] : ['member_places' => $notification->memberAlert->only(['percent', 'used', 'most'])],
                // The cohort of a line about one (#2064). Only such a line has it
                ...$notification->cohort === null ? [] : ['cohort' => $notification->cohort->cuid],
                'seen_at' => $this->date($notification->seen_at),
                'read_at' => $this->date($notification->read_at),
                'created_at' => $this->date($notification->created_at),
                'updated_at' => $this->date($notification->updated_at),
            ];
        }
    }

    /**
     * The threads that the member follows, stopped following or muted (#1475, ADR 0042): the state, the reason, the
     * community, the post or the message by cuid, and the dates. The choices of the member, never a text of content.
     *
     * @return Generator<int, Row>
     */
    private function notificationFollows(User $user): Generator
    {
        foreach (NotificationFollow::query()->where('user_id', $user->id)->with(['post:id,cuid', 'chatMessage:id,cuid'])->lazyById(self::CHUNK) as $follow) {
            yield [
                ...$this->place($follow->community_id, null),
                'post' => $follow->post?->cuid,
                'chat_message' => $follow->chatMessage?->cuid,
                'state' => $follow->state->value,
                'reason' => $follow->reason->value,
                'created_at' => $this->date($follow->created_at),
                'updated_at' => $this->date($follow->updated_at),
            ];
        }
    }

    /**
     * The level that the member chose for each space (#1475, ADR 0042): everything, only what is for me, or muted
     *
     * @return Generator<int, Row>
     */
    private function notificationLevels(User $user): Generator
    {
        foreach (NotificationSpaceLevel::query()->where('user_id', $user->id)->with('space')->lazyById(self::CHUNK) as $level) {
            yield [
                ...$this->place($level->space->community_id, $level->space),
                'level' => $level->level->value,
                'created_at' => $this->date($level->created_at),
                'updated_at' => $this->date($level->updated_at),
            ];
        }
    }

    /**
     * The date of the last visit (#1476): a date without an hour
     */
    private function lastVisitOn(User $user): ?string
    {
        $value = $user->getRawOriginal('last_visit_on');

        return is_string($value) && $value !== '' ? substr($value, 0, 10) : null;
    }

    /**
     * The last visit of each space (#1476, ADR 0048): the marker behind the dots of the navigation
     *
     * @return Generator<int, Row>
     */
    private function spaceVisits(User $user): Generator
    {
        foreach (SpaceVisit::query()->where('user_id', $user->id)->with('space')->lazyById(self::CHUNK) as $visit) {
            yield [
                ...$this->place($visit->space->community_id, $visit->space),
                'visited_at' => $this->date($visit->visited_at),
            ];
        }
    }

    /**
     * The name, the abilities and the dates of the API tokens. Never the token: Knowii stores only its hash.
     *
     * @return Generator<int, Row>
     */
    private function apiTokens(User $user): Generator
    {
        foreach ($user->tokens()->lazyById(self::CHUNK) as $token) {
            yield [
                'name' => $token->name,
                'abilities' => array_values(array_filter($token->abilities ?? [], is_string(...))),
                'created_at' => $this->date($token->created_at),
                'last_used_at' => $this->date($token->last_used_at),
                'expires_at' => $this->date($token->expires_at),
            ];
        }
    }

    /**
     * The sessions stored in the database: the IP address, the browser and the last activity. Never the payload.
     *
     * @return Generator<int, Row>
     */
    private function sessions(User $user): Generator
    {
        if (! Schema::hasTable('sessions')) {
            return;
        }

        foreach (DB::table('sessions')->where('user_id', $user->id)->orderBy('last_activity')->get() as $session) {
            $values = get_object_vars($session);
            $ip = $values['ip_address'] ?? null;
            $browser = $values['user_agent'] ?? null;
            $activity = $values['last_activity'] ?? null;

            yield [
                'ip_address' => is_string($ip) ? $ip : null,
                'browser' => is_string($browser) ? $browser : null,
                'last_activity_at' => is_int($activity) || (is_string($activity) && ctype_digit($activity))
                    ? Carbon::createFromTimestamp((int) $activity)->toIso8601String()
                    : null,
            ];
        }
    }

    /**
     * The invitation emails that the account sent, as the daily caps count them (#1390, ADR 0061): the community and the
     * time. A row stays Retention::invitationMailsDays() days at most
     *
     * @return Generator<int, Row>
     */
    private function invitationMails(User $user): Generator
    {
        foreach (DB::table('invitation_mails')->where('user_id', $user->id)->orderBy('created_at')->orderBy('id')->get(['community_id', 'created_at']) as $mail) {
            $communityId = $mail->community_id;
            $createdAt = $mail->created_at;

            yield [
                'community' => is_numeric($communityId) ? $this->place((int) $communityId, null)['community'] : null,
                'created_at' => is_string($createdAt) ? $this->date(Carbon::parse($createdAt)) : null,
            ];
        }
    }

    /**
     * The delivery log of the emails to the account (#1478, ADR 0054): the kind, the state, the dates and the number that the
     * mail provider gave each email, and the notifications that it held (#1393). No address, no subject, no text: the log
     * holds none
     *
     * @return Generator<int, Row>
     */
    private function mailDeliveries(User $user): Generator
    {
        foreach (MailDelivery::query()->where('user_id', $user->id)->with(['items.notification', 'items.conversation'])->lazyById(self::CHUNK) as $delivery) {
            yield [
                'cuid' => $delivery->cuid,
                'kind' => $delivery->kind->value,
                'status' => $delivery->status->value,
                'provider_email_id' => $delivery->provider_email_id,
                'notifications' => $delivery->items->map(static fn (MailDeliveryItem $item): ?string => $item->notification?->cuid)->filter()->values()->all(),
                'conversations' => $delivery->items->map(static fn (MailDeliveryItem $item): ?string => $item->conversation?->cuid)->filter()->values()->all(),
                'claimed_at' => $this->date($delivery->claimed_at),
                'sent_at' => $this->date($delivery->sent_at),
                'created_at' => $this->date($delivery->created_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function posts(User $user): Generator
    {
        foreach (Post::query()->where('author_id', $user->id)->with('space')->lazyById(self::CHUNK) as $post) {
            yield [
                'cuid' => $post->cuid,
                ...$this->place($post->community_id, $post->space),
                'title' => $post->title,
                'slug' => $post->slug,
                'body' => $post->body,
                'is_pinned' => $post->is_pinned,
                'pinned_at' => $this->date($post->pinned_at),
                'edited_at' => $this->date($post->edited_at),
                'created_at' => $this->date($post->created_at),
                'updated_at' => $this->date($post->updated_at),
            ];
        }
    }

    /**
     * The comments of the member. The post, the resource, the event (#1516) or the lesson (#1440) that they answer shows its cuid
     * and its title only.
     *
     * @return Generator<int, Row>
     */
    private function comments(User $user): Generator
    {
        foreach (Comment::query()->where('author_id', $user->id)->with(['post.space', 'communityResource.space', 'event.space', 'page.space', 'parent'])->lazyById(self::CHUNK) as $comment) {
            $space = $comment->post->space ?? $comment->communityResource->space ?? $comment->event->space ?? $comment->page?->space;

            yield [
                'cuid' => $comment->cuid,
                ...$this->place($comment->community_id, $space),
                'post' => $comment->post === null ? null : ['cuid' => $comment->post->cuid, 'title' => $comment->post->title],
                'resource' => $comment->communityResource === null ? null : ['cuid' => $comment->communityResource->cuid, 'name' => $comment->communityResource->name],
                'event' => $comment->event === null ? null : ['cuid' => $comment->event->cuid, 'title' => $comment->event->title],
                'page' => $comment->page === null ? null : ['cuid' => $comment->page->cuid, 'title' => $comment->page->title],
                'parent' => $comment->parent?->cuid,
                'body' => $comment->body,
                'edited_at' => $this->date($comment->edited_at),
                'created_at' => $this->date($comment->created_at),
                'updated_at' => $this->date($comment->updated_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function pages(User $user): Generator
    {
        foreach (Page::query()->where('author_id', $user->id)->with('space')->lazyById(self::CHUNK) as $page) {
            yield [
                'cuid' => $page->cuid,
                ...$this->place($page->community_id, $page->space),
                'kind' => $page->kind->value,
                'title' => $page->title,
                'slug' => $page->slug,
                'body' => $page->body,
                'video_url' => $page->video_url,
                'position' => $page->position,
                'created_at' => $this->date($page->created_at),
                'updated_at' => $this->date($page->updated_at),
            ];
        }
    }

    /**
     * The events that the member hosts (#1513) or created (ADR 0053 point 5), or whose replay the member published (#1936):
     * the title, the space, the times (UTC) and the zone, the state, and which of the three it is
     *
     * @return Generator<int, Row>
     */
    private function events(User $user): Generator
    {
        $events = Event::query()->where(static fn (Builder $query) => $query->where('host_id', $user->id)->orWhere('created_by', $user->id)
            ->orWhereIn('id', Replay::query()->select('event_id')->where('published_by_id', $user->id)));
        foreach ($events->with(['space', 'replay'])->lazyById(self::CHUNK) as $event) {
            yield [
                'cuid' => $event->cuid,
                ...$this->place($event->community_id, $event->space),
                'hosted_by_you' => $event->host_id === $user->id,
                'created_by_you' => $event->created_by === $user->id,
                'replay_published_by_you' => $event->replay?->published_by_id === $user->id,
                'title' => $event->title,
                'starts_at' => $this->date($event->starts_at->toImmutable()->utc()),
                'ends_at' => $this->date($event->ends_at->toImmutable()->utc()),
                'time_zone' => $event->time_zone,
                'state' => $event->state->value,
                'created_at' => $this->date($event->created_at),
                'updated_at' => $this->date($event->updated_at),
            ];
        }
    }

    /**
     * The sessions of live rooms that the member opened (#1931). Who came to them is written nowhere
     *
     * @return Generator<int, Row>
     */
    private function liveSessions(User $user): Generator
    {
        foreach (RoomSession::query()->where('opened_by_id', $user->id)->with('event.space')->lazyById(self::CHUNK) as $session) {
            yield [
                'cuid' => $session->cuid,
                ...$this->place($session->community_id, $session->event->space),
                'event' => $session->event->cuid,
                'event_title' => $session->event->title,
                'opened_at' => $this->date($session->opened_at),
                'ended_at' => $this->date($session->ended_at),
            ];
        }
    }

    /**
     * The recordings of live rooms that the member said yes to, and when (#1939), and whether they are in the replay that was made of it
     * (#1941). A no is written nowhere. `taken_out_at`: this yes does not count any more. `replay_deleted_at_the_latest`: they went out of a replay
     * that could not be made again, and its film is deleted then
     *
     * @return Generator<int, Row>
     */
    private function recordings(User $user): Generator
    {
        // While a film is made again, the names are still the ones of the film before
        $films = Replay::query()->where('state', KnowiiReplayState::Ready)->whereHas('people', static fn (Builder $people): Builder => $people->where('user_id', $user->id))->get(['event_id', 'is_next', 'recordings', 'goes_at'])->groupBy('event_id');
        foreach (RecordingPerson::query()->where('user_id', $user->id)->with('recording.event.space')->lazyById(self::CHUNK) as $yes) {
            $isIn = static fn (bool $isNext): bool => $yes->taken_out_at === null && $films->get($yes->recording->event_id)?->contains(static fn (Replay $film): bool => $film->is_next === $isNext && isset($film->recordings[$yes->recording->cuid])) === true;
            yield [
                'cuid' => $yes->recording->cuid,
                ...$this->place($yes->community_id, $yes->recording->event->space),
                'event' => $yes->recording->event->cuid,
                'event_title' => $yes->recording->event->title,
                'you_agreed_at' => $this->date($yes->agreed_at),
                'notice_version' => $yes->notice_version,
                'started_at' => $this->date($yes->recording->started_at),
                'ended_at' => $this->date($yes->recording->ended_at),
                'taken_out_at' => $this->date($yes->taken_out_at),
                'taken_out_by_the_team' => $yes->taken_out_by_team,
                'in_the_replay' => $isIn(false),
                // One that is not published yet
                'in_a_newer_replay' => $isIn(true),
                'replay_deleted_at_the_latest' => $yes->taken_out_at === null ? null : $this->date($films->get($yes->recording->event_id)?->firstWhere('goes_at', '!=', null)?->goes_at),
            ];
        }
    }

    /**
     * What the member told the people who run an event: that they are in its replay and did not agree (#1941), and the answer
     *
     * @return Generator<int, Row>
     */
    private function replayRequests(User $user): Generator
    {
        foreach (ReplayRequest::query()->where('user_id', $user->id)->with('event.space')->lazyById(self::CHUNK) as $request) {
            yield [
                ...$this->place($request->community_id, $request->event->space),
                'event' => $request->event->cuid, 'event_title' => $request->event->title, 'sent_at' => $this->date($request->created_at),
                // The time in the film and the sentence are there until the answer
                ...$request->only(['at_ms', 'sentence']),
                'offline_without_an_answer_at' => $this->date($request->due_at),
                'answered_at' => $this->date($request->answered_at), 'answer' => $request->answer?->value, 'reason' => $request->reason,
            ];
        }
    }

    /**
     * The messages of the member in chat spaces and in the chat of live sessions (#1935). The message that they answer shows its cuid only.
     *
     * @return Generator<int, Row>
     */
    private function chatMessages(User $user): Generator
    {
        $messages = ChatMessage::query()->where('author_id', $user->id)->whereNull('conversation_id')->with(['space', 'event.space', 'parent']);
        foreach ($messages->lazyById(self::CHUNK) as $message) {
            yield [
                'cuid' => $message->cuid,
                ...$this->place($message->community_id, $message->spaceOfPlace()),
                'event' => $message->event === null ? null : ['cuid' => $message->event->cuid, 'title' => $message->event->title],
                'parent' => $message->parent?->cuid,
                'body' => $message->body,
                'edited_at' => $this->date($message->edited_at),
                'deleted_at' => $this->date($message->deleted_at),
                'created_at' => $this->date($message->created_at),
            ];
        }
    }

    /**
     * Only the direct messages that the member wrote, with the cuid of their conversation. Never the other side.
     *
     * @return Generator<int, Row>
     */
    private function directMessages(User $user): Generator
    {
        $messages = ChatMessage::query()->where('author_id', $user->id)->whereNotNull('conversation_id')->with('conversation');
        foreach ($messages->lazyById(self::CHUNK) as $message) {
            yield [
                'cuid' => $message->cuid,
                ...$this->place($message->community_id, null),
                'conversation' => $message->conversation?->cuid,
                'body' => $message->body,
                // `left`: the line that says that you left the group conversation, without a text
                'notice' => $message->notice,
                'edited_at' => $this->date($message->edited_at),
                'deleted_at' => $this->date($message->deleted_at),
                'created_at' => $this->date($message->created_at),
            ];
        }
    }

    /**
     * The reactions of the member: the item (cuid) and the emoji
     *
     * @return Generator<int, Row>
     */
    private function reactions(User $user): Generator
    {
        foreach (Reaction::query()->where('user_id', $user->id)->with(['post', 'comment', 'chatMessage'])->lazyById(self::CHUNK) as $reaction) {
            [$type, $item] = match (true) {
                $reaction->post_id !== null => ['post', $reaction->post?->cuid],
                $reaction->comment_id !== null => ['comment', $reaction->comment?->cuid],
                default => [$reaction->chatMessage?->conversation_id !== null ? 'direct_message' : 'chat_message', $reaction->chatMessage?->cuid],
            };

            yield [
                ...$this->place($reaction->community_id, null),
                'item_type' => $type,
                'item' => $item,
                'emoji' => $reaction->emoji,
                'created_at' => $this->date($reaction->created_at),
            ];
        }
    }

    /**
     * The community resources that the member curated (the curator is the profile of the member)
     *
     * @return Generator<int, Row>
     */
    private function resources(User $user): Generator
    {
        $profile = $user->profile()->first();
        if ($profile === null) {
            return;
        }

        $resources = CommunityResource::query()->where('curator_id', $profile->id)->with(['resource', 'space', 'capture']);
        foreach ($resources->lazyById(self::CHUNK) as $resource) {
            yield [
                'cuid' => $resource->cuid,
                ...$this->place($resource->community_id, $resource->space),
                'name' => $resource->name,
                'description' => $resource->description,
                'url' => $resource->resource->url,
                'type' => $resource->type->value,
                'level' => $resource->level->value,
                'is_featured' => $resource->is_featured,
                'capture_status' => $resource->capture_status->value,
                'captured_markdown' => $resource->capture?->markdown,
                'captured_at' => $this->date($resource->capture?->captured_at),
                'created_at' => $this->date($resource->created_at),
                'updated_at' => $this->date($resource->updated_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function uploads(User $user): Generator
    {
        foreach (Upload::query()->where('user_id', $user->id)->lazyById(self::CHUNK) as $upload) {
            yield [
                'cuid' => $upload->cuid,
                ...$this->place($upload->community_id, null),
                'alt' => $upload->alt,
                'mime_type' => $upload->mime_type,
                'width' => $upload->width,
                'height' => $upload->height,
                'size_bytes' => $upload->size_bytes,
                'file' => $this->collectFile('uploads/'.$upload->cuid.'-'.basename($upload->path), $upload->disk, $upload->path),
                'created_at' => $this->date($upload->created_at),
            ];
        }
    }

    /**
     * The reports that the member sent (#1394, ADR 0081): the item, the reason, their own text and the result for the item.
     * Never another reporter, the rule, the note or who decided. A report that they withdrew from a case that the operator
     * holds is still stored, so it is here too, with the time of the withdraw, until the release of the case.
     *
     * @return Generator<int, Row>
     */
    private function reportsSent(User $user): Generator
    {
        $reports = Report::query()->withoutGlobalScope(Report::NOT_WITHDRAWN)->where('reporter_id', $user->id)->with('moderationCase');
        foreach ($reports->lazyById(self::CHUNK) as $report) {
            $case = $report->moderationCase;

            yield [
                'cuid' => $report->cuid,
                ...$this->place($report->community_id, null),
                'item_kind' => $case->item_kind->value,
                'item' => $case->item_cuid,
                'reason' => $report->reason->value,
                'text' => $report->text,
                'good_faith' => $report->good_faith,
                'result' => $report->resultForReporter()->value,
                'created_at' => $this->date($report->created_at),
                'closed_at' => $this->date($case->closed_at),
                'withdrawn_at' => $this->date($report->withdrawn_at),
            ];
        }
    }

    /**
     * The reports about the content and the profile of the member (#1394, section 10.3 of the reports design): the item,
     * the reason, the date and the result. Never the reporter, their text or their statement. A report on a case that is
     * still open, and a report on an item that only its reporters could read, at the time of the report or today, are left
     * out while they would show who reported (GDPR art. 15(4)).
     *
     * @return Generator<int, Row>
     */
    private function reportsAboutYou(User $user): Generator
    {
        $cases = ModerationCase::query()->where('author_id', $user->id)->where('status', '!=', KnowiiModerationCaseStatus::Open)->select('id');
        $reports = Report::query()->whereIn('moderation_case_id', $cases)->with(['moderationCase' => static fn ($query) => $query->withCount('reports')->with('community')]);
        $hidden = [];
        foreach ($reports->lazyById(self::CHUNK) as $report) {
            $case = $report->moderationCase;
            $hidden[$case->id] ??= $this->tellingShowsReporter($case);
            if ($hidden[$case->id]) {
                continue;
            }

            yield [
                ...$this->place($report->community_id, null),
                'item_kind' => $case->item_kind->value,
                'item' => $case->item_cuid,
                'reason' => $report->reason->value,
                'result' => $case->resultForReporter()->value,
                'created_at' => $this->date($report->created_at),
            ];
        }
    }

    /**
     * Whether the reports on the item of the case name their reporters to the author: the members other than the author who
     * could read the item, at the time of a report that stands or today, whichever is smaller, are not more than the reports
     * that stand (a direct message between two people is the smallest form). A conversation or a space that is gone counts as such:
     * nobody can count its readers any more. The case comes with its count of reports, deleted reporters included.
     */
    private function tellingShowsReporter(ModerationCase $case): bool
    {
        $today = ItemReaders::ofCase($case);
        if ($today === null) {
            return true;
        }
        // The reports that stand: the smallest audience at the time of one of them
        $atReport = Report::query()->where('moderation_case_id', $case->id)->min('readers_at_report');
        $readers = is_numeric($atReport) ? min($today, (int) $atReport) : $today;

        return $readers <= (int) $case->reports_count;
    }

    /**
     * The decisions of the team of a community that removed content of the member or removed the member (#1394, decision
     * 12 of the reports design): what was done, the rule, the note of the team, whether a report started it, the date and
     * the copy of the content. Never who decided. A decision "keep" acts on nobody: its result is in reports_about_you.
     *
     * @return Generator<int, Row>
     */
    private function decisionsAboutYou(User $user): Generator
    {
        foreach (ModerationCase::query()->decisionsAbout($user)->lazyById(self::CHUNK) as $case) {
            yield [
                'cuid' => $case->cuid,
                ...$this->place($case->community_id, null),
                'item_kind' => $case->item_kind->value,
                'item' => $case->item_cuid,
                // `report`: a report of a member started it; `team`: the team found it
                'source' => $case->source->value,
                'content_action' => $case->content_action?->value,
                'member_removed' => $case->member_removed,
                'ground' => $case->ground?->value,
                'note' => $case->note,
                'decided_at' => $this->date($case->decided_at),
                'content_title' => $case->content_title,
                'content_copy' => $case->content_copy,
                'content_copied_at' => $this->date($case->content_copied_at),
            ];
        }
    }

    /**
     * The decisions that the member made as a person of the team of a community (#1394, section 10.3 of the reports
     * design): the item, what was done, the rule, their own note and the date. Never the author, the copy of the content or
     * who reported: they are data of other people. The item of a profile case is the member, so it is left out.
     *
     * @return Generator<int, Row>
     */
    private function decisionsYouMade(User $user): Generator
    {
        $cases = ModerationCase::query()->where('decided_by', $user->id)->where('status', KnowiiModerationCaseStatus::Decided);
        foreach ($cases->lazyById(self::CHUNK) as $case) {
            yield [
                'cuid' => $case->cuid,
                ...$this->place($case->community_id, null),
                'item_kind' => $case->item_kind->value,
                // The item of a profile case is the member: it is not named
                'item' => $case->item_kind === KnowiiReportItemKind::Profile ? null : $case->item_cuid,
                'content_action' => $case->content_action?->value,
                'member_removed' => $case->member_removed,
                'ground' => $case->ground?->value,
                'note' => $case->note,
                'decided_at' => $this->date($case->decided_at),
            ];
        }
    }

    /**
     * The plans that the person gave to a community, or ended, as an administrator of the instance (#1910): the community, the plan,
     * what they did and wrote, and the days. Never what another administrator wrote
     *
     * @return Generator<int, Row>
     */
    private function plansGivenOrEnded(User $user): Generator
    {
        foreach ($this->plansOf($user)->lazyById(self::CHUNK) as $grant) {
            [$gave, $ended] = [$grant->given_by_id === $user->id, $grant->ended_by_id === $user->id];
            yield [
                'cuid' => $grant->cuid,
                ...$this->place($grant->community_id, null),
                'plan' => $grant->plan_key,
                'starts_on' => $grant->starts_on->toDateString(),
                'ends_on' => $grant->ends_on?->toDateString(),
                'given_by_you' => $gave,
                'reason' => $gave ? $grant->reason : null,
                'ended_by_you' => $ended,
                'ended_at' => $ended ? $this->date($grant->ended_at) : null,
                'end_reason' => $ended ? $grant->end_reason : null,
            ];
        }
    }

    /**
     * @return Builder<CommunityPlanGrant>
     */
    private function plansOf(User $user): Builder
    {
        return CommunityPlanGrant::query()->where(static fn (Builder $one) => $one->where('given_by_id', $user->id)->orWhere('ended_by_id', $user->id));
    }

    /**
     * The community of an item (cuid and slug), and its space when it has one. A space that the person cannot read any more
     * keeps its cuid only: its slug says its name
     *
     * @return array<string, string|null>
     */
    private function place(int $communityId, ?Space $space, bool $isReadable = true): array
    {
        if (! array_key_exists($communityId, $this->communities)) {
            $community = Community::query()->find($communityId, ['id', 'cuid', 'name', 'slug']);
            $this->communities[$communityId] = $community === null ? null : ['cuid' => $community->cuid, 'name' => $community->name, 'slug' => $community->slug];
        }
        $community = $this->communities[$communityId];

        $place = ['community' => $community['cuid'] ?? null, 'community_slug' => $community['slug'] ?? null];
        if ($space !== null) {
            $place['space'] = $space->cuid;
            $place['space_slug'] = $isReadable ? $space->slug : null;
        }

        return $place;
    }

    /**
     * The cuid of a message, from its internal id (a read marker): null when there is no such message
     */
    private function messageCuid(int $id): ?string
    {
        $cuid = $id > 0 ? ChatMessage::query()->whereKey($id)->value('cuid') : null;

        return is_string($cuid) ? $cuid : null;
    }

    /**
     * The date of the pivot row of a many-to-many relation
     */
    private function pivotDate(Model $model, string $column = 'created_at'): ?string
    {
        $pivot = $model->relationLoaded('pivot') ? $model->getRelation('pivot') : null;
        $value = $pivot instanceof Pivot ? $pivot->getAttribute($column) : null;

        if ($value instanceof CarbonInterface) {
            return $value->toIso8601String();
        }

        return is_string($value) && $value !== '' ? Carbon::parse($value)->toIso8601String() : null;
    }

    /**
     * The suppression of the notification email (#1478, ADR 0054): the row of the account as it is stored, also a row that
     * only counts soft bounces, or an empty object
     *
     * @return array{suppressed?: bool, reason?: string|null, since?: string|null, address?: string, soft_bounces?: int}
     */
    private function emailDelivery(User $user): array
    {
        $row = EmailSuppression::query()->where('user_id', $user->id)->first();
        if ($row === null) {
            return [];
        }

        return [
            'suppressed' => $row->suppressed_at !== null,
            'reason' => $row->reason?->value,
            'since' => $this->date($row->suppressed_at),
            'address' => $row->email,
            'soft_bounces' => $row->soft_bounce_count,
        ];
    }

    /**
     * The communities whose notification email the member stopped (#1393, ADR 0084), with the date
     *
     * @return list<Row>
     */
    private function emailCommunityStops(User $user): array
    {
        return array_values(NotificationEmailCommunityStop::query()->where('user_id', $user->id)->orderBy('id')->get()
            ->map(fn (NotificationEmailCommunityStop $stop): array => [
                ...$this->place($stop->community_id, null),
                'stopped_at' => $this->date($stop->created_at),
            ])
            ->all());
    }

    /**
     * The notification email groups that the member stopped (#1478), with the date of a stop with the link of an email and the
     * state that its undo gives back (#1393)
     *
     * @return list<array{group: string, state: string, stopped_by_link_at: string|null, state_before: string|null}>
     */
    private function emailChoices(User $user): array
    {
        return array_values(NotificationEmailChoice::query()->where('user_id', $user->id)->orderBy('id')->get()
            ->map(fn (NotificationEmailChoice $choice): array => [
                'group' => $choice->group->value,
                'state' => $choice->state,
                'stopped_by_link_at' => $this->date($choice->stopped_by_link_at),
                'state_before' => $choice->state_before,
            ])
            ->all());
    }

    /**
     * When the member gets notification email (#1393, ADR 0084), empty when the member changed nothing
     *
     * @return array{rhythm?: string, quiet_from?: string, quiet_until?: string, paused_until?: string|null}
     */
    private function emailSettings(User $user): array
    {
        $settings = NotificationEmailSetting::query()->where('user_id', $user->id)->first();

        return $settings === null ? [] : [
            'rhythm' => $settings->rhythm->value,
            'quiet_from' => $settings->quiet_from,
            'quiet_until' => $settings->quiet_until,
            'paused_until' => $this->date($settings->paused_until),
        ];
    }

    private function date(?CarbonInterface $date): ?string
    {
        return $date?->toIso8601String();
    }

    /**
     * The avatar goes in the zip file as `files/avatar.<extension>`: its path in the zip file, null without avatar
     */
    private function collectAvatar(User $user): ?string
    {
        [$disk, $path] = $this->avatarOf($user);
        $extension = pathinfo((string) $path, PATHINFO_EXTENSION);

        return $this->collectFile('avatar'.($extension === '' ? '' : '.'.$extension), $disk, $path);
    }

    /**
     * The place of the avatar and its path there, or two times null
     *
     * @return array{string, string}|array{null, null}
     */
    private function avatarOf(User $user): array
    {
        ['avatar_path' => $path, 'avatar_disk' => $disk] = [...['avatar_path' => null, 'avatar_disk' => null], ...$user->getAttributes()];

        return is_string($path) && $path !== '' && is_string($disk) ? [$disk, $path] : [null, null];
    }

    /**
     * Copies a stored file to the folder of the export, to put it in the zip file under `files/<name>`. Returns its path in
     * the zip file, null when the file is not on its disk any more.
     *
     * @throws StorageUnavailableException When nobody knows whether it is there
     */
    private function collectFile(string $name, ?string $disk, ?string $path): ?string
    {
        if ($disk === null || $path === null || $path === '') {
            return null;
        }

        $copy = $this->folder->path.'/file-'.count($this->files);
        if (FilePlaces::find($disk, $path)?->copyTo($copy) !== true) {
            return null;
        }

        $entry = 'files/'.$name;
        $this->files[$entry] = $copy;

        return $entry;
    }

    /**
     * @param  list<string>  $jsonFiles
     */
    private function zip(array $jsonFiles): void
    {
        $zip = new ZipArchive;
        if ($zip->open($this->folder->archive(), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create the export file');
        }

        $zip->addFromString('README.txt', $this->readme($jsonFiles));
        foreach ($jsonFiles as $name) {
            $zip->addFile($this->folder->path.'/'.$name, $name);
        }
        foreach ($this->files as $entry => $copy) {
            $zip->addFile($copy, $entry);
        }

        if (! $zip->close()) {
            throw new RuntimeException('Cannot write the export file');
        }
    }

    /**
     * @param  list<string>  $jsonFiles
     */
    private function readme(array $jsonFiles): string
    {
        $lines = [
            'Knowii member data export',
            '',
            'Format version: '.JsonExportFile::FORMAT_VERSION,
            'Created: '.now()->toIso8601String(),
            '',
            'The JSON files are UTF-8. Things are named by their identifier (cuid). Each item names its community',
            '(cuid and slug) and its space when it has one. Dates use the ISO 8601 format.',
            '',
            'Files:',
            '',
        ];
        $descriptions = [
            'account.json' => 'your account and your profile, with the choice of who sees each profile field, and the accounts of other providers that you connected to sign in (the provider, your identifier there and the dates), with the entitlement keys that the provider reported for you and the date of the last check, your time zone, the date of your last visit (a date, no hour), your choice to be in the member lists and your choice of pop-ups, whether the notification emails to your address are stopped after a report of our mail provider (the reason, the date, the address and the count of temporary failures), the groups of notification emails that you stopped (and when, for a stop with the link of an email), the communities whose notification emails you stopped (and when), and when you get notification emails (the rhythm, the quiet hours and the end of a pause)',
            'memberships.json' => 'your communities, your role and the state of your "Getting started" card in each (`getting_started`: open, hidden by you, or done; empty without a card), the communities you own, your access groups and why you have each one (`reasons`: added by a manager, an invitation, an invite link, a group of every new member, or a rule on your account at the sign-in provider, with the dates, the number of days when you got it for a time, and the note, and the ones that ended; `joined_at` is empty for a group that you are not in any more), the tags that the managers of a community put on you (the name, who sees it: the members or the managers only, and the date), the invitations sent to your email address (with the access groups and the member tags that each gives when you join, whether it hides you from the member lists when you join, and whether our mail provider reported that the invitation email could not be delivered), the invitations that you sent and that nobody accepted yet (the address, the role, the access groups with the number of days, the tags and the date), the rows of the imports of invitations from a file with your address (the community, the date, whether the invitation hides you from the member lists, whether the invitation went out and why a row was refused), the communities where a manager removed you and where you cannot join again by yourself, the open questions about a new owner of a community that you asked or that you were asked (`ownership_offers`), and the invite links through which you joined a community (the community, the cuid and the name of the link, and the date)',
            'activity.json' => 'the lessons you marked as done, your quiz results, the programs that you started (with the step that you opened last and the dates), the steps that you marked as done in them, and the stages whose result you said you have, the cohorts of a program that you lead (`cohorts_led`: the title, the days, and since when), the cohorts that you entered (`cohorts`: the date of your yes, the number of the text that you read before it, and how it ended), the places that a host keeps for you in one (`cohort_places`, with the date of your "No, thank you"), your answers to events (the event by its identifier and its title, and your answer: yes, replay only or no), the live sessions that you opened (the event by its identifier and its title, the start and the end), what you told the people who run an event about its replay when you did not agree to be in it, with their answer, what you read in chat spaces and conversations, the members you blocked, where you were mentioned, your notifications (kind, community, the items by identifier, with the report that you sent or the decision about you, only the community for a new report that you could decide on, and the dates, never a text), the threads that you follow or muted and the level that you chose for each space, the date when you last visited each space, your API tokens, your sessions, the invitation emails that you sent in the last days (the community and the time), and the record of each email that we sent you (its kind, its state, its dates, the number that our mail provider gave it and the identifiers of the notifications and the conversations that it held, without its subject or its text)',
            'posts.json' => 'your posts (Markdown)',
            'comments.json' => 'your comments (Markdown) on posts, resources, events, lessons and pages, with the cuid and the title of what they answer',
            'pages.json' => 'the pages and lessons you wrote (Markdown)',
            'events.json' => 'the events that you host or created, or whose replay you published, with their title, times, zone and state, and for each one which of the three it is',
            'chat-messages.json' => 'your messages in chat spaces and in the chat of live sessions (with the event)',
            'direct-messages.json' => 'your direct messages, with the cuid of their conversation',
            'reactions.json' => 'your reactions to posts, comments and messages',
            'resources.json' => 'the community resources that you added, with the saved copy of the page (Markdown)',
            'uploads.json' => 'your uploaded images',
            'reports.json' => 'the reports that you sent (the item, the reason, your text and the result; a report that you withdrew while the operator keeps its case has the result "withdrawn" and the date of the withdraw), the reports about your content and your profile (the item, the reason, the date and the result, never who reported or their text), and the decisions of the team of a community that removed your content or removed you from the community (what was done, the rule, the note of the team, whether a report started it, the date and the copy of your content), and the decisions that you made as a person of the team of a community (the item, what was done, the rule, your note and the date, never the author, the content or who reported; the member of a profile is left out)',
        ];
        if ($this->withPlans) {
            $descriptions['activity.json'] .= ', and the plans that you gave to a community or ended as an administrator of this site (the community, the plan, the days, what you did and the reason that you wrote)';
        }
        foreach ($jsonFiles as $name) {
            $lines[] = $name.': '.$descriptions[$name];
        }
        $lines[] = 'files/avatar.*: your avatar';
        $lines[] = 'files/uploads/: your uploaded images, named after their cuid (see uploads.json)';
        $lines[] = 'An image in a text has its address on '.TextAddresses::instance().'. The last part of the address starts with the cuid of the image, as the name of its file in files/uploads/.';
        $lines[] = '';
        $lines[] = 'A report that you withdrew while the operator keeps its case, for a contest or a request of an authority, stays with the case and in reports.json until the operator releases the case.';
        $lines[] = '';
        $lines[] = 'Left out:';
        $lines[] = '';
        $lines[] = '1. What other members wrote: their posts and comments, and the messages that they wrote in your conversations. This file names a post or a conversation of someone else only by its cuid and its title.';
        $lines[] = '2. Your password hash, your two-factor secret and recovery codes, the value of your API tokens, the data of your sessions and the "remember me" token. They protect your account, and Knowii cannot show them in a readable form.';
        $lines[] = '3. The internal numeric identifiers and the HTML that Knowii derives from the Markdown.';
        // The instance can have no privacy policy (#1653): then the sentence does not point to one
        $lines[] = '4. Logs and backups, and the list that keeps out what was deleted or taken out of a replay when this site goes back to a backup. The logs hold identifiers at most, and the list holds identifiers, times and the choices that were made. All of them expire'.(LegalPages::exists('privacy-policy') ? ' as the privacy policy says.' : ' after a time.');
        $lines[] = '5. Who reported your content or your profile, and what they wrote. A report whose case is still open is left out. So is a report on an item that few members could read: when the members other than you who could read it, at the time of the report or today, are not more than the people who reported it (for example a direct message between two people). A report on an item whose conversation or space is gone is left out too. Telling these would show who reported.';
        $lines[] = '6. The codes of the texts that you sent in the last two days, which keep a text from being saved two times. They show no words, and what you wrote is in this file.';

        return implode("\n", $lines)."\n";
    }
}
