<?php

use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Support\ItemAddress;

/*
 * The addresses of the items (#1393, #1484). WARNING: the table of cases is the one of notification-link.spec.ts.
 */

test('the address of an item in an email is the one of the application, and its query names the item too (#1393)', function () {
    $community = (new Community)->forceFill(['slug' => 'knowii']);
    $space = (new Space)->forceFill(['slug' => 'open']);
    /** @var array<string, array{target: array<string, string>, page: array{route: string, slug: ?string}, app: string, mail: string}> $cases */
    $cases = json_decode((string) file_get_contents(base_path('tests/Fixtures/item-addresses.json')), true, flags: JSON_THROW_ON_ERROR);
    expect(count($cases))->toBeGreaterThan(5);

    foreach ($cases as $name => $case) {
        $target = $case['target'];
        $page = match ($case['page']['route']) {
            'posts.show' => (new Post)->forceFill(['slug' => $case['page']['slug']]),
            'resources.show' => (new CommunityResource)->forceFill(['slug' => $case['page']['slug']]),
            'events.show' => (new Event)->forceFill(['slug' => $case['page']['slug']]),
            'pages.show' => (new Page)->forceFill(['slug' => $case['page']['slug']]),
            default => null,
        };
        $item = match (true) {
            isset($target['chat_message_cuid']) => (new ChatMessage)->forceFill(['cuid' => $target['chat_message_cuid']])
                ->setRelation('parent', isset($target['thread_cuid']) ? (new ChatMessage)->forceFill(['cuid' => $target['thread_cuid']]) : null),
            isset($target['comment_cuid']) => (new Comment)->forceFill(['cuid' => $target['comment_cuid']]),
            default => $page,
        };
        $slug = match ($case['page']['route']) {
            'posts.show' => ['postSlug' => $case['page']['slug']],
            'resources.show' => ['resourceSlug' => $case['page']['slug']],
            'events.show' => ['eventSlug' => $case['page']['slug']],
            'pages.show' => ['pageSlug' => $case['page']['slug']],
            default => [],
        };

        expect(ItemAddress::forMail($item, $community, $space, $page))
            ->toBe(route($case['page']['route'], ['communitySlug' => 'knowii', 'spaceSlug' => 'open', ...$slug]).$case['mail'], $name);
    }
});

test('the address of a direct message in an email is its conversation, and names the message in the query and after the "#" (#1393)', function () {
    $address = ItemAddress::ofDirectMessage(
        (new ChatMessage)->forceFill(['cuid' => 'm1']),
        (new Community)->forceFill(['slug' => 'knowii']),
        (new Conversation)->forceFill(['cuid' => 'd1']),
    );

    expect($address)->toBe(url('/community/knowii/messages/d1').'?message=m1#message-m1');
});
