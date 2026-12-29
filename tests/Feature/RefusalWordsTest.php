<?php

use App\Enums\KnowiiApiResponseCategory;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Exceptions\TechnicalException;
use App\Traits\ApiResponses;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/*
 * The category of an error answer says for whom its words are (ADR 0011). `business`: the application wrote them for the person, and
 * a screen shows them. Another category: a standard text, for a program, and a screen has its own words (`refusalWords()` of the API
 * client). A test here holds each status; the specs of the client hold the other half (`refusals.spec.ts`).
 */

const REFUSAL_WORDS_OWN = 'Finish the first part, then open this one.';

/**
 * The answers of the application, without a controller
 */
function refusalWordsAnswers(): object
{
    return new class
    {
        use ApiResponses;
    };
}

/**
 * The answer of the API when an address throws, or gives, this
 *
 * @param  Closure(): (Throwable|JsonResponse)  $outcome
 */
function refusalWordsAnswerTo(Closure $outcome): TestResponse
{
    Route::get('/api/v1/refusal-words-test', static function () use ($outcome): JsonResponse {
        $result = $outcome();

        return $result instanceof Throwable ? throw $result : $result;
    });

    return test()->getJson('/api/v1/refusal-words-test');
}

/**
 * The texts of a source that break the rules of "Words on the screen" (documentation/conventions/rules.md). The comments are no texts
 *
 * @return list<string>
 */
function refusalWordsNotOurs(string $source): array
{
    $texts = array_filter(token_get_all($source), static fn (array|string $token): bool => is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true));

    return array_values(preg_grep('/\\b[Pp]lease\\b|\\b[Tt]ry again later\\b/', array_column($texts, 1)) ?: []);
}

test('a standard text never comes as words for the person', function (int $status, Closure $outcome) {
    $answer = refusalWordsAnswerTo($outcome)->assertStatus($status);

    expect($answer->json('category'))->toBeIn([KnowiiApiResponseCategory::Security->value, KnowiiApiResponseCategory::Technical->value]);
})->with([
    '400 without a field' => [400, fn () => abort(400)],
    '401 without a session' => [401, fn () => new AuthenticationException],
    '401 of a stop' => [401, fn () => abort(401)],
    '403 of a policy' => [403, fn () => new AuthorizationException],
    '403 of a policy without a text' => [403, fn () => new AuthorizationException('')],
    '403 of a refused address' => [403, fn () => new AccessDeniedHttpException],
    '403 of a token without the ability' => [403, fn () => new MissingAbilityException(['posts:read'])],
    '403 of a stop, with a text of the code' => [403, fn () => abort(403, 'a text of the code')],
    '404 of an address' => [404, fn () => abort(404)],
    '404 that the code gives' => [404, fn () => refusalWordsAnswers()::notFoundIssue()],
    '405' => [405, fn () => abort(405)],
    '413' => [413, fn () => abort(413)],
    '415' => [415, fn () => refusalWordsAnswers()::unsupportedMediaTypeIssue()],
    '419' => [419, fn () => new TokenMismatchException('CSRF token mismatch.')],
    '429 of a limit' => [429, fn () => new ThrottleRequestsException('Too Many Attempts.')],
    '500 of the code' => [500, fn () => new RuntimeException('a text of the code')],
    // The words of a technical failure say what the application tried: a screen says it in its own words
    '500 with the words of the action' => [500, fn () => new TechnicalException('The file is not stored')],
    '503' => [503, fn () => abort(503)],
]);

test('words that the application wrote for the person always say so', function (int $status, Closure $outcome) {
    refusalWordsAnswerTo($outcome)->assertStatus($status)
        ->assertJsonPath('category', KnowiiApiResponseCategory::Business->value)
        ->assertJsonPath('message', REFUSAL_WORDS_OWN);
})->with([
    '400 of a field' => [400, fn () => ValidationException::withMessages(['name' => REFUSAL_WORDS_OWN])],
    '401 of a session that ended' => [401, fn () => new AuthenticationException(REFUSAL_WORDS_OWN)],
    '403 of a rule' => [403, fn () => new AuthorizationException(REFUSAL_WORDS_OWN)],
    '403 with more than words' => [403, fn () => refusalWordsAnswers()::authorizationIssue(REFUSAL_WORDS_OWN, ['key' => 'plan_required'])],
    '404 of a thing that is over' => [404, fn () => refusalWordsAnswers()::notFoundIssue(REFUSAL_WORDS_OWN)],
    '409' => [409, fn () => new ConflictException(REFUSAL_WORDS_OWN)],
    '422' => [422, fn () => new BusinessException(REFUSAL_WORDS_OWN)],
    '429 of a limit with its own words' => [429, fn () => refusalWordsAnswers()::httpIssue(Response::HTTP_TOO_MANY_REQUESTS, [], REFUSAL_WORDS_OWN)],
    '503 of a part that does not answer' => [503, fn () => refusalWordsAnswers()::httpIssue(Response::HTTP_SERVICE_UNAVAILABLE, [], REFUSAL_WORDS_OWN)],
]);

test('the category changes neither the type nor the status of a refusal with words', function () {
    refusalWordsAnswerTo(fn () => new AuthorizationException(REFUSAL_WORDS_OWN))->assertForbidden()->assertJsonPath('type', 'authorizationIssue');
});

test('no text of the application asks with "Please", and none says to try again later without a time', function (string $source, int $found) {
    expect(refusalWordsNotOurs($source))->toHaveCount($found);
})->with([
    'the sources' => [fn () => implode("\n", array_map(static fn (SplFileInfo $file): string => File::get($file->getPathname()), File::allFiles(app_path()))), 0],
    'a text that asks' => ["<?php \$text = 'We could not save it. Please try again.';", 1],
    'a text with a value in it' => ['<?php $text = "The bot check of $name failed. Try again later.";', 1],
    'a comment' => ['<?php // Please try again later', 0],
]);
