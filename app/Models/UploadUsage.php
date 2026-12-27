<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An item that uses an upload (#1201). Exactly one of post_id, comment_id, page_id (#1179), chat_message_id (#1185),
 * event_id (#1513) and space_lock_screen_id (#1421) is set (ADR 0014).
 *
 * @property-read int $id
 * @property int $upload_id
 * @property ?int $post_id
 * @property ?int $comment_id
 * @property ?int $page_id
 * @property ?int $chat_message_id
 * @property ?int $event_id
 * @property ?int $space_lock_screen_id
 * @property-read Upload $upload
 * @property-read ?Post $post
 * @property-read ?Comment $comment
 * @property-read ?Page $page
 * @property-read ?ChatMessage $chatMessage
 * @property-read ?Event $event
 * @property-read ?SpaceLockScreen $spaceLockScreen
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UploadUsage newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UploadUsage newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UploadUsage query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UploadUsage whereChatMessageId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UploadUsage whereCommentId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UploadUsage whereEventId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UploadUsage whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UploadUsage wherePageId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UploadUsage wherePostId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UploadUsage whereSpaceLockScreenId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UploadUsage whereUploadId($value)
 *
 * @mixin \Eloquent
 */
class UploadUsage extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['upload_id', 'post_id', 'comment_id', 'page_id', 'chat_message_id', 'event_id', 'space_lock_screen_id'];

    /**
     * @return BelongsTo<Upload, covariant $this>
     */
    final public function upload(): BelongsTo
    {
        return $this->belongsTo(Upload::class);
    }

    /**
     * @return BelongsTo<Post, covariant $this>
     */
    final public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    /**
     * @return BelongsTo<Comment, covariant $this>
     */
    final public function comment(): BelongsTo
    {
        return $this->belongsTo(Comment::class);
    }

    /**
     * @return BelongsTo<Page, covariant $this>
     */
    final public function page(): BelongsTo
    {
        return $this->belongsTo(Page::class);
    }

    /**
     * @return BelongsTo<ChatMessage, covariant $this>
     */
    final public function chatMessage(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class);
    }

    /**
     * @return BelongsTo<Event, covariant $this>
     */
    final public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<SpaceLockScreen, covariant $this>
     */
    final public function spaceLockScreen(): BelongsTo
    {
        return $this->belongsTo(SpaceLockScreen::class);
    }
}
