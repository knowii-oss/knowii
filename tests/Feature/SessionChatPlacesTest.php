<?php

use App\ApiRoutes;
use App\Contracts\Users\DeletesMemberContent;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiModerationCaseStatus;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\EventAnswer;
use App\Models\ModerationCase;
use App\Models\RoomSessionRemoval;
use App\Models\Upload;
use App\Models\User;
use App\Support\ItemAddress;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The other places that hold or show a message of a live session (#1935, ADR 0103): the two exports, "delete my content too",
 * a report with its case, and the largest files.
 */

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
    Storage::fake('public');
    roomsSetUp($this);
    $this->event->update(['title' => 'Prune the apple tree', 'location_visibility' => KnowiiEventLocationVisibility::Going]);
    foreach (['member', 'other'] as $reader) {
        EventAnswer::factory()->to($this->event)->of($this->c[$reader])->yes()->create();
    }
});

function sessionWords(string $author, string $body, ?ChatMessage $parent = null): ChatMessage
{
    $factory = ChatMessage::factory()->inSessionOf(test()->event);
    $message = ($parent === null ? $factory : $factory->replyTo($parent))->create(['author_id' => test()->c[$author]->id, 'body' => $body]);
    $parent?->update(['reply_count' => $parent->replies()->whereNull('deleted_at')->count(), 'last_reply_at' => $message->created_at]);

    return $message;
}

/**
 * The messages of the file `chat-messages.json` that this command writes, by their cuid, with the file `README.txt`
 *
 * @param  array<string, string>  $options
 * @return array{0: array<string, array<string, mixed>>, 1: string}
 */
function exportedMessages(string $command, array $options): array
{
    expect(Artisan::call($command, $options))->toBe(0);
    $zip = new ZipArchive;
    expect($zip->open(trim(Artisan::output())))->toBeTrue();
    $rows = json_decode((string) $zip->getFromName('chat-messages.json'), true)['chat_messages'];

    return [array_column($rows, null, 'cuid'), (string) $zip->getFromName('README.txt')];
}

function reportSessionWords(string $reader, ChatMessage $message): TestResponse
{
    Sanctum::actingAs(test()->c[$reader], ['reports:write']);

    return test()->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_REPORTS, [ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid]), ['item_kind' => 'chat_message', 'item_cuid' => $message->cuid, 'reason' => 'spam']);
}

test('the export of a person holds their own words of a session, with the event', function () {
    $question = sessionWords('other', 'When do I start?');
    $answer = sessionWords('member', 'In February', $question);
    // A direct message is in its own file
    $conversation = Conversation::query()->create(['community_id' => $this->c['community']->id]);
    ChatMessage::factory()->create(['space_id' => null, 'conversation_id' => $conversation->id, 'community_id' => $conversation->community_id, 'author_id' => $this->c['member']->id]);

    [$rows, $readme] = exportedMessages('users:export', ['email' => $this->c['member']->email]);

    expect(array_keys($rows))->toBe([$answer->cuid])
        ->and($rows[$answer->cuid])->toMatchArray(['body' => 'In February', 'parent' => $question->cuid, 'event' => ['cuid' => $this->event->cuid, 'title' => 'Prune the apple tree']])
        ->and(json_encode($rows))->toContain($this->space->cuid)->not->toContain('When do I start?')
        ->and($readme)->toContain('live sessions');
});

test('the export of a community holds the words of its sessions, with the space and the event', function () {
    $question = sessionWords('other', 'When do I start?');
    $answer = sessionWords('member', 'In February', $question);

    [$rows, $readme] = exportedMessages('communities:export', ['slug' => $this->c['community']->slug]);

    expect(array_keys($rows))->toBe([$question->cuid, $answer->cuid])
        ->and($rows[$answer->cuid])->toMatchArray(['body' => 'In February', 'space' => $this->space->cuid, 'event' => $this->event->cuid, 'parent' => $question->cuid])
        ->and($readme)->toContain('live sessions');
});

