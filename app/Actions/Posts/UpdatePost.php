<?php

namespace App\Actions\Posts;

use App\Contracts\Posts\UpdatesPosts;
use App\Events\Spaces\SpaceContentChanged;
use App\Models\Post;
use App\Models\User;
use App\Support\PlainText;
use App\Support\Search\SearchIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class UpdatePost implements UpdatesPosts
{
    /**
     * The author edits the title or the body. The slug stays, so links keep working.
     */
    final public function update(User $user, Post $post, array $input): Post
    {
        Log::info('Processing request to update a post', ['post' => $post->cuid]);

        Gate::forUser($user)->authorize('update', $post);

        PlainText::clean($input, ['title']);
        /** @var array{title?: string, body?: string} $validated */
        $validated = Validator::make($input, CreatePost::rules(false))->validate();

        $changes = [];
        if (array_key_exists('title', $validated)) {
            $changes['title'] = trim($validated['title']);
        }
        if (array_key_exists('body', $validated)) {
            $changes['body'] = $validated['body'];
            $changes['body_html'] = $post->renderBodyAndSyncMentions($validated['body'], $post->author);
        }

        if ($changes !== []) {
            DB::transaction(static function () use ($post, $changes): void {
                if (array_key_exists('body', $changes)) {
                    $post->syncUploadUsages($changes['body']);
                }
                $post->update([...$changes, 'edited_at' => now()]);
                SearchIndex::put($post);
            });
            event(SpaceContentChanged::forPost(SpaceContentChanged::POST_UPDATED, $post));
        }

        return $post;
    }
}
