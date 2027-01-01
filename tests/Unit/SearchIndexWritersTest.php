<?php

use App\Enums\KnowiiSearchKind;

/*
 * Each write of the title or of the HTML of a post, a page or a comment writes its words too (#123, ADR 0099). This test reads the code. It
 * finds a new file that names one of these three, one of the columns below, and a write. It cannot know whether the call comes after the
 * write and in the same transaction: SearchIndexTest runs each writer and searches the words.
 */

/**
 * The files that write the words, with the number of their calls of the index, and of the places that name a title or an HTML. One more
 * place needs its call: then these numbers change, and the new way is one more case of SearchIndexTest
 */
const SEARCH_WRITERS = [
    'app/Actions/Comments/CreateComment.php' => ['put', 1, 2],
    'app/Actions/Comments/UpdateComment.php' => ['put', 1, 1],
    'app/Actions/Content/LeaveMarkers.php' => ['forget', 2, 3],
    'app/Actions/Content/RenderContentAgain.php' => ['put', 1, 6],
    'app/Actions/Files/ChangeFileAddresses.php' => ['outdate', 1, 6],
    'app/Actions/Pages/CreatePage.php' => ['put', 1, 5],
    'app/Actions/Pages/UpdatePage.php' => ['put', 1, 6],
    'app/Actions/Posts/CreatePost.php' => ['put', 1, 6],
    'app/Actions/Posts/UpdatePost.php' => ['put', 1, 5],
];

/**
 * The files that look like a writer, with the reason why they are none
 */
const SEARCH_NO_WRITERS = [
    'app/Actions/CourseMaterials/CreateCourseMaterial.php' => 'the materials of a lesson',
    'app/Actions/Notifications/BuildCatchUp.php' => 'reads only',
    'app/Actions/Notifications/FollowThreads.php' => 'who follows a thread',
    'app/Actions/Notifications/LevelTwoWriter.php' => 'the lines of the notifications',
    'app/Actions/Notifications/Notify.php' => 'the lines of the notifications',
    'app/Actions/Programs/CreateProgramFromCourse.php' => 'the stages of a program',
    'app/Actions/Programs/FollowProgram.php' => 'the progress in a program',
    'app/Actions/Programs/SaveProgramPath.php' => 'the stages and the steps of a program',
    'app/Actions/Quizzes/AttemptQuiz.php' => 'the results of a quiz',
    'app/Actions/Quizzes/SaveQuiz.php' => 'the quiz of a lesson',
    'app/Actions/Reactions/ToggleReaction.php' => 'the reactions',
    'app/Actions/Reports/TeamRemovals.php' => 'the moderation cases',
    'app/Actions/Search/SearchTexts.php' => 'reads only',
    'app/Actions/Users/DeleteMemberContent.php' => 'its markers come from LeaveMarkers, and it marks the chat messages only',
    'app/Actions/Users/ExportUser.php' => 'reads only',
    'app/Http/Controllers/API/QuizApiController.php' => 'calls the action',
    'app/Mail/NeedsYou.php' => 'reads only',
    'app/Support/LessonCommentAccess.php' => 'reads only',
    'app/Support/NotificationAccess.php' => 'the lines of the notifications',
    'app/Support/PreviewAccess.php' => 'reads only',
    'app/Support/ProgramTargets.php' => 'reads only',
];

/**
 * The code of each file of the application without its comments
 *
 * @return array<string, string> By the path from the root
 */
