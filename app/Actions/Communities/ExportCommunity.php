<?php

namespace App\Actions\Communities;

use App\Contracts\Communities\ExportsCommunities;
use App\Enums\KnowiiReportItemKind;
use App\Exceptions\StorageUnavailableException;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\AccessGroupRule;
use App\Models\ChatMessage;
use App\Models\Cohort;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\CommunityPlanGrant;
use App\Models\CommunityResource;
use App\Models\Conversation;
use App\Models\CourseMaterial;
use App\Models\Event;
use App\Models\InvitationImport;
use App\Models\InvitationImportRow;
use App\Models\InviteLink;
use App\Models\InviteLinkUse;
use App\Models\MemberTag;
use App\Models\ModerationCase;
use App\Models\Page;
use App\Models\Post;
use App\Models\Program;
use App\Models\ProgramLink;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Quiz;
use App\Models\Reaction;
use App\Models\Replay;
use App\Models\Report;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\SpaceLockScreen;
use App\Models\Upload;
use App\Models\User;
use App\Support\CommunityPlan;
use App\Support\ExportFolder;
use App\Support\ExportRoom;
use App\Support\Files\FilePlaces;
use App\Support\Files\TextAddresses;
use App\Support\Films\MediaDisk;
use App\Support\JsonExportFile;
use App\Support\OpenFiles;
use App\Support\OwnershipOffers;
use App\Support\Plans\Plans;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use ZipArchive;

/**
 * Exports a community to one zip file (#1353, ADR 0030): the return of the data that the DPA promises (GDPR art.
 * 28(3)(g)). The operator runs `php artisan communities:export` on the request of the owner.
 *
 * - JSON files with `format_version` 1, and the stored files (uploads and course materials, and the films of the replays on request).
 * - Public identifiers are cuids. Never the internal ids, the password hashes, the tokens, the two-factor secrets,
 *   the rendered HTML (derived from the Markdown), nor the data of another community.
 * - Direct messages, the reactions to them and the reports on them only with the option: they are private between
 *   their participants.
 * - Never the lessons that the members marked as done nor their quiz results (#1860, ADR 0034 and ADR 0038): each
 *   member gets their own in the export of their account.
 * - The plan and the plans that were given by hand (#1910), without who gave them. A community that never had a plan, on an
 *   instance without plans, has no word about one.
 * - The file is a copy of personal data: `retention:prune` deletes it after `retention.exports_days`.
 *
 * @phpstan-import-type Row from JsonExportFile
 */
final class ExportCommunity implements ExportsCommunities
{
    private const int CHUNK = 200;

    /**
     * The ids of the users of the member list (the owner included): an author who is not in it gets a few details
     *
     * @var array<int, true>
     */
    private array $memberIds = [];

    /**
     * The stored files to put in the zip file: the entry name, with the temporary copy
     *
     * @var array<string, string>
     */
    private array $files = [];

    private ExportFolder $folder;

    private bool $withFilms = false;

    private bool $withPlans = false;

    /**
     * The films to put in the zip file from their own place, never copied before: the entry name, with its place, its path there and its path on the server
     *
     * @var array<string, array{place: string, path: string, file: string}>
     */
    private array $films = [];

    /**
     * The cuids of the events whose film is not on its disk any more
     *
     * @var list<string>
     */
    private array $missingFilms = [];

    final public function export(Community $community, bool $withDirectMessages = false, bool $withFilms = false): string
    {
        $this->withFilms = $withFilms;
        $this->withPlans = CommunityPlan::isInTheExportOf($community);
        $archive = 'community-'.$community->slug.'-'.now()->format('Ymd-His').'.zip';
        $this->files = $this->films = $this->missingFilms = [];
        // The files of an export that stopped go here, before somebody asks for the space
        $this->folder = ExportFolder::open();

        try {
            $copied = (int) Upload::query()->where('community_id', $community->id)->sum('size_bytes')
                + (int) CourseMaterial::query()->where('community_id', $community->id)->sum('size_bytes');
            if (! $withFilms) {
                app(ExportRoom::class)->assertRoom($copied);
            } else {
                $films = Replay::query()->where('community_id', $community->id)->whereNotNull('path')->whereNull('goes_at')->where('is_next', false);
                app(ExportRoom::class)->assertRoom($copied, (int) $films->sum('size_bytes'), MediaDisk::MIN_FREE_BYTES);
                // Each film stays open until the file is written (`zip`)
                app(OpenFiles::class)->assertRoom($films->count());
            }
            $this->memberIds = [$community->owner_id => true];
            foreach (CommunityMember::query()->where('community_id', $community->id)->get(['user_id']) as $member) {
                $this->memberIds[$member->user_id] = true;
            }

            $json = [
                'community.json' => [$this->communityHead($community), $this->communityLists($community)],
                'posts.json' => [[], ['posts' => $this->posts($community)]],
                'comments.json' => [[], ['comments' => $this->comments($community)]],
                'pages.json' => [[], ['pages' => $this->pages($community)]],
                'programs.json' => [[], ['programs' => $this->programs($community)]],
                'events.json' => [[], ['events' => $this->events($community)]],
                'chat-messages.json' => [[], ['chat_messages' => $this->chatMessages($community)]],
                'reactions.json' => [[], ['reactions' => $this->reactions($community, $withDirectMessages)]],
                'resources.json' => [[], ['resources' => $this->resources($community)]],
                'quizzes.json' => [[], ['quizzes' => $this->quizzes($community)]],
                'course-materials.json' => [[], ['course_materials' => $this->courseMaterials($community)]],
                'uploads.json' => [[], ['uploads' => $this->uploads($community)]],
                'lock-screens.json' => [[], ['lock_screens' => $this->lockScreens($community)]],
                'moderation.json' => [[], ['moderation_cases' => $this->moderationCases($community, $withDirectMessages)]],
            ];
            if ($withDirectMessages) {
                $json['conversations.json'] = [[], ['conversations' => $this->conversations($community)]];
            }

            foreach ($json as $name => [$head, $lists]) {
                JsonExportFile::write($this->folder->path.'/'.$name, $head, $lists);
            }

            $this->zip(array_keys($json), $withDirectMessages);
            $path = $this->folder->finish($archive);
        } catch (StorageUnavailableException $e) {
            Log::warning('An export stopped at a place that is closed', ['community' => $community->cuid, 'place' => $e->place, 'problem' => $e->problem]);

            throw $e->ofAnExport();
        } finally {
            $this->folder->close();
            $this->files = $this->films = $this->missingFilms = [];
        }

        Log::info('Community exported', ['community' => $community->cuid, 'direct_messages' => $withDirectMessages, 'films' => $withFilms]);

        return $path;
    }

