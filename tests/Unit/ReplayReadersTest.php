<?php

/*
 * One place says whether the members of an event have a replay (#1936, ADR 0096, rule 21 of the rooms design): Event, with
 * hasPublishedReplay(), publishedReplay(), withPublishedReplay(), publishedReplaySql() and replayState(). Everything else asks
 * one of them, and only the classes of this file see the row itself.
 */

/**
 * The ways to the row that do not pass through the event
 */
const REPLAY_WAYS = [
    // The model, by its import, alone or in a group, or by its name beside it
    '/\bModels\\\\Replay\b/',
    '/\bModels\\\\\{[^}]*\bReplay\b/',
    '/(?<!::)\bReplay::/',
    // The relation, and the table in a query of text
    '/->replay\b/',
    '/\breplays\b/i',
    // The newer film, for the team alone (#1941)
    '/\bnextReplay\b/',
    // Who is in the film (#1941)
    '/\bReplayPerson\b/',
    '/\breplay_people\b/',
    // The relation by its name in a text: $event['replay'], $event->getAttribute('replay'), data_get($event, 'replay.url')
    '/(?<=[\w)\]])\[[\'"]replay[\'"]\]/',
    '/\b(getAttribute|getAttributeValue|getRelation|getRelationValue|relationLoaded|data_get|pluck|value|only)\([^;]*?[\'"](\w+\.)*replay(\.\w+)*[\'"]/',
    // The column of before
    '/replay_url/',
];

/**
 * Whether the code of a file, without its comments, holds one of these expressions
 *
 * @param  list<string>  $expressions
 */
function replayFileHolds(string $path, array $expressions): bool
{
    $code = php_strip_whitespace($path);

    return array_any($expressions, static fn (string $expression): bool => preg_match($expression, $code) === 1);
}

/**
 * The files of app/ and routes/ that hold one of these expressions
 *
 * @param  list<string>  $expressions
 * @return list<string>
 */
function replayFilesThatHold(array $expressions): array
{
    $root = dirname(__DIR__, 2);
    $files = [];
    foreach (['app', 'routes'] as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && replayFileHolds($file->getPathname(), $expressions)) {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
    }
    sort($files);

    return $files;
}

test('only these classes see the row of a replay', function () {
    expect(replayFilesThatHold(REPLAY_WAYS))->toBe([
        // The export of a community holds the row as it is, published or not: it is for the owner
        'app/Actions/Communities/ExportCommunity.php',
        // What a person says about the replays that show them, before their account goes (#1941): the word is the one of the table
        'app/Actions/DeleteUser.php',
        // The writers
        'app/Actions/Events/AskAboutReplay.php',
        'app/Actions/Events/MakeNextReplay.php',
        'app/Actions/Events/RemoveReplay.php',
        'app/Actions/Events/ReplayChange.php',
        'app/Actions/Events/SaveReplay.php',
        // Whoever is in the film can go out of it (#1941)
        'app/Actions/Events/TakePeopleOut.php',
        // An event that is over and has a replay, published or not, does not move to a later time
        'app/Actions/Events/UpdateEvent.php',
        // The film of a recording becomes the replay (#1939)
        'app/Actions/Films/FinishFilms.php',
        // The files of a community and their sizes: the row of a film has its path and what it takes
        'app/Actions/Uploads/CompareStorage.php',
        // Which replays the person published
        'app/Actions/Users/ExportUser.php',
        // The words of the option that puts the films in the export
        'app/Console/Commands/ExportCommunityCommand.php',
        // The name of the command, and whether the person is in the film, for the operator (#1941)
        'app/Console/Commands/TakeOutCommand.php',
        // The name of the kind of these files
        'app/Enums/KnowiiStorageKind.php',
        // The film for the people who run the event, before it is published
        'app/Http/Controllers/API/EventReplayApiController.php',
        // The same answer about the replays of an account, from the API, the page and the provider
        'app/Http/Controllers/API/UserApiController.php',
        // The word in the text about "I did not agree" (#1941)
        'app/Http/Controllers/API/UserRecordingApiController.php',
        'app/Http/Controllers/Inertia/DeleteAccountController.php',
        'app/Http/Controllers/Inertia/OpenIdConnectController.php',
        // What the people who run the event get beside the answer for the members
        'app/Http/Resources/EventReplayResource.php',
        // What a person reads about the recordings that they said yes to (#1941), with OwnRecordings
        'app/Http/Resources/UserRecordingResource.php',
        // The same day, in an email
        'app/Mail/ReplayNotice.php',
        // The one place
        'app/Models/Event.php',
        // Who is in a film (#1941)
        'app/Models/Replay.php',
        'app/Models/ReplayPerson.php',
        // The question about the replays before an account goes
        'app/Providers/JetstreamServiceProvider.php',
        'app/Support/AccountDeletion.php',
        // The films that go with their replay, their event, their space or their community
        'app/Support/ContentFiles.php',
        // Whether the instance stores a film: the legal texts then say so
        'app/Support/FeatureParts.php',
        // The name of the place of the films (#1943). It reads no row
        'app/Support/Files/FilePlaces.php',
        // It counts the films of each place (#1943)
        'app/Support/Files/PlacesInUse.php',
        // Which row names a file, before a delete takes it (#1943)
        'app/Support/Files/StoredFiles.php',
        // The film of a recording, while it waits and while it is made (#1939)
        'app/Support/Films/FilmMaking.php',
        // The message about a film says whether it is there (#1940): for the people who run the event
        'app/Support/Films/FilmMessages.php',
        // What a film is made from (#1939)
        'app/Support/Films/FilmOrder.php',
        // The disk of the films, their sizes and their place
        'app/Support/Films/FilmResponse.php',
        'app/Support/Films/FilmWork.php',
        // The films that somebody went out of, and their last day (#1941)
        'app/Support/Films/FilmsThatGo.php',
        'app/Support/Films/MediaDisk.php',
        // Whoever did not agree to be in a replay (#1941)
        'app/Support/Films/ReplayRequests.php',
        'app/Support/LargestFiles.php',
        // A replay that was removed is removed again after a restore (#1941)
        'app/Support/Removals/ApplyRemovals.php',
        'app/Support/Removals/RemovalLine.php',
        // When the files that a film is made from go (#1939)
        'app/Support/Rooms/OwnRecordings.php',
        'app/Support/Rooms/RecordingParts.php',
        'app/Support/StorageMessages.php',
        'app/Support/StorageUse.php',
    ]);
});