function searchWriterCode(): array
{
    static $code = null;
    if ($code !== null) {
        return $code;
    }
    $code = [];
    foreach (applicationPhpFiles(dirname(__DIR__, 2).'/app') as $path) {
        $text = implode('', array_map(
            static fn (PhpToken $token): string => in_array($token->id, [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token->text,
            PhpToken::tokenize((string) file_get_contents($path)),
        ));
        $code['app/'.substr($path, (int) strpos($path, '/app/') + 5)] = (string) preg_replace('/\s+/', ' ', $text);
    }
    ksort($code);

    return $code;
}

/**
 * Whether a code can write the words of a post, a page or a comment
 */
function searchWrites(string $code): bool
{
    $tables = implode('|', array_map(static fn (KnowiiSearchKind $kind): string => $kind->table(), KnowiiSearchKind::cases()));
    // The model, its table (also with a schema or a short name), a relation that gives these items, or a property that holds one of them
    $namesOne = "/App\\\\Models\\\\(Post|Page|Comment)\\b|App\\\\Models\\\\\\{|\\bHoldsComments\\b|->({$tables}|replies)\\(\\)|->(post|page|comment)\\b(?!\\()"
        ."|['\"](\\w+\\.)?({$tables})( as \\w+)?['\"]|\\b(update|into|from)( only)? [\"`]?(\\w+\\.)?[\"`]?({$tables})\\b/i";
    // The texts, what makes a marker or a section, and the place
    $column = '/\bbody_html\b|[\'"](title|deleted_at|kind|space_id|community_id)[\'"]\s*(=>|\]\s*=(?!=))|->(title|deleted_at|kind|space_id|community_id)\s*=(?![=>])|\bset [^;]*\b(title|deleted_at|kind|space_id) =/i';
    $write = '/(->|::)(create\w*|forceCreate\w*|make|insert\w*|upsert|update\w*|firstOrCreate|save\w*|push\w*|fill\w*|forceFill|setAttribute|setRawAttributes|statement|unprepared|affectingStatement)\(|\b(update|insert into|merge into) [a-z{"`]/i';

    return preg_match($namesOne, $code) === 1 && preg_match($column, $code) === 1 && preg_match($write, $code) === 1;
}

test('only these files write the words of a post, a page or a comment (#123)', function () {
    $files = array_keys(array_filter(searchWriterCode(), searchWrites(...)));
    // The index itself, and the models and the answers that name the columns
    $files = array_values(array_filter($files, static fn (string $file): bool => ! preg_match('#^app/(Models|Http/Resources)/|^app/Support/Search/SearchIndex\.php$#', $file)));

    $known = [...array_keys(SEARCH_WRITERS), ...array_keys(SEARCH_NO_WRITERS)];
    sort($known);
    expect(array_values(array_diff($files, $known)))->toBe([], 'A new writer calls SearchIndex in the transaction of its write. A file that writes no word goes in the second list, with its reason')
        ->and(array_values(array_diff($known, $files)))->toBe([]);
});

test('each of them calls the index (#123)', function () {
    $found = [];
    foreach (array_keys(SEARCH_WRITERS) as $file) {
        $code = searchWriterCode()[$file];
        preg_match_all('/\bSearchIndex::(\w+)\(/', $code, $calls);
        $found[$file] = [implode(' ', array_unique($calls[1])), count($calls[1]), (int) preg_match_all('/\bbody_html\b|[\'"]title[\'"]/', $code)];
    }

    expect($found)->toBe(SEARCH_WRITERS);
});

test('an event, a resource and a space stay where they were made (#123)', function () {
    // An entry of a comment names the space of what the comment is about. Code that moves one of these writes the entries of its comments again
    $files = array_keys(array_filter(
        searchWriterCode(),
        static fn (string $code, string $file): bool => preg_match('#^app/Actions/(Events|Resources|Spaces)/#', $file) === 1
            && preg_match('/[\'"](space_id|community_id)[\'"]\s*(=>|\]\s*=(?!=))|->(space_id|community_id)\s*=(?![=>])/', $code) === 1,
        ARRAY_FILTER_USE_BOTH,
    ));

    expect($files)->toBe([
        // The answers to an event
        'app/Actions/Events/AnswerEvent.php',
        'app/Actions/Events/AskAboutReplay.php', // A person who did not agree to be in a replay
        'app/Actions/Events/CreateEvent.php',
        'app/Actions/Events/DuplicateEvent.php',
        // The replay of an event, and a newer one
        'app/Actions/Events/MakeNextReplay.php',
        'app/Actions/Events/SaveReplay.php',
        'app/Actions/Resources/CreateCommunityResource.php',
        'app/Actions/Spaces/CreateSpace.php',
        // A new lock screen
        'app/Actions/Spaces/UpdateSpaceLockScreen.php',
    ]);
});

test('the index has one writer (#123)', function () {
    $files = array_filter(searchWriterCode(), static fn (string $code): bool => preg_match('/\bsearch_entries\b/', $code) === 1);
    // The lists of a search and the numbers of the texts read it
    $readers = ['app/Support/Search/SearchLists.php', 'app/Support/Search/SearchSizes.php'];

    expect(array_values(array_diff(array_keys($files), $readers)))->toBe(['app/Actions/Files/ChangeFileAddresses.php', 'app/Actions/Search/BuildSearch.php', 'app/Support/Search/SearchIndex.php']);
    foreach ($readers as $reader) {
        expect($files[$reader])->not->toMatch('/\b(insert|update|delete|merge|truncate)\b/i');
    }
});

test('the test finds a writer, in each of these ways to write (#123)', function (string $code) {
    expect(searchWrites($code))->toBeTrue();
})->with([
    'a model' => ["use App\\Models\\Post; Post::create(['title' => 'a']);"],
    'a property' => ['use App\\Models\\Page; $page->title = "a"; $page->save();'],
    'a list of models' => ['use App\\Models\\{Post, User}; $post->forceFill(["title" => "a"])->save();'],
    'a table' => ["DB::table('comments')->where('id', 1)->update(['body_html' => '']);"],
    'a relation' => ['use App\\Models\\Space; $space->posts()->create(["title" => "a"]);'],
    'a property that holds one' => ['use App\\Models\\Mention; $mention->post->update(["title" => "a"]);'],
    'what holds comments' => ['use App\\Contracts\\Comments\\HoldsComments; $item->forceFill(["title" => "a"])->save();'],
    'a table with a short name' => ["DB::table('posts as p')->update(['title' => 'a']);"],
    'a statement with only' => ['DB::update("update only public.posts set title = ?", ["a"]);'],
    'a marker' => ["DB::table('posts')->update(['deleted_at' => now()]);"],
    'a statement' => ['DB::statement("update posts set title = \'a\'");'],
    'a statement with names in quotes' => ['DB::statement(\'UPDATE "pages" SET "title" = 1, title = 2\');'],
]);