    /**
     * @return array<string, Row>
     */
    private function communityHead(Community $community): array
    {
        $community->loadMissing(['owner', 'landingSpace']);

        return ['community' => [
            'cuid' => $community->cuid,
            'name' => $community->name,
            'slug' => $community->slug,
            'description' => $community->description,
            'visibility' => $community->visibility->value,
            'join_policy' => $community->joinPolicy()->value,
            // Until when nobody new can join by themselves (#1910), also after it is over
            'joins_paused_until' => $this->date($community->joins_paused_until),
            'indexing_enabled' => $community->allowsIndexing(),
            // Where a new member lands after a join, or null for the community home (#1398, ADR 0083)
            'landing_space' => $community->landingSpace?->cuid,
            'created_at' => $this->date($community->created_at),
            'updated_at' => $this->date($community->updated_at),
            'dpa_accepted_at' => $this->date($community->dpa_accepted_at),
            'dpa_version' => $community->dpa_version?->toDateString(),
            'owner' => $community->owner->cuid,
            // The question about a new owner that the member did not answer yet (#1910)
            'ownership_offer' => ($offer = OwnershipOffers::open($community)) === null ? null : [
                'asked_by' => $offer->owner->username,
                'member' => $offer->member?->username,
                'accept_member_role' => $offer->accept_member_role,
                'created_at' => $this->date($offer->created_at),
                'ends_at' => $this->date($offer->ends_at),
            ],
            ...($this->withPlans ? [
                'plan' => $this->plan($community->plan_key),
                'plan_of_before' => $this->plan($community->kept_plan_key),
                'plan_of_before_kept_since' => $community->plan_lost_on?->toDateString(),
            ] : []),
        ]];
    }

    /**
     * @return array<string, iterable<Row>>
     */
    private function communityLists(Community $community): array
    {
        return [
            'members' => $this->members($community),
            'invitations' => $this->invitations($community),
            'invitation_imports' => $this->invitationImports($community),
            'join_blocks' => $this->joinBlocks($community),
            'access_groups' => $this->accessGroups($community),
            'member_tags' => $this->memberTags($community),
            'invite_links' => $this->inviteLinks($community),
            'space_groups' => $this->spaceGroups($community),
            'spaces' => $this->spaces($community),
            ...($this->withPlans ? ['plans_given' => $this->plansGiven($community)] : []),
        ];
    }

    /**
     * A plan by its key, with its name while the file of the instance has it
     *
     * @return array{key: string, name: string|null}|null
     */
    private function plan(?string $key): ?array
    {
        return $key === null ? null : ['key' => $key, 'name' => Plans::find($key)?->name];
    }

    /**
     * The plans that were given to the community by hand, with the ones that ended (#1910). The person who gave or ended one is an
     * administrator of the instance: they are not named
     *
     * @return Generator<int, Row>
     */
    private function plansGiven(Community $community): Generator
    {
        foreach (CommunityPlanGrant::query()->where('community_id', $community->id)->lazyById(self::CHUNK) as $grant) {
            yield [
                'cuid' => $grant->cuid,
                'plan' => $this->plan($grant->plan_key),
                'reason' => $grant->reason,
                'starts_on' => $grant->starts_on->toDateString(),
                'ends_on' => $grant->ends_on?->toDateString(),
                'ended_at' => $this->date($grant->ended_at),
                'end_kind' => $grant->end_kind?->value,
                'end_reason' => $grant->end_reason,
            ];
        }
    }