test('a class that loads the replay with its events is a list of events, a path of a program, a report, an export or a message', function () {
    // The name of the relation in a load. "Replay only", an answer of a member, is the same word
    expect(replayFilesThatHold(["/\\b(with|without|load|loadMissing|has|whereHas|whereDoesntHave|whereRelation|withExists|withCount|withWhereHas|loadCount|loadExists)\\([^();]*'(\\w+\\.)*replay(:[\\w,]+)?'/", "/RELATIONS = \\[[^\\]]*'(\\w+\\.)*replay(:[\\w,]+)?'/"]))->toBe([
        'app/Actions/Communities/ExportCommunity.php',
        'app/Actions/Users/ExportUser.php',
        // The message about a film (#1940)
        'app/Support/Films/FilmMessages.php',
        // Whoever did not agree to be in the replay of an event (#1941)
        'app/Support/Films/FilmsThatGo.php',
        'app/Support/Films/ReplayRequests.php',
        'app/Support/MyEvents.php',
        'app/Support/ProgramPaths.php',
        'app/Support/ProgramTargets.php',
        'app/Support/ReportableItems.php',
        // The recordings of a person, each with its event (#1941)
        'app/Support/Rooms/OwnRecordings.php',
        'app/Support/UpcomingEvents.php',
    ]);
});

test('a new reader that goes around the event is found', function (string $code, bool $isFound) {
    $file = tempnam(sys_get_temp_dir(), 'replay');
    file_put_contents($file, '<?php '.$code);
    $holds = replayFileHolds($file, REPLAY_WAYS);
    unlink($file);

    expect($holds)->toBe($isFound);
})->with([
    'the relation' => ['return $event->replay !== null;', true],
    'the relation, when there is an event' => ['return $event?->replay?->url;', true],
    'the model' => ['use App\Models\Replay; return Replay::query()->exists();', true],
    'the model in a group of imports' => ['use App\Models\{Event, Replay}; return new Replay;', true],
    'the relation as a key' => ['return $event["replay"];', true],
    'the relation by its name' => ['return $event->getAttribute("replay");', true],
    'a path through the event' => ['return data_get($step, "event.replay.url");', true],
    'the table' => ["return DB::table('replays')->count();", true],
    'a query of text' => ["return DB::select('SELECT 1 FROM replays');", true],
    'who is in the film' => ['use App\Models\ReplayPerson; return ReplayPerson::query()->count();', true],
    'the table of the people' => ["return DB::table('replay_people')->count();", true],
    'the event' => ['/* The replays of $event->replay */ return $event->hasPublishedReplay() && $answer === KnowiiEventAnswer::Replay;', false],
]);
