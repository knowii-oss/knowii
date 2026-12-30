<?php

use App\ApiRoutes;
use App\Models\CourseMaterial;
use App\Models\Page;
use App\Models\User;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Visus\Cuid2\Cuid2;

/*
 * A member without access reads the free lessons and nothing else of the space (#1881, ADR 0086, design 12, rule 2). The routes
 * come from the router: a new route with a space or a page in its address is in the walk.
 */

beforeEach(function () {
    // The routes of the live rooms and of their recordings are there too (#1931, #1939)
    recorderConfigured(roomsConfigured());
    freePreviewSetUp($this);
});

/**
 * Every route with a space, or a thing of one, in its address, with each method
 *
 * @return list<array{0: string, 1: RouteDefinition}>
 */
function previewRoutes(): array
{
    $pairs = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (preg_match('/\{('.implode('|', [ApiRoutes::PARAM_SPACE, ApiRoutes::PARAM_LOCKED_SPACE, 'spaceSlug', ApiRoutes::PARAM_PAGE, ApiRoutes::PARAM_PREVIEW_PAGE, ApiRoutes::PARAM_MATERIAL]).')\}/', $route->uri()) !== 1) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $pairs[] = [$method, $route];
        }
    }

    return $pairs;
}

/**
 * What an answer tells: its status, its body without the address of the request, and where it leads
 *
 * @return array{status: int, body: mixed, location: string|null}
 */
function previewAnswerOf(?User $user, string $method, string $url): array
{
    cache()->store()->flush();
    $answer = previewAsk($user, $method, $url);
    $body = json_decode((string) $answer->getContent(), true);
    if (is_array($body)) {
        unset($body['url'], $body['props']['ziggy']['location'], $body['props']['freePreviews']);
    }

    return ['status' => $answer->getStatusCode(), 'body' => $body ?? $answer->getContent(), 'location' => $answer->headers->get('Location')];
}

test('each route of the space of a free lesson answers a member as it does without the mark', function (string $which) {
    $page = $which === 'the free lesson' ? $this->lesson : $this->closed;
    $file = $which === 'the free lesson' ? $this->file : $this->otherFiles['another lesson'];
    $values = [
        ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, 'communitySlug' => $this->community->slug,
        ApiRoutes::PARAM_SPACE => $this->course->cuid, ApiRoutes::PARAM_LOCKED_SPACE => $this->course->cuid, 'spaceSlug' => $this->course->slug,
        ApiRoutes::PARAM_PAGE => $page->cuid, ApiRoutes::PARAM_PREVIEW_PAGE => $page->cuid, 'pageSlug' => $page->slug, ApiRoutes::PARAM_MATERIAL => $file->cuid,
    ];
    $other = (new Cuid2)->toString();
    $urls = [];
    foreach (previewRoutes() as [$method, $route]) {
        $urls[$method.' '.$route->uri()] = [$method, '/'.preg_replace_callback('/\{(\w+)\??\}/', static fn (array $m): string => $values[$m[1]] ?? $other, $route->uri())];
    }
    $walk = fn (): array => array_map(fn (array $ask): array => previewAnswerOf($this->c['member'], ...$ask), $urls);

    $with = $walk();
    Page::query()->toBase()->update(['free_preview' => false]);
    $without = $walk();

    $different = array_keys(array_filter($with, static fn (array $answer, string $route): bool => $answer !== $without[$route], ARRAY_FILTER_USE_BOTH));
    sort($different);
    $free = ApiRoutes::BASE_PATH.'/'.ApiRoutes::COMMUNITY_FREE_PREVIEW;
    expect(count($urls))->toBeGreaterThan(60)
        ->and($different)->toBe($which === 'the free lesson' ? [
            'GET '.$free,
            'GET '.ApiRoutes::BASE_PATH.'/'.ApiRoutes::COMMUNITY_FREE_PREVIEW_MATERIAL_DOWNLOAD,
            'GET '.Route::getRoutes()->getByName('pages.show')->uri(),
            'PUT '.$free.'/done',
        ] : [])
        // The rest of the space stays closed
        ->and(array_unique(array_column(array_filter($with, static fn (string $route): bool => str_contains($route, '{'.ApiRoutes::PARAM_SPACE.'}'), ARRAY_FILTER_USE_KEY), 'status')))->toBe([403]);
})->with(['the free lesson', 'another lesson']);

test('the quiz of a free lesson stays closed, also after a mark', function () {
    $quiz = $this->closed->quiz;
    $quiz->update(['page_id' => $this->lesson->id]);
    previewAsk($this->c['member'], 'PUT', previewPath($this->lesson, '/done'))->assertOk();

    $path = "/api/v1/communities/{$this->community->cuid}/spaces/{$this->course->cuid}/pages/{$this->lesson->cuid}/quiz";
    previewAsk($this->c['member'], 'GET', $path)->assertForbidden();
    previewAsk($this->c['member'], 'POST', $path.'/attempts', ['answers' => []])->assertForbidden();
    previewAsk($this->c['member'], 'GET', previewPath($this->lesson))->assertOk()->assertJsonPath('data.has_quiz', true)->assertJsonMissingPath('data.quiz');
});

test('a person outside and a visitor get nothing new', function () {
    $asks = [
        'the page' => previewUrl($this->lesson),
        'the list' => ApiRoutes::path(ApiRoutes::COMMUNITY_FREE_PREVIEWS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]),
        'the lesson' => previewPath($this->lesson),
        'a file' => previewPath($this->lesson, '/materials/'.$this->file->cuid.'/download'),
    ];
    foreach ($asks as $what => $url) {
        $free = [previewAnswerOf($this->c['outsider'], 'GET', $url), previewAnswerOf(null, 'GET', $url)];
        Page::query()->toBase()->where('id', $this->lesson->id)->update(['free_preview' => false]);
        expect($free)->toBe([previewAnswerOf($this->c['outsider'], 'GET', $url), previewAnswerOf(null, 'GET', $url)], $what)
            ->and($free[0]['status'])->toBeIn([403, 404], $what)
            ->and($free[1]['status'])->toBeIn([302, 401, 404, 409], $what)
            ->and(json_encode($free))->not->toContain($this->lesson->title)->not->toContain($this->course->name);
        Page::query()->toBase()->where('id', $this->lesson->id)->update(['free_preview' => true]);
    }

    foreach (['PUT' => previewPath($this->lesson, '/done'), 'DELETE' => '/api/v1/communities/'.$this->community->cuid.'/own-marks/'.$this->lesson->cuid] as $method => $url) {
        previewAsk($this->c['outsider'], $method, $url)->assertNotFound();
        previewAsk(null, $method, $url)->assertUnauthorized();
    }
    expect(CourseMaterial::query()->count())->toBe(6);
});
