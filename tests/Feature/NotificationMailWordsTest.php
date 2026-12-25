<?php

use App\Enums\KnowiiNotificationKind;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use App\Support\NotificationMailContent;
use App\Support\NotificationMailItem;
use App\Support\NotificationMailWords;

/*
 * The words of the email about replies and mentions (#1393, design 5.6).
 */

function nmwItem(KnowiiNotificationKind $kind = KnowiiNotificationKind::PostComment, array $with = []): NotificationMailItem
{
    static $anna = null;
    static $community = null;
    $anna ??= (new User)->forceFill(['id' => 1, 'name' => 'Anna']);
    $community ??= (new Community)->forceFill(['id' => 1, 'name' => 'Knowledge Club']);

    return new NotificationMailItem(...[
        'notificationId' => 1,
        'kind' => $kind,
        'item' => (new Comment)->forceFill(['id' => 1, 'parent_id' => null, 'body_html' => '<p>I use one inbox</p>']),
        'author' => $anna,
        'community' => $community,
        'space' => (new Space)->forceFill(['id' => 1, 'name' => 'Open discussion']),
        'page' => null,
        'title' => 'Notes workflow',
        'quoted' => null,
        'isRestricted' => false,
        'thread' => 'post:1',
        ...$with,
    ]);
}

function nmwContent(NotificationMailItem ...$items): NotificationMailContent
{
    return new NotificationMailContent(array_values($items), [], []);
}

test('an email with one item says who did what, with the title when everybody reads the space (#1393)', function () {
    $subject = fn (NotificationMailItem $item): string => NotificationMailWords::subject(nmwContent($item));

    expect($subject(nmwItem()))->toBe('Anna replied to your post: Notes workflow')
        ->and($subject(nmwItem(KnowiiNotificationKind::CommentReply)))->toBe('Anna replied to your comment: Notes workflow')
        ->and($subject(nmwItem(KnowiiNotificationKind::EventComment)))->toBe('Anna commented on your event: Notes workflow')
        ->and($subject(nmwItem(KnowiiNotificationKind::Mention)))->toBe('Anna mentioned you in Open discussion: Notes workflow')
        ->and($subject(nmwItem(with: ['isRestricted' => true])))->toBe('Anna replied to your post in Open discussion')
        ->and($subject(nmwItem(KnowiiNotificationKind::Mention, ['isRestricted' => true])))->toBe('Anna mentioned you in Open discussion')
        // A title under an open report
        ->and($subject(nmwItem(with: ['title' => null])))->toBe('Anna replied to your post in Open discussion')
        ->and($subject(nmwItem(with: ['title' => "One\r\nBcc: x"])))->toBe('Anna replied to your post: One Bcc: x');
});

test('an email with several items gives their number and the community, and the sender names one author only (#1393)', function () {
    config(['app.name' => 'Knowii']);
    $ben = (new User)->forceFill(['id' => 2, 'name' => 'Ben']);
    $other = (new Community)->forceFill(['id' => 2, 'name' => 'Chess']);
    $words = fn (NotificationMailContent $content): array => [NotificationMailWords::subject($content), NotificationMailWords::sender($content)];
    $mention = nmwItem(KnowiiNotificationKind::Mention);

    expect($words(nmwContent(nmwItem())))->toBe(['Anna replied to your post: Notes workflow', 'Anna on Knowledge Club'])
        ->and($words(nmwContent(nmwItem(), nmwItem())))->toBe(['2 replies for you in Knowledge Club', 'Anna on Knowledge Club'])
        ->and($words(nmwContent(nmwItem(), $mention, nmwItem(with: ['author' => $ben]))))->toBe(['3 replies and mentions for you in Knowledge Club', 'Knowledge Club'])
        ->and($words(nmwContent($mention, $mention)))->toBe(['2 mentions for you in Knowledge Club', 'Anna on Knowledge Club'])
        ->and($words(nmwContent(nmwItem(), nmwItem(with: ['community' => $other]))))->toBe(['2 replies for you on Knowii', 'Knowii']);
});

test('the button names its target, and the reason says why (#1393)', function () {
    $words = fn (NotificationMailItem $item): array => [NotificationMailWords::button($item), NotificationMailWords::reason($item)];
    $mention = KnowiiNotificationKind::Mention;

    expect($words(nmwItem()))->toBe(['Open the reply from Anna', 'You got this because you wrote this post.'])
        ->and($words(nmwItem(KnowiiNotificationKind::CommentReply)))->toBe(['Open the reply from Anna', 'You got this because you wrote this comment.'])
        ->and($words(nmwItem(KnowiiNotificationKind::EventComment)))->toBe(['Open the comment from Anna', 'You got this because you host this event.'])
        ->and($words(nmwItem($mention)))->toBe(['Open the comment from Anna', 'You got this because Anna mentioned you.'])
        ->and($words(nmwItem($mention, ['item' => (new Comment)->forceFill(['id' => 1, 'parent_id' => 9])]))[0])->toBe('Open the reply from Anna')
        ->and($words(nmwItem($mention, ['item' => new Post]))[0])->toBe('Open the post from Anna')
        ->and($words(nmwItem($mention, ['item' => new ChatMessage]))[0])->toBe('Open the message from Anna');
});

test('a text without words says what it has, and the quote is the start of what the item answers (#1393)', function () {
    $of = fn (string $html): array => NotificationMailWords::text(nmwItem(with: ['item' => (new Comment)->forceFill(['id' => 1, 'body_html' => $html])]));
    $post = (new Post)->forceFill(['body_html' => '<p>'.str_repeat('harbour ', 60).'</p>']);

    expect($of('<p>I use one inbox</p>'))->toBe(['I use one inbox'])
        ->and($of('<p><img src="/a.png" alt="" /></p>'))->toBe(['Anna sent an image.'])
        ->and($of('<div class="video-embed not-prose"><p><a href="x">x</a></p></div>'))->toBe(['Anna sent a video.'])
        ->and(NotificationMailWords::quote(nmwItem()))->toBeNull()
        ->and(mb_strlen((string) NotificationMailWords::quote(nmwItem(with: ['quoted' => $post]))))->toBeGreaterThan(140)->toBeLessThanOrEqual(160);
});
