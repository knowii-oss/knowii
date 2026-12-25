<?php

namespace Database\Factories;

use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiReportItemKind;
use App\Models\Community;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Visus\Cuid2\Cuid2;

/**
 * @extends Factory<ModerationCase>
 */
class ModerationCaseFactory extends Factory
{
    /**
     * An open case on a new post. The tests name the item: `onPost()`, or the columns.
     *
     * @return array<string, mixed>
     */
    final public function definition(): array
    {
        return [
            'cuid' => (new Cuid2)->toString(),
            'item_kind' => KnowiiReportItemKind::Post,
            'post_id' => Post::factory(),
            'community_id' => fn (array $attributes) => Post::query()->whereKey($attributes['post_id'])->value('community_id'),
            'item_cuid' => fn (array $attributes) => Post::query()->whereKey($attributes['post_id'])->value('cuid'),
            'space_id' => fn (array $attributes) => Post::query()->whereKey($attributes['post_id'])->value('space_id'),
            'author_id' => fn (array $attributes) => Post::query()->whereKey($attributes['post_id'])->value('author_id'),
            'status' => KnowiiModerationCaseStatus::Open,
            'content_title' => 'A reported post',
            'content_copy' => 'The text as it was reported',
            'content_copied_at' => now(),
        ];
    }

    final public function onPost(Post $post): static
    {
        return $this->state(fn () => [
            'item_kind' => KnowiiReportItemKind::Post,
            'post_id' => $post->id,
            'community_id' => $post->community_id,
            'item_cuid' => $post->cuid,
            'space_id' => $post->space_id,
            'author_id' => $post->author_id,
            'content_title' => $post->title,
            'content_copy' => $post->body,
        ]);
    }

    /**
     * An open case on an event: its author is its host
     */
    final public function onEvent(Event $event): static
    {
        return $this->state(fn () => [
            'item_kind' => KnowiiReportItemKind::Event,
            'post_id' => null,
            'event_id' => $event->id,
            'community_id' => $event->community_id,
            'item_cuid' => $event->cuid,
            'space_id' => $event->space_id,
            'author_id' => $event->host_id,
            'content_title' => $event->title,
            'content_copy' => $event->body,
        ]);
    }

    /**
     * An open case on the profile of a member: no space
     */
    final public function onProfile(User $user, Community $community): static
    {
        return $this->state(fn () => [
            'item_kind' => KnowiiReportItemKind::Profile,
            'post_id' => null,
            'profile_user_id' => $user->id,
            'community_id' => $community->id,
            'item_cuid' => $user->cuid,
            'space_id' => null,
            'author_id' => $user->id,
            'content_title' => $user->name,
            'content_copy' => 'Username: '.$user->username,
        ]);
    }

    /**
     * Decided by a person of the team: kept, unless the test gives another action
     */
    final public function decided(KnowiiModerationContentAction $action = KnowiiModerationContentAction::Kept, ?User $by = null): static
    {
        return $this->state(fn () => [
            'status' => KnowiiModerationCaseStatus::Decided,
            'content_action' => $action,
            'ground' => $action->removes() ? KnowiiModerationGround::PolicySpam : null,
            'decided_by' => $by?->id,
            'decided_at' => now(),
            'closed_at' => now(),
        ]);
    }

    final public function kept(?User $by = null): static
    {
        return $this->decided(KnowiiModerationContentAction::Kept, $by);
    }

    /**
     * Closed because its item went before a decision: the copy is cleared
     */
    final public function gone(): static
    {
        return $this->state(fn () => [
            'status' => KnowiiModerationCaseStatus::Gone,
            'content_title' => null,
            'content_copy' => null,
            'closed_at' => now(),
        ]);
    }

    final public function held(): static
    {
        return $this->state(fn () => ['held_at' => now()]);
    }
}
