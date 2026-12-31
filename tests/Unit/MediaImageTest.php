<?php

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/*
 * The image of the media programs (#1938, ADR 0094): what builds it, what tests it, and what publishes it. The files are read as
 * text, as in ComposeMediaTest
 */

uses(TestCase::class);

function mediaImageFile(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
}

test('the image holds the media programs, is built from fixed sources, and has the user of the image of the application (#1938)', function () {
    $dockerfile = mediaImageFile('media/Dockerfile');
    preg_match_all('/^FROM (.+)$/m', $dockerfile, $bases);

    expect($dockerfile)->toMatch('/^ARG GO_IMAGE=golang:\d+\.\d+-\w+@sha256:[0-9a-f]{64}$/m')
        ->and($bases[1])->toBe(['${GO_IMAGE} AS ffmpeg', 'scratch AS fonts', '${GO_IMAGE} AS tools', '${GO_IMAGE} AS build', 'scratch'])
        // Whatever comes from outside has a sum
        ->and(preg_match_all('/^ADD .+$/m', $dockerfile, $sources))->toBeGreaterThan(10)
        ->and(array_filter($sources[0], static fn (string $line): bool => ! preg_match('/^ADD --checksum=sha256:[0-9a-f]{64} /', $line)))->toBe([])
        ->and(mediaImageFile('media/ffmpeg/build.sh'))->toContain('--disable-everything', '--disable-network', "--enable-protocol=file \\\n")
        ->and($dockerfile)->toMatch('/^RUN apt-get update .* nasm=\d\S+ xz-utils /m')
        ->and($dockerfile)->toContain("\nUSER 1000:1000\n")
        ->and(mediaImageFile('Dockerfile'))->toContain("ARG APP_UID=1000\nARG APP_GID=1000\n")
        ->and(mediaImageFile('.dockerignore'))->toMatch('/^media$/m');
});

test('CI tests the recorder, and asks for a new version when the image changes (#1938)', function () {
    $workflow = mediaImageFile('.github/workflows/rooms.yml');
    $job = explode("\n  recorder:\n", $workflow)[1] ?? '';

    expect($job)->toContain('git diff --quiet "$base" HEAD -- media tools/test/recorder.sh .github/workflows/rooms.yml', '-- media/VERSION; then', "run: bash tools/test/recorder.sh\n")
        ->and(mediaImageFile('.github/workflows/ci.yml'))->toContain(' tools/test/recorder.sh ')
        ->and(mediaImageFile('tools/test/recorder.sh'))->toContain('gofmt -l', 'go vet ./...', 'go test -race -timeout 20m ./...', 'govulncheck@v')
        ->and(mediaImageFile('.github/dependabot.yml'))->toContain("package-ecosystem: 'gomod'\n    directory: '/media'", "package-ecosystem: 'docker'\n    directory: '/media'");
});

test('a version of the image is published from main, once, and only when the owner turned the publication on (#1938)', function () {
    $workflow = mediaImageFile('.github/workflows/media-image.yml');

    expect(mediaImageFile('media/VERSION'))->toMatch('/^\d+\.\d+\.\d+\n$/D')
        ->and($workflow)->toContain("    if: github.ref == 'refs/heads/main' && vars.PUBLISH_IMAGE == 'true'\n", "\npermissions:\n  contents: read\n\njobs:\n", 'is published already')
        ->and($workflow)->not->toContain('pull_request')
        ->and($workflow)->toContain('documentation/runbooks/publish-the-media-image.md')
        ->and(is_file(dirname(__DIR__, 2).'/documentation/runbooks/publish-the-media-image.md'))->toBeTrue()
        // The look comes before the push
        ->and(strpos($workflow, 'docker manifest inspect'))->toBeLessThan((int) strpos($workflow, 'docker push'));
});

test('a version goes out only when the registry says that it is not there, and "denied" says so for the first one only (#1938)', function (string $version, int $status, string $answer, bool $goesOut) {
    // The step of the workflow itself, with a docker that answers what the registry said
    $step = explode("      - name: Publish the version, when it is not there yet\n", mediaImageFile('.github/workflows/media-image.yml'))[1];
    $script = (string) preg_replace('/^ {10}/m', '', explode("        run: |\n", $step)[1]);
    $folder = sys_get_temp_dir().'/media-image-'.bin2hex(random_bytes(6));
    mkdir($folder.'/media', 0o755, true);
    file_put_contents($folder.'/media/VERSION', $version."\n");
    file_put_contents($folder.'/docker', '#!/bin/sh'."\n".'if [ "$1" = manifest ]; then echo "$ANSWER"; exit "$STATUS"; fi; echo "docker $1"'."\n");
    chmod($folder.'/docker', 0o755);
    try {
        $run = Process::path($folder)->env(['PATH' => $folder.':'.getenv('PATH'), 'IMAGE' => 'ghcr.io/a/b-media', 'GITHUB_SHA' => 'abc', 'ANSWER' => $answer, 'STATUS' => (string) $status])->run(['bash', '-e', '-c', $script]);
    } finally {
        array_map(unlink(...), [$folder.'/docker', $folder.'/media/VERSION']);
        rmdir($folder.'/media');
        rmdir($folder);
    }

    expect(str_contains($run->output(), 'docker push'))->toBe($goesOut)
        ->and($run->successful())->toBe($goesOut || $status === 0);
})->with([
    'the first one, without a package' => ['0.3.0', 1, 'denied: requested access to the resource is denied', true],
    'the first one, with an answer that is not clear' => ['0.3.0', 1, 'unauthorized: authentication required', false],
    'the first one, when the registry is away' => ['0.3.0', 1, 'received unexpected HTTP status: 503', false],
    'the first one again' => ['0.3.0', 0, '{"schemaVersion":2}', false],
    'a later one' => ['0.3.1', 1, 'manifest unknown', true],
    'a later one that is refused' => ['0.3.1', 1, 'denied: requested access to the resource is denied', false],
    'one that begins as the first one' => ['0.3.01', 1, 'denied', false],
]);