    /**
     * The owner is not a row of the member table: it comes first, with the day of its join, or the creation date of the community
     *
     * @return Generator<int, Row>
     */
    private function members(Community $community): Generator
    {
        $owner = $community->owner;
        yield [
            'user' => $owner->cuid,
            'username' => $owner->username,
            'name' => $owner->name,
            'email' => $owner->email,
            'role' => 'owner',
            'joined_at' => $this->date($community->owner_joined_at ?? $community->created_at),
        ];

        foreach (CommunityMember::query()->where('community_id', $community->id)->with('user')->lazyById(self::CHUNK) as $member) {
            yield [
                'user' => $member->user->cuid,
                'username' => $member->user->username,
                'name' => $member->user->name,
                'email' => $member->user->email,
                'role' => $member->role->value,
                'joined_at' => $this->date($member->created_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function invitations(Community $community): Generator
    {
        foreach ($community->communityInvitations()->with(['accessGroups', 'memberTags', 'invitedBy:id,cuid'])->lazyById(self::CHUNK) as $invitation) {
            yield [
                'email' => $invitation->email,
                'role' => $invitation->role->value,
                // Who sent it: the giver of its access groups (#1452)
                'invited_by' => $invitation->invitedBy?->cuid,
                // What the person gets at the join (#1390): the cuids of the groups and the tags of this export
                'access_groups' => $invitation->accessGroups->map(static fn (AccessGroup $group): string => $group->cuid)->values()->all(),
                'access_days' => $invitation->access_days,
                'member_tags' => $invitation->memberTags->map(static fn (MemberTag $tag): string => $tag->cuid)->values()->all(),
                // The choice that the import of an audience file carried (#1396, ADR 0079, which amends ADR 0063 decision
                // 19): data that the community gave, on the pending invitations only, never on the rows of the imports
                'hidden_from_member_list' => $invitation->hidden_from_member_list,
                'created_at' => $this->date($invitation->created_at),
            ];
        }
    }

    /**
     * The imports of invitations from a file (#1390, ADR 0061), with their rows: the record of who was invited and why a
     * row was refused. The name of a person is never stored
     *
     * @return Generator<int, Row>
     */
    private function invitationImports(Community $community): Generator
    {
        foreach ($community->invitationImports()->with(['user', 'rows' => static fn ($query) => $query->orderBy('row_number')])->lazyById(self::CHUNK) as $import) {
            /** @var InvitationImport $import */
            yield [
                'cuid' => $import->cuid,
                'state' => $import->state->value,
                'started_by' => $import->user?->cuid,
                'default_role' => $import->default_role->value,
                'created_at' => $this->date($import->created_at),
                'confirmed_at' => $this->date($import->confirmed_at),
                'finished_at' => $this->date($import->finished_at),
                'resent_at' => $this->date($import->resent_at),
                'rows' => $import->rows->map(static fn (InvitationImportRow $row): array => [
                    'row_number' => $row->row_number,
                    'email' => $row->email,
                    'role' => $row->role?->value,
                    'access_groups' => $row->access_group_names,
                    'member_tags' => $row->member_tag_names,
                    'outcome' => $row->outcome->value,
                    'reason' => $row->reason?->value,
                ])->values()->all(),
            ];
        }
    }

    /**
     * The people whom a manager removed: they cannot join the community again by themselves (#1486)
     *
     * @return Generator<int, Row>
     */
    private function joinBlocks(Community $community): Generator
    {
        foreach ($community->joinBlocks()->with('user')->lazyById(self::CHUNK) as $block) {
            yield [
                'user' => $block->user->cuid,
                'username' => $block->user->username,
                'removed_at' => $this->date($block->created_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function accessGroups(Community $community): Generator
    {
        foreach (AccessGroup::query()->ofPeople()->where('community_id', $community->id)->with([
            'members', 'spaces', 'spaceGroups', 'rules',
            'grants' => static fn ($query) => $query->with(['user:id,cuid', 'grantedBy:id,cuid', 'changedBy:id,cuid', 'endedBy:id,cuid', 'inviteLink:id,cuid'])->orderBy('id'),
        ])->lazyById(self::CHUNK) as $group) {
            /** @var AccessGroup $group */
            yield [
                'cuid' => $group->cuid,
                'name' => $group->name,
                'description' => $group->description,
                'members' => $group->members->map(static fn (User $member): string => $member->cuid)->values()->all(),
                // Why each person is in the group, and the reasons that ended (#1452, ADR 0088)
                'reasons' => $group->grants->map(fn (AccessGroupGrant $grant): array => [
                    'user' => $grant->user->cuid,
                    'kind' => $grant->kind->value,
                    'granted_by' => $grant->grantedBy?->cuid,
                    'invite_link' => $grant->inviteLink?->cuid,
                    'starts_at' => $this->date($grant->starts_at),
                    'ends_at' => $this->date($grant->ends_at),
                    'access_days' => $grant->access_days,
                    'note' => $grant->note,
                    'changed_by' => $grant->changedBy?->cuid,
                    'ended_at' => $this->date($grant->endedAt()),
                    'ended_by' => $grant->endedBy?->cuid,
                ])->values()->all(),
                'spaces' => $group->spaces->map(static fn (Space $space): string => $space->cuid)->values()->all(),
                'space_groups' => $group->spaceGroups->map(static fn (SpaceGroup $spaceGroup): string => $spaceGroup->cuid)->values()->all(),
                // The entitlement keys that give the group (#1386, ADR 0047): the setting of the community
                'entitlement_keys' => $group->rules->map(static fn (AccessGroupRule $rule): string => $rule->entitlement_key)->sort()->values()->all(),
                // Every new member gets the group (#1398, ADR 0083): the setting "New members"
                'for_new_members' => $group->isForNewMembers(),
                'created_at' => $this->date($group->created_at),
            ];
        }
    }

    /**
     * The member tags (#1389, ADR 0060), of both visibilities, with the members who have them
     *
     * @return Generator<int, Row>
     */
    private function memberTags(Community $community): Generator
    {
        foreach (MemberTag::query()->where('community_id', $community->id)->with('members')->lazyById(self::CHUNK) as $tag) {
            /** @var MemberTag $tag */
            yield [
                'cuid' => $tag->cuid,
                'name' => $tag->name,
                'color' => $tag->color->value,
                'visibility' => $tag->visibility->value,
                'members' => $tag->members->map(static fn (User $member): string => $member->cuid)->values()->all(),
                'created_at' => $this->date($tag->created_at),
            ];
        }
    }

    /**
     * The invite links (#1391, ADR 0062), with what they give and who joined through them. Never the token, its hash or
     * the address of a link: the export would give a working link
     *
     * @return Generator<int, Row>
     */
    private function inviteLinks(Community $community): Generator
    {
        $links = InviteLink::query()->where('community_id', $community->id)->with([
            'accessGroups' => static fn ($query) => $query->orderBy('access_groups.id'),
            'memberTags' => static fn ($query) => $query->orderBy('member_tags.id'),
            'uses' => static fn ($query) => $query->with('user')->orderBy('created_at')->orderBy('id'),
        ]);
        foreach ($links->lazyById(self::CHUNK) as $link) {
            /** @var InviteLink $link */
            yield [
                'cuid' => $link->cuid,
                'name' => $link->name,
                'status' => $link->status()->value,
                'active' => $link->active,
                'expires_at' => $this->date($link->expires_at),
                'max_uses' => $link->max_uses,
                'uses_count' => $link->uses_count,
                'access_groups' => $link->accessGroups->map(static fn (AccessGroup $group): string => $group->cuid)->values()->all(),
                'access_days' => $link->access_days,
                'member_tags' => $link->memberTags->map(static fn (MemberTag $tag): string => $tag->cuid)->values()->all(),
                'created_at' => $this->date($link->created_at),
                'uses' => $link->uses->map(fn (InviteLinkUse $use): array => ['user' => $use->user->cuid, 'joined_at' => $this->date($use->created_at)])->values()->all(),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function spaceGroups(Community $community): Generator
    {
        foreach (SpaceGroup::query()->where('community_id', $community->id)->lazyById(self::CHUNK) as $group) {
            yield [
                'cuid' => $group->cuid,
                'name' => $group->name,
                'position' => $group->position,
                'created_at' => $this->date($group->created_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function spaces(Community $community): Generator
    {
        foreach (Space::query()->where('community_id', $community->id)->with('spaceGroup')->lazyById(self::CHUNK) as $space) {
            yield [
                'cuid' => $space->cuid,
                'space_group' => $space->spaceGroup->cuid,
                'name' => $space->name,
                'slug' => $space->slug,
                'description' => $space->description,
                'emoji' => $space->emoji,
                'url' => $space->url,
                'type' => $space->type->value,
                'visibility' => $space->visibility->value,
                'posting_policy' => $space->posting_policy->value,
                'default_notification_level' => $space->default_notification_level?->value,
                // The members without access see the space with a lock (#1421, ADR 0082)
                'show_locked' => $space->show_locked,
                // People comment on the lessons or the pages (#1440)
                'comments_enabled' => $space->comments_enabled,
                'position' => $space->position,
                'created_at' => $this->date($space->created_at),
            ];
        }
    }

    /**
     * The lock screens of the spaces (#1421, ADR 0082), a setting of the community: the text in Markdown (no HTML), the
     * image as an upload of uploads.json, and the ways in, in their order.
     *
     * @return Generator<int, Row>
     */
    private function lockScreens(Community $community): Generator
    {
        foreach (SpaceLockScreen::query()->where('community_id', $community->id)->with(['space', 'image'])->lazyById(self::CHUNK) as $lockScreen) {
            yield [
                'cuid' => $lockScreen->cuid,
                'space' => $lockScreen->space->cuid,
                'title' => $lockScreen->title,
                'body' => $lockScreen->body,
                'image_upload' => $lockScreen->image?->cuid,
                'image_alt' => $lockScreen->image_alt,
                'ways_in' => array_map(static fn (array $wayIn): array => ['name' => $wayIn['name'], 'text' => $wayIn['text'], 'url' => $wayIn['url']], $lockScreen->ways_in),
                'created_at' => $this->date($lockScreen->created_at),
                'updated_at' => $this->date($lockScreen->updated_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function posts(Community $community): Generator
    {
        foreach (Post::query()->where('community_id', $community->id)->whereNull('deleted_at')->with(['space', 'author'])->lazyById(self::CHUNK) as $post) {
            yield [
                'cuid' => $post->cuid,
                'space' => $post->space->cuid,
                ...$this->person('author', $post->author),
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
     * @return Generator<int, Row>
     */
    private function comments(Community $community): Generator
    {
        foreach (Comment::query()->where('community_id', $community->id)->whereNull('deleted_at')->with(['post', 'communityResource', 'event', 'page', 'parent', 'author'])->lazyById(self::CHUNK) as $comment) {
            yield [
                'cuid' => $comment->cuid,
                'post' => $comment->post?->cuid,
                'resource' => $comment->communityResource?->cuid,
                // A comment on an event (#1516)
                'event' => $comment->event?->cuid,
                // A comment on a lesson or a page (#1440)
                'page' => $comment->page?->cuid,
                'parent' => $comment->parent?->cuid,
                ...$this->person('author', $comment->author),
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
    private function pages(Community $community): Generator
    {
        foreach (Page::query()->where('community_id', $community->id)->with(['space', 'author'])->lazyById(self::CHUNK) as $page) {
            yield [
                'cuid' => $page->cuid,
                'space' => $page->space->cuid,
                ...$this->person('author', $page->author),
                'kind' => $page->kind->value,
                'title' => $page->title,
                'slug' => $page->slug,
                'body' => $page->body,
                'video_url' => $page->video_url,
                'free_preview' => $page->free_preview,
                'comments_closed' => $page->comments_closed,
                'position' => $page->position,
                'created_at' => $this->date($page->created_at),
                'updated_at' => $this->date($page->updated_at),
            ];
        }
    }

    /**
     * The programs with their whole path, the drafts too (#1862, ADR 0085): the words of the managers, and the target of each
     * step by its cuid, or its address. A step whose target was deleted has none. Never who does a program.
     *
     * @return Generator<int, Row>
     */
    private function programs(Community $community): Generator
    {
        foreach (Program::query()->where('community_id', $community->id)->with(['accessGroups', 'cohorts.hosts', 'cohorts.people.user', 'cohorts.placesKept.user', 'nextLinks.nextProgram', 'stages.steps.page', 'stages.steps.space', 'stages.steps.event', 'stages.steps.communityResource'])->lazyById(self::CHUNK) as $program) {
            /** @var Program $program */
            yield [
                'cuid' => $program->cuid,
                'title' => $program->title,
                'slug' => $program->slug,
                'emoji' => $program->emoji,
                'outcome' => $program->outcome,
                'description' => $program->description,
                'start_here_for' => $program->start_here_for,
                'door' => $program->door->value,
                'access_groups' => array_values($program->accessGroups->map(static fn (AccessGroup $group): string => $group->cuid)->all()),
                'way_in_name' => $program->way_in_name,
                'way_in_url' => $program->way_in_url,
                'next_programs' => array_values($program->nextLinks->map(static fn (ProgramLink $link): array => ['program' => $link->nextProgram->cuid, 'for_whom' => $link->for_whom])->all()),
                'cohorts' => array_values($program->cohorts->map(fn (Cohort $cohort): array => [
                    'cuid' => $cohort->cuid,
                    'title' => $cohort->title,
                    'slug' => $cohort->slug,
                    'state' => $cohort->state->value,
                    'entry' => $cohort->entry->value,
                    'starts_on' => $cohort->starts_on->toDateString(),
                    'ends_on' => $cohort->ends_on->toDateString(),
                    'entry_until' => $cohort->entry_until?->toDateString(),
                    'time_zone' => $cohort->time_zone,
                    'places' => $cohort->places,
                    'hosts' => array_values($cohort->hosts->map(static fn (User $host): string => $host->cuid)->all()),
                    // Who is in it, as the notice of the entry says. The date of a yes is in the export of the person only
                    'people' => array_values($cohort->people->whereNull('ended_at')->map(static fn (CohortMember $member): string => $member->user->cuid)->all()),
                    'kept_places' => array_values($cohort->placesKept->map(fn (CohortPlace $place): array => ['user' => $place->user->cuid, 'given_at' => $this->date($place->given_at), 'declined_at' => $this->date($place->declined_at)])->all()),
                    'opened_at' => $this->date($cohort->opened_at),
                    'created_at' => $this->date($cohort->created_at),
                    'updated_at' => $this->date($cohort->updated_at),
                ])->all()),
                'state' => $program->state->value,
                'position' => $program->position,
                'published_at' => $this->date($program->published_at),
                'created_at' => $this->date($program->created_at),
                'updated_at' => $this->date($program->updated_at),
                'stages' => $program->stages->map(fn (ProgramStage $stage): array => [
                    'cuid' => $stage->cuid,
                    'title' => $stage->title,
                    'text' => $stage->text,
                    'result' => $stage->result,
                    'steps' => $stage->steps->map(fn (ProgramStep $step): array => [
                        'cuid' => $step->cuid,
                        'kind' => $step->kind->value,
                        'page' => $step->page?->cuid,
                        'space' => $step->space?->cuid,
                        'event' => $step->event?->cuid,
                        'resource' => $step->communityResource?->cuid,
                        'url' => $step->url,
                        'title' => $step->title,
                        'minutes' => $step->minutes,
                        'required' => $step->required,
                        'only_if' => $step->only_if,
                        'created_at' => $this->date($step->created_at),
                    ])->values()->all(),
                ])->values()->all(),
            ];
        }
    }

    /**
     * The events of the events spaces (#1513): the description in Markdown (no HTML), the UTC instants and the zone of
     * the host, the meeting address and the place, the limit of places and the replay choice. The cover is an upload of
     * uploads.json. Never the answers of the members (#1515): they belong to the members, like their notifications, and
     * each member gets their own in the export of their account.
     *
     * @return Generator<int, Row>
     */
    private function events(Community $community): Generator
    {
        foreach (Event::query()->where('community_id', $community->id)->with(['space', 'host', 'creator', 'cover', 'replay'])->lazyById(self::CHUNK) as $event) {
            yield [
                'cuid' => $event->cuid,
                'space' => $event->space->cuid,
                ...$this->person('host', $event->host),
                // Who created the event (ADR 0053 point 5): the owner reads it on the page of the event too
                ...$this->person('created_by', $event->creator),
                'title' => $event->title,
                'slug' => $event->slug,
                'body' => $event->body,
                'state' => $event->state->value,
                'starts_at' => $this->date($event->starts_at->toImmutable()->utc()),
                'ends_at' => $this->date($event->ends_at->toImmutable()->utc()),
                'time_zone' => $event->time_zone,
                'meeting_url' => $event->meeting_url,
                'has_room' => $event->has_room,
                'place' => $event->place,
                'location_visibility' => $event->location_visibility->value,
                'capacity' => $event->capacity,
                'replay_expected' => $event->replay_expected,
                // After the event (#1516): the replay, also when it is not published (#1936), and the notes in Markdown
                'replay_url' => $event->replay?->url,
                'replay_state' => $event->replay?->state->value,
                'replay_published_at' => $this->date($event->replay?->published_at),
                // recording, file or link. The size, the length and the file are of a stored film (#1937); the file is null
                // without the option that puts the films in
                'replay_source' => $event->replay?->source?->value,
                'replay_size_bytes' => $event->replay?->size_bytes,
                'replay_duration_ms' => $event->replay?->duration_ms,
                'replay_file' => $this->collectFilm($event),
                // The film shows a person who went out, and it is deleted then (#1941): it is not in the export
                'replay_deleted_at_the_latest' => $this->date($event->replay?->goes_at),
                'notes' => $event->notes,
                'cover_upload' => $event->cover?->cuid,
                'cover_alt' => $event->cover_alt,
                'sequence' => $event->sequence,
                'created_at' => $this->date($event->created_at),
                'updated_at' => $this->date($event->updated_at),
            ];
        }
    }

    /**
     * The messages of the chat spaces and of the live sessions (#1935). A deleted message stays as an empty marker.
     *
     * @return Generator<int, Row>
     */
    private function chatMessages(Community $community): Generator
    {
        $messages = ChatMessage::query()->where('community_id', $community->id)->whereNull('conversation_id')->with(['space', 'event.space', 'parent', 'author']);
        foreach ($messages->lazyById(self::CHUNK) as $message) {
            yield [
                'cuid' => $message->cuid,
                'space' => $message->spaceOfPlace()?->cuid,
                'event' => $message->event?->cuid,
                'parent' => $message->parent?->cuid,
                ...$this->person('author', $message->author),
                'body' => $message->body,
                'edited_at' => $this->date($message->edited_at),
                'deleted_at' => $this->date($message->deleted_at),
                'created_at' => $this->date($message->created_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function reactions(Community $community, bool $withDirectMessages): Generator
    {
        $reactions = Reaction::query()->where('community_id', $community->id)->with(['user', 'post', 'comment', 'chatMessage']);
        if (! $withDirectMessages) {
            $reactions->whereDoesntHave('chatMessage', static fn ($query) => $query->whereNotNull('conversation_id'));
        }

        foreach ($reactions->lazyById(self::CHUNK) as $reaction) {
            [$type, $item] = match (true) {
                $reaction->post_id !== null => ['post', $reaction->post?->cuid],
                $reaction->comment_id !== null => ['comment', $reaction->comment?->cuid],
                default => ['chat_message', $reaction->chatMessage?->cuid],
            };

            yield [
                ...$this->person('user', $reaction->user),
                'item_type' => $type,
                'item' => $item,
                'emoji' => $reaction->emoji,
                'created_at' => $this->date($reaction->created_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function resources(Community $community): Generator
    {
        $resources = CommunityResource::query()->where('community_id', $community->id)->with(['resource', 'space', 'capture', 'curator.user']);
        foreach ($resources->lazyById(self::CHUNK) as $resource) {
            yield [
                'cuid' => $resource->cuid,
                'space' => $resource->space->cuid,
                'name' => $resource->name,
                'description' => $resource->description,
                'url' => $resource->resource->url,
                'type' => $resource->type->value,
                'level' => $resource->level->value,
                'is_featured' => $resource->is_featured,
                ...$this->person('curator', $resource->curator?->user),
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
    private function quizzes(Community $community): Generator
    {
        foreach (Quiz::query()->where('community_id', $community->id)->with(['page', 'questions.choices'])->lazyById(self::CHUNK) as $quiz) {
            $questions = [];
            foreach ($quiz->questions->sortBy('position') as $question) {
                $choices = [];
                foreach ($question->choices->sortBy('position') as $choice) {
                    $choices[] = [
                        'cuid' => $choice->cuid,
                        'position' => $choice->position,
                        'label' => $choice->label,
                        'is_correct' => $choice->is_correct,
                    ];
                }
                $questions[] = [
                    'cuid' => $question->cuid,
                    'position' => $question->position,
                    'kind' => $question->kind->value,
                    'prompt' => $question->prompt,
                    'explanation' => $question->explanation,
                    'choices' => $choices,
                ];
            }

            yield [
                'cuid' => $quiz->cuid,
                'page' => $quiz->page->cuid,
                'pass_mark' => $quiz->pass_mark,
                'questions' => $questions,
                'created_at' => $this->date($quiz->created_at),
                'updated_at' => $this->date($quiz->updated_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function courseMaterials(Community $community): Generator
    {
        foreach (CourseMaterial::query()->where('community_id', $community->id)->with(['space', 'page'])->lazyById(self::CHUNK) as $material) {
            yield [
                'cuid' => $material->cuid,
                'space' => $material->space->cuid,
                'page' => $material->page?->cuid,
                'title' => $material->title,
                'position' => $material->position,
                'kind' => $material->kind->value,
                'url' => $material->url,
                'file_name' => $material->file_name,
                'mime_type' => $material->mime_type,
                'size_bytes' => $material->size_bytes,
                'file' => $this->collectFile('materials', $material->cuid, $material->disk, $material->path),
                'created_at' => $this->date($material->created_at),
                'updated_at' => $this->date($material->updated_at),
            ];
        }
    }

    /**
     * @return Generator<int, Row>
     */
    private function uploads(Community $community): Generator
    {
        foreach (Upload::query()->where('community_id', $community->id)->with('user')->lazyById(self::CHUNK) as $upload) {
            yield [
                'cuid' => $upload->cuid,
                ...$this->person('user', $upload->user),
                'alt' => $upload->alt,
                'mime_type' => $upload->mime_type,
                'width' => $upload->width,
                'height' => $upload->height,
                'size_bytes' => $upload->size_bytes,
                'file' => $this->collectFile('uploads', $upload->cuid, $upload->disk, $upload->path),
                'created_at' => $this->date($upload->created_at),
            ];
        }
    }

    /**
     * The moderation cases (#1394, ADR 0081, section 10.3 of the reports design): the item by its kind and cuid, its
     * author, the state, the decision with its rule and its note, who decided, the dates and the copy of the content, with
     * the reports (who reported, the reason, the text, the statement of good faith and the date). A case of a direct
     * message only with the option, like the messages themselves. A case about the content or the profile of the owner
     * of today (a member who became the owner after the report) is left out: an author never reads who reported them, and
     * the owner gets the reports about their content in their own data export.
     *
     * @return Generator<int, Row>
     */
    private function moderationCases(Community $community, bool $withDirectMessages): Generator
    {
        $cases = ModerationCase::query()
            ->where('community_id', $community->id)
            ->where(static fn (Builder $query) => $query->whereNull('author_id')->orWhere('author_id', '!=', $community->owner_id))
            ->with([
                'author',
                'decider',
                'reports' => static fn ($query) => $query->with('reporter')->orderBy('id'),
            ]);
        if (! $withDirectMessages) {
            $cases->where('item_kind', '!=', KnowiiReportItemKind::DirectMessage)->whereNull('conversation_id');
        }

        foreach ($cases->lazyById(self::CHUNK) as $case) {
            yield [
                'cuid' => $case->cuid,
                'item_kind' => $case->item_kind->value,
                'item' => $case->item_cuid,
                ...$this->person('author', $case->author),
                // `report`: a report of a member opened it; `team`: a person of the team removed the content directly
                'source' => $case->source->value,
                'status' => $case->status->value,
                'content_action' => $case->content_action?->value,
                'member_removed' => $case->member_removed,
                'ground' => $case->ground?->value,
                'note' => $case->note,
                ...$this->person('decided_by', $case->decider),
                'content_title' => $case->content_title,
                'content_copy' => $case->content_copy,
                'content_copied_at' => $this->date($case->content_copied_at),
                'created_at' => $this->date($case->created_at),
                'decided_at' => $this->date($case->decided_at),
                'closed_at' => $this->date($case->closed_at),
                'reports' => $case->reports->map(fn (Report $report): array => [
                    'cuid' => $report->cuid,
                    ...$this->person('reporter', $report->reporter),
                    'reason' => $report->reason->value,
                    'text' => $report->text,
                    'good_faith' => $report->good_faith,
                    'created_at' => $this->date($report->created_at),
                ])->values()->all(),
            ];
        }
    }

    /**
     * Direct messages (only with the option): the participants and the messages of each conversation
     *
     * @return Generator<int, Row>
     */
    private function conversations(Community $community): Generator
    {
        foreach (Conversation::query()->where('community_id', $community->id)->with('participants')->lazyById(self::CHUNK) as $conversation) {
            $participants = [];
            foreach ($conversation->participants as $participant) {
                $participants[] = ['user' => $participant->cuid, 'username' => $participant->username, 'name' => $participant->name];
            }

            $messages = [];
            foreach ($conversation->messages()->with('author')->lazyById(self::CHUNK) as $message) {
                $messages[] = [
                    'cuid' => $message->cuid,
                    ...$this->person('author', $message->author),
                    'body' => $message->body,
                    // `left`: the line that says that the author left the group conversation (ADR 0028), without a text
                    'notice' => $message->notice,
                    'edited_at' => $this->date($message->edited_at),
                    'deleted_at' => $this->date($message->deleted_at),
                    'created_at' => $this->date($message->created_at),
                ];
            }

            yield [
                'cuid' => $conversation->cuid,
                'participants' => $participants,
                'messages' => $messages,
                'created_at' => $this->date($conversation->created_at),
            ];
        }
    }

    /**
     * A user as a cuid, null for a deleted user. A user who is not in the member list (an author who left) comes with
     * the username and the name.
     *
     * @return array<string, string|array<string, string>|null>
     */
    private function person(string $key, ?User $user): array
    {
        if ($user === null) {
            return [$key => null];
        }
        if (isset($this->memberIds[$user->id])) {
            return [$key => $user->cuid];
        }

        return [$key => $user->cuid, $key.'_details' => ['username' => $user->username, 'name' => $user->name]];
    }

    private function date(?CarbonInterface $date): ?string
    {
        return $date?->toIso8601String();
    }

    /**
     * The path of a stored film in the zip file, or null: no film, no option, or a film that is not there. Also null for a film that shows somebody
     * who went out (#1941): it is deleted on its last day, and a copy of it in an export would stay
     *
     * @throws StorageUnavailableException When nobody knows whether it is there
     */
    private function collectFilm(Event $event): ?string
    {
        $film = $event->replay;
        if (! $this->withFilms || $film?->path === null || $film->disk === null || $film->goes_at !== null) {
            return null;
        }
        $path = FilePlaces::readablePath($film->disk, $film->path);
        if ($path === null) {
            $this->missingFilms[] = $event->cuid;

            return null;
        }
        $entry = 'files/replays/'.$event->cuid.'.mp4';
        $this->films[$entry] = ['place' => $film->disk, 'path' => $film->path, 'file' => $path];

        return $entry;
    }

    /**
     * Copies a stored file to the folder of the export, to put it in the zip file. Returns its path in the zip file, null
     * when the file is not on its disk any more.
     *
     * @throws StorageUnavailableException When nobody knows whether it is there
     */
    private function collectFile(string $folder, string $cuid, ?string $disk, ?string $path): ?string
    {
        if ($disk === null || $path === null || $path === '') {
            return null;
        }

        $copy = $this->folder->path.'/file-'.count($this->files);
        if (FilePlaces::find($disk, $path)?->copyTo($copy) !== true) {
            return null;
        }

        $entry = 'files/'.$folder.'/'.$cuid.'-'.basename($path);
        $this->files[$entry] = $copy;

        return $entry;
    }

    /**
     * @param  list<string>  $jsonFiles
     */
    private function zip(array $jsonFiles, bool $withDirectMessages): void
    {
        $zip = new ZipArchive;
        if ($zip->open($this->folder->archive(), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create the export file');
        }

        foreach ($this->films as $entry => $film) {
            // Opened now: a person who deletes this film while the file is written does not stop the export
            if (! @$zip->addFile($film['file'], $entry, flags: ZipArchive::FL_OPEN_FILE_NOW)) {
                clearstatcache(true, $film['file']);
                try {
                    // The place can be away since the film was found: this stops the export
                    $isThere = FilePlaces::readablePath($film['place'], $film['path']) !== null;
                } catch (StorageUnavailableException $e) {
                    // Without this, the end of the object writes a file with the films until here
                    $zip->unchangeAll();
                    $zip->close();

                    throw $e;
                }
                if ($isThere) {
                    throw new RuntimeException('Cannot read the film of the event '.basename($entry, '.mp4').' for the export file');
                }
                $this->missingFilms[] = basename($entry, '.mp4');

                continue;
            }
            // A film is compressed already: a second time takes long and saves nothing
            $zip->setCompressionName($entry, ZipArchive::CM_STORE);
        }
        if ($this->missingFilms !== []) {
            Log::warning('The export leaves out films that are gone or that cannot be read', ['events' => $this->missingFilms]);
        }
        // After the films: it names the ones that are not in the file
        $zip->addFromString('README.txt', $this->readme($jsonFiles, $withDirectMessages));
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
    private function readme(array $jsonFiles, bool $withDirectMessages): string
    {
        $lines = [
            'Knowii community export',
            '',
            'Format version: '.JsonExportFile::FORMAT_VERSION,
            'Created: '.now()->toIso8601String(),
            '',
            'The JSON files are UTF-8. People are named by their identifier (cuid). The member list in community.json',
            'gives the username, name and email address of each member. The owner is the first member. Its joined date is',
            'the creation date of the community.',
            '',
            'Files:',
            '',
        ];
        $descriptions = [
            'community.json' => 'the community, who can join it and until when nobody new can join (`joins_paused_until`), the landing space of new members, its members, invitations (with who sent each one, the access groups and the member tags that it gives at the join, for how many days it gives the groups (`access_days`, empty without an end), and whether it hides the person from the member lists at the join), the imports of invitations from a file with their rows (the address, the role, the names of the groups and the tags, the result and the reason), the people removed who cannot join again by themselves, the open question to a member about a new owner (`ownership_offer`), access groups (whether every new member gets each, its members, and why each one is in it: the kind of the reason, who gave it or took it away, the invite link, the dates, the number of days that an invitation or a link gave and the note, and the reasons that ended), member tags (the name, the color, who sees it and the members who have it), invite links (the name, the state, the end, the maximum and the count of the joins, the access groups (with the number of days) and the member tags that each gives, and who joined through it and when; never the address of a link), space groups and spaces',
            'posts.json' => 'the posts (Markdown)',
            'comments.json' => 'the comments on posts, on resources, on events and on lessons and pages (Markdown)',
            'pages.json' => 'the pages and the lessons (Markdown)',
            'programs.json' => 'the programs, the drafts too, with the access groups whose people can start each one by their cuid, the link for the others, the programs that come next by their cuid with the words that say for whom each one is, their cohorts (the days, the time zone, the state, the places, the cuid of each host, the cuid of each person who is in it, and the kept places), their stages and their steps in order: what the managers wrote, and the page, the lesson, the course or the space, the event or the resource of each step by its cuid, or its web address; never what a member did in a program',
            'events.json' => 'the events of the events spaces, with their host and the member who created them, their description (Markdown), times, zone, meeting address, live room and place, their replay (its link, its state and the date of its publication; for a stored film its source, its size in bytes, its length in milliseconds and its file; for a film that shows a person who went out, and that is not in this export, the day on which it is deleted; never who is in it or who went out) and their notes (Markdown)',
            'chat-messages.json' => 'the messages of the chat spaces and of the live sessions (with the event)',
            'reactions.json' => 'the reactions to posts, comments and messages',
            'resources.json' => 'the resources with their address and the saved copy of the page (Markdown)',
            'quizzes.json' => 'the quizzes with their questions and choices',
            'course-materials.json' => 'the course materials (links and files)',
            'uploads.json' => 'the uploaded images',
            'lock-screens.json' => 'the lock screens of the spaces: what the managers write for the members who cannot read a space (Markdown), its image and its ways in',
            'moderation.json' => 'the reports of the members and the decisions of the team: for each reported item its kind and cuid, its author, the state, what the team did (the action on the content, whether it removed the member, the rule and the note to the author), who decided, the dates and the copy of the content (for a profile, the fields that members could see) as it was at the first report, with each report (who reported, the reason, the text, the statement of good faith and the date)',
            'conversations.json' => 'the direct messages, with their participants, and the lines that say that a member left a group (notice "left")',
        ];
        if ($this->withPlans) {
            $descriptions['community.json'] .= ', the plan of the community (`plan`), the plan of before that it keeps (`plan_of_before`) and since which day, and the plans that the team of the site gave to it by hand (`plans_given`: the reason, the first and the last day, and the end with its reason; never who gave it)';
        }
        foreach ($jsonFiles as $name) {
            $lines[] = $name.': '.$descriptions[$name];
        }
        $lines[] = 'files/uploads/: the uploaded images, named after their cuid (see uploads.json)';
        $lines[] = 'An image in a text has its address on '.TextAddresses::instance().'. The last part of the address starts with the cuid of the image, as the name of its file in files/uploads/.';
        $lines[] = 'files/materials/: the files of the course materials, named after their cuid (see course-materials.json)';
        if ($this->withFilms) {
            $lines[] = 'files/replays/: the stored films of the replays, named after the cuid of their event (see events.json)';
            if ($this->missingFilms !== []) {
                $lines[] = 'These events have a film that was deleted, or that the server could not read: '.implode(', ', $this->missingFilms);
            }
        }
        $lines[] = '';
        $lines[] = 'Left out:';
        $lines[] = '';
        $lines[] = $withDirectMessages
            ? '1. Nothing of the direct messages: they are included, because the operator asked for them.'
            : '1. The direct messages, the reactions to them and the reports on them: they are private between their participants.';
        $lines[] = '2. The internal numeric identifiers, the password hashes, the tokens, the two-factor secrets, the HTML that Knowii derives from the Markdown, and the list of identifiers, times and choices that keeps out what was deleted or taken out of a replay when this site goes back to a backup. A newer replay of an event that is not published yet is left out too.';
        $lines[] = '3. The data of other communities, the avatars and profile fields of the members (a reported profile has its copy in moderation.json), the mentions and the read markers.';
        $lines[] = '4. The reports about the content and the profile of the owner: an author never reads who reported them. The owner gets the reports about their content in the export of their own data.';
        $lines[] = '5. The lessons that the members marked as done and their quiz results: each member finds their own in the export of their own data. The same for a person who said that they did not agree to be in a replay: who it was and what they wrote.';
        if (! $this->withFilms) {
            $lines[] = '6. The stored films of the replays: events.json has the size of each one. The people who run an event can save its film from the page of the event, and the operator of the instance can make an export with the films.';
        }

        return implode("\n", $lines)."\n";
    }
}
