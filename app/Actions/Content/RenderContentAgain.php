<?php

namespace App\Actions\Content;

use App\Contracts\Content\RendersContentAgain;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Event;
use App\Models\Page;
use App\Models\Post;
use App\Models\QuizQuestion;
use App\Models\SpaceLockScreen;
use App\Support\Markdown;
use App\Support\Search\SearchIndex;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Renders the stored HTML of member Markdown again (#1207, ADR 0040), in chunks, so that old content gets what the
 * renderer learned since (galleries, `srcset`). Safe to run again: a row whose HTML does not change is not written.
 *
 * An item that needs new HTML is read again under its lock, in one transaction with the write: the new HTML is always the one of the
 * text of that moment.
 *
 * It writes with the query builder (no model event, no `updated_at`) and never syncs the mentions: the mentions, the
 * notifications and the broadcast events belong to the moment a member writes. The mention links are rendered as
 * they are today (`Markdown::renderWithMentions`), with the members of the community now.
 */
final class RenderContentAgain implements RendersContentAgain
{
    private const int CHUNK = 100;

    final public function renderAgain(bool $dryRun = false): array
    {
        return [
            'posts' => $this->renderAll(
                Post::query()->with('community'),
                [['body', 'body_html']],
                static fn (Post $post, string $body): string => Markdown::renderWithMentions($body, $post->community)->html,
                $dryRun,
            ),
            'comments' => $this->renderAll(
                Comment::query()->with('community'),
                [['body', 'body_html']],
                static fn (Comment $comment, string $body): string => Markdown::renderWithMentions($body, $comment->community)->html,
                $dryRun,
            ),
            // Chat messages and direct messages (the ones with a conversation)
            'chat_messages' => $this->renderAll(
                ChatMessage::query()->with('community'),
                [['body', 'body_html']],
                static fn (ChatMessage $message, string $body): string => Markdown::renderWithMentions($body, $message->community)->html,
                $dryRun,
            ),
            // Pages are rendered without mentions
            'pages' => $this->renderAll(
                Page::query(),
                [['body', 'body_html']],
                static fn (Page $page, string $body): string => Markdown::render($body),
                $dryRun,
            ),
            // The descriptions of the events (#1513) and their notes (#1516), without mentions like pages
            'events' => $this->renderAll(
                Event::query(),
                [['body', 'body_html'], ['notes', 'notes_html']],
                static fn (Event $event, string $body): string => $body === '' ? '' : Markdown::render($body),
                $dryRun,
            ),
            'quiz_questions' => $this->renderAll(
                QuizQuestion::query(),
                [['prompt', 'prompt_html'], ['explanation', 'explanation_html']],
                static fn (QuizQuestion $question, string $markdown): string => Markdown::render($markdown),
                $dryRun,
            ),
            // The lock screens of the spaces (#1421, ADR 0082): without mentions and without video players, as at the save
            'lock_screens' => $this->renderAll(
                SpaceLockScreen::query(),
                [['body', 'body_html']],
                static fn (SpaceLockScreen $lockScreen, string $body): string => Markdown::render($body, videos: false),
                $dryRun,
            ),
        ];
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<array{0: string, 1: string}>  $columns  The Markdown column and the HTML column
     * @param  Closure(TModel, string): string  $render
     * @return array{checked: int, changed: int}
     */
    private function renderAll(Builder $query, array $columns, Closure $render, bool $dryRun): array
    {
        $counts = ['checked' => 0, 'changed' => 0];

        $query->orderBy($query->getModel()->getKeyName())->chunkById(self::CHUNK, static function ($models) use ($query, $columns, $render, $dryRun, &$counts) {
            foreach ($models as $model) {
                $counts['checked']++;
                if (self::changesOf($model, $columns, $render) === []) {
                    continue;
                }

                $counts['changed'] += $dryRun ? 1 : DB::transaction(static function () use ($query, $model, $columns, $render): int {
                    // The lock of an edit: a new comment or a reaction does not wait for it
                    $now = (clone $query)->whereKey($model->getKey())->lock('for no key update')->first();
                    $changes = $now === null ? [] : self::changesOf($now, $columns, $render);
                    if ($now === null || $changes === []) {
                        return 0;
                    }
                    // The query builder: no model event, and `updated_at` stays as it is
                    $now->newQuery()->whereKey($now->getKey())->toBase()->update($changes);
                    // The words of the search are the ones of the HTML (#123)
                    if ($now instanceof Post || $now instanceof Page || $now instanceof Comment) {
                        SearchIndex::put($now);
                    }

                    return 1;
                });
            }
        });

        return $counts;
    }

    /**
     * The HTML columns of an item that change when its Markdown is rendered now
     *
     * @template TModel of Model
     *
     * @param  TModel  $model
     * @param  list<array{0: string, 1: string}>  $columns
     * @param  Closure(TModel, string): string  $render
     * @return array<string, string>
     */
    private static function changesOf(Model $model, array $columns, Closure $render): array
    {
        $changes = [];
        foreach ($columns as [$markdownColumn, $htmlColumn]) {
            $markdown = $model->getAttribute($markdownColumn);
            if (! is_string($markdown)) {
                continue;
            }

            $html = $render($model, $markdown);
            if ($html !== $model->getAttribute($htmlColumn)) {
                $changes[$htmlColumn] = $html;
            }
        }

        return $changes;
    }
}