test('"delete my content too" takes the words of a session, and leaves an empty marker over the replies of others', function () {
    $answered = sessionWords('member', 'My question');
    $reply = sessionWords('other', 'An answer', $answered);
    $alone = sessionWords('member', 'My own thread');
    sessionWords('member', 'My own reply', $alone);
    $question = sessionWords('other', 'A question');
    sessionWords('member', 'My answer', $question);

    app(DeletesMemberContent::class)->delete($this->c['member']);

    expect(ChatMessage::query()->orderBy('id')->pluck('body', 'id')->all())->toBe([$answered->id => '', $reply->id => 'An answer', $question->id => 'A question'])
        ->and($answered->fresh()->only(['author_id', 'event_id']))->toBe(['author_id' => null, 'event_id' => $this->event->id])
        ->and($answered->fresh()->deleted_at)->not->toBeNull()
        ->and($question->fresh()->reply_count)->toBe(0);
});

test('the words of a session go with the event, and stay without an author after the delete of the account', function () {
    $mine = sessionWords('member', 'My question');

    $this->c['member']->delete();
    expect($mine->fresh()->only(['author_id', 'body']))->toBe(['author_id' => null, 'body' => 'My question']);

    Event::query()->whereKey($this->event->id)->delete();
    expect(ChatMessage::query()->count())->toBe(0);
});

test('a person of the session reports a message, and a person without a Yes learns nothing of the open session', function () {
    roomOpen();
    $message = sessionWords('other', 'Buy my pills');

    $hidden = reportSessionWords('moderator', $message)->assertNotFound();
    $missing = reportSessionWords('moderator', ChatMessage::factory()->inSessionOf($this->event)->make(['cuid' => 'nothing-has-this-cuid']))->assertNotFound();
    expect($hidden->json())->toBe($missing->json())->and(ModerationCase::query()->count())->toBe(0);

    reportSessionWords('member', $message)->assertCreated();
    expect(ModerationCase::query()->sole()->content_copy)->toContain('Buy my pills');
});

test('the team decides a case of an open session, also the moderator who did not say Yes', function () {
    roomOpen();
    $message = sessionWords('other', 'Buy my pills');
    reportSessionWords('member', $message)->assertCreated();
    $case = ModerationCase::query()->sole();
    $parameters = [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_MODERATION_CASE => $case->cuid];

    Sanctum::actingAs($this->c['moderator'], ['moderation:read', 'moderation:write']);
    $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MODERATION_CASE, $parameters))->assertOk()->assertSee('Buy my pills');
    $this->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MODERATION_CASE_DECISION, $parameters), ['content_action' => 'removed', 'ground' => 'policy_spam'])->assertOk();

    expect($case->fresh()->status)->toBe(KnowiiModerationCaseStatus::Decided)
        ->and($message->fresh()->body)->toBe('')
        ->and($message->fresh()->deleted_at)->not->toBeNull();
});

test('the largest files name the event of an image of a session, for a reader who can read the message', function (?string $removed, bool $shown) {
    $message = sessionWords('other', 'A picture');
    $image = Upload::query()->create([
        'community_id' => $this->c['community']->id, 'user_id' => $this->c['other']->id, 'disk' => 'public', 'path' => 'uploads/tree.webp', 'mime_type' => 'image/webp',
        'width' => 10, 'height' => 10, 'size_bytes' => 1, 'stored_bytes' => 9000, 'alt' => 'A tree', 'sizes' => [],
    ]);
    $image->usages()->create(['chat_message_id' => $message->id]);
    $session = roomOpen();
    $message->forceFill(['created_at' => now()->addSecond()])->save();
    if ($removed !== null) {
        RoomSessionRemoval::query()->create(['community_id' => $this->c['community']->id, 'room_session_id' => $session->id, 'user_id' => $this->c[$removed]->id]);
    }

    app('auth')->forgetGuards();
    $file = $this->actingAs(User::query()->findOrFail($this->c['admin']->id), 'web')
        ->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_STORAGE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]))->assertOk()->json('data.largest_files.0');

    $url = ItemAddress::forMail($message, $this->c['community'], $this->space, $this->event);
    expect($file['is_private'])->toBe(! $shown)
        ->and($file['place'] === null ? null : [$file['place']['kind'], $file['place']['title'], $file['place']['url']])->toBe($shown ? ['chat_message', 'Prune the apple tree', $url] : null);
})->with([
    'an admin who can join' => [null, true],
    'an admin whom the team removed from the session' => ['admin', false],
]);
