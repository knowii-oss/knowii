<?php

namespace App\Actions\Reports;

use App\Constants;
use App\Contracts\Chat\DeletesChatMessages;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\Posts\DeletesPosts;
use App\Contracts\Reports\DecidesModerationCases;
use App\Contracts\Resources\DeletesCommunityResources;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiReportItemKind;
use App\Events\ModerationCases\ModerationCasesChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\User;
use App\Support\CommunityRoles;
use App\Support\InvitationGrants;
use App\Support\PlainText;
use App\Support\ReportableItem;
use App\Support\ReportableItems;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as ValidatorInstance;

/**
 * A person of the team decides on an open moderation case (#1394, slice R2b of the reports design, decisions 9 and 19).
 *
 * The answers, in this order: a case that the person may not decide on, or of another community (404, the answer of a
 * case that does not exist); the fields (400); with `remove_member`, a token without `communities:write` or a person
 * without "manage members" or of a rank too low (403), and an author who is no longer a member (422); a case that is no
 * longer open (409, with who decided); an item that went or became a marker (422: the nightly close makes the case `gone`).
 *
 * "Keep" leaves the item. "Remove" goes through the delete of a moderator (DeletePost, DeleteComment, DeleteChatMessage,
 * DeleteCommunityResource) with its marker rule of ADR 0050 (a direct message, which nobody moderates outside a report,
 * goes through DeletesChatMessages::removeByDecision() and stays as a marker), and `delete_replies` takes the comments of a post or the
 * replies of a comment with it. A profile is kept: the action on it is the removal of the member. `remove_member` goes
 * through RemoveCommunityMember: the content of the member stays, and they cannot join again by themselves. A removal
 * names its rule; the note to the author is required for "Illegal content" and "A rule of this community", and a "keep"
 * has neither: nobody reads them.
 *
 * The row of the case is locked: of two decisions at once, the second one finds the case decided. The case keeps its copy
 * and its author: they are the record of the decision. The log lines hold cuids only.
 */
class DecideModerationCase implements DecidesModerationCases
{
    public const string GONE_MESSAGE = 'This :kind is no longer there.';

    public const string NOT_A_MEMBER_MESSAGE = ':name is no longer a member of this community.';

    public const string DECIDED_MESSAGE = ':name decided already: :result.';

    public const string CLOSED_MESSAGE = 'This report is closed already: :result.';

    final public function decide(User $user, Community $community, ModerationCase $case, array $input): ModerationCase
    {
        if ($case->community_id !== $community->id || ! Gate::forUser($user)->allows('decide', $case)) {
            throw (new ModelNotFoundException)->setModel(ModerationCase::class, [$case->cuid]);
        }

        Log::info('Processing request to decide a moderation case', ['community' => $community->cuid, 'case' => $case->cuid]);

        $decision = self::validated($case, $input);
        if ($decision['remove_member']) {
            self::assertMayRemoveMember($user, $community, $case);
        }

        // The people who may decide on the case, read before the decision: the case was in their queue
        $changed = ModerationCasesChanged::forCases($community, [$case]);

        $decided = DB::transaction(static function () use ($user, $community, $case, $decision): ModerationCase {
            $locked = ModerationCase::query()->whereKey($case->id)->lockForUpdate()->first()
                ?? throw (new ModelNotFoundException)->setModel(ModerationCase::class, [$case->cuid]);
            if (! $locked->isOpen()) {
                throw new ConflictException(self::closedMessage($locked));
            }

            $item = ReportableItems::find($community, $locked->item_kind, $locked->item_cuid);
            // The profile of a person who left stays: the team can still keep it
            $formerMember = $locked->item_kind === KnowiiReportItemKind::Profile && $locked->profile_user_id !== null;
            if (($item === null || $item->isMarker) && ! $formerMember) {
                throw new BusinessException(str_replace(':kind', $locked->item_kind->label(), self::GONE_MESSAGE));
            }

            if ($decision['content_action']->removes() && $item !== null) {
                self::removeContent($user, $locked, $item, $decision['delete_replies']);
            }
            if ($decision['remove_member'] && $locked->author !== null) {
                app(RemovesCommunityMembers::class)->remove($user, $community, $locked->author->cuid);
            }

            $locked->forceFill([
                'status' => KnowiiModerationCaseStatus::Decided,
                'content_action' => $decision['content_action'],
                'member_removed' => $decision['remove_member'],
                'ground' => $decision['ground'],
                'note' => $decision['note'],
                'decided_by' => $user->id,
                'decided_at' => now(),
                'closed_at' => now(),
            ])->save();

            return $locked;
        });

        Log::info('Moderation case decided', ['community' => $community->cuid, 'case' => $decided->cuid]);
        if ($changed !== null) {
            event($changed);
        }

        return $decided->load(['author', 'space', 'decider', 'reports.reporter'])->loadCount('reports');
    }

    /**
     * The fields of the decision. "Remove" on a post or a comment can take its replies; a profile is kept, and the action on
     * it is the removal of the member. A removal of the content or of the member names its rule; the note is required for
     * two rules; a "keep" carries no rule and no note.
     *
     * @param  array<mixed>  $input
     * @return array{content_action: KnowiiModerationContentAction, delete_replies: bool, remove_member: bool, ground: ?KnowiiModerationGround, note: ?string}
     */
    private static function validated(ModerationCase $case, array $input): array
    {
        PlainText::clean($input, [], ['note']);
        $validator = Validator::make($input, [
            'content_action' => ['required', 'string', Rule::in([KnowiiModerationContentAction::Kept->value, KnowiiModerationContentAction::Removed->value])],
            'delete_replies' => ['sometimes', 'boolean'],
            'remove_member' => ['sometimes', 'boolean'],
            'ground' => ['nullable', 'string', Rule::enum(KnowiiModerationGround::class)],
            'note' => ['nullable', 'string', 'max:'.Constants::MODERATION_NOTE_MAX_LENGTH],
        ]);
        $validator->after(static function (ValidatorInstance $validator) use ($case, $input): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $removes = $input['content_action'] === KnowiiModerationContentAction::Removed->value;
            $withReplies = filter_var($input['delete_replies'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $removeMember = filter_var($input['remove_member'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $ground = is_string($input['ground'] ?? null) ? KnowiiModerationGround::from($input['ground']) : null;
            $note = $input['note'] ?? null;

            if ($removes && $case->item_kind === KnowiiReportItemKind::Profile) {
                $validator->errors()->add('content_action', 'A profile is kept. To act on it, remove the member from the community.');
            }
            if ($withReplies && (! $removes || ! in_array($case->item_kind, [KnowiiReportItemKind::Post, KnowiiReportItemKind::Comment], true))) {
                $validator->errors()->add('delete_replies', 'Only the removal of a post or a comment also deletes its replies.');
            }
            if (! $removes && ! $removeMember) {
                if ($ground !== null) {
                    $validator->errors()->add('ground', 'A rule goes with a removal only.');
                }
                if ($note !== null) {
                    $validator->errors()->add('note', 'A note to the author goes with a removal only.');
                }

                return;
            }
            if ($ground === null) {
                $validator->errors()->add('ground', 'Choose the rule that it breaks.');
            } elseif ($ground->needsNote() && $note === null) {
                $validator->errors()->add('note', 'Name the law or the rule, and say why.');
            }
        });

        /** @var array{content_action: string, delete_replies?: bool|int|string, remove_member?: bool|int|string, ground?: string|null, note?: string|null} $validated */
        $validated = $validator->validate();
        $ground = $validated['ground'] ?? null;

        return [
            'content_action' => self::contentAction($validated['content_action'], filter_var($validated['delete_replies'] ?? false, FILTER_VALIDATE_BOOLEAN)),
            'delete_replies' => filter_var($validated['delete_replies'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'remove_member' => filter_var($validated['remove_member'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'ground' => $ground !== null ? KnowiiModerationGround::from($ground) : null,
            'note' => $validated['note'] ?? null,
        ];
    }

    private static function contentAction(string $value, bool $withReplies): KnowiiModerationContentAction
    {
        if ($value === KnowiiModerationContentAction::Kept->value) {
            return KnowiiModerationContentAction::Kept;
        }

        return $withReplies ? KnowiiModerationContentAction::RemovedWithReplies : KnowiiModerationContentAction::Removed;
    }

    /**
     * The removal of the member asks what the route of the removal asks (ADR 0017): the token ability of that route, the
     * right "manage members" and a rank above the member. Checked before anything changes.
     */
    private static function assertMayRemoveMember(User $user, Community $community, ModerationCase $case): void
    {
        if (! InvitationGrants::tokenAllows($user, 'communities:write')) {
            throw new AuthorizationException('The removal of a member also needs the ability communities:write.');
        }
        Gate::forUser($user)->authorize('removeCommunityMember', $community);

        $author = $case->author;
        $membership = $author !== null ? $community->getMemberById($author->id) : null;
        if ($author === null || $membership === null) {
            throw new BusinessException(str_replace(':name', $author->name ?? 'The author', self::NOT_A_MEMBER_MESSAGE));
        }
        if (! CommunityRoles::canActOn($user, $community, $membership->role)) {
            throw new AuthorizationException('You cannot remove this member');
        }
    }

    /**
     * The delete of a moderator, with its option for the replies. A direct message has no delete of a moderator: the
     * decision on its case removes it (ADR 0028, point 3).
     */
    private static function removeContent(User $user, ModerationCase $case, ReportableItem $item, bool $withReplies): void
    {
        $model = $item->model;
        match (true) {
            $model instanceof Post => app(DeletesPosts::class)->delete($user, $model, ['delete_comments' => $withReplies]),
            $model instanceof Comment => app(DeletesComments::class)->delete($user, $model, ['delete_replies' => $withReplies]),
            $model instanceof ChatMessage && $model->isDirectMessage() => app(DeletesChatMessages::class)->removeByDecision($user, $model, $case),
            $model instanceof ChatMessage => app(DeletesChatMessages::class)->delete($user, $model),
            $model instanceof CommunityResource => app(DeletesCommunityResources::class)->delete($user, $model),
            // A profile is never removed as content: the validation refuses it
            $model instanceof User => null,
        };
    }

    /**
     * The answer of a case that is no longer open: who decided and the result, as the team reads them
     */
    private static function closedMessage(ModerationCase $case): string
    {
        $result = $case->resultForReporter()->label();
        $decider = $case->status === KnowiiModerationCaseStatus::Decided ? $case->decider : null;

        return $decider !== null
            ? str_replace([':name', ':result'], [$decider->name, $result], self::DECIDED_MESSAGE)
            : str_replace(':result', $result, self::CLOSED_MESSAGE);
    }
}
