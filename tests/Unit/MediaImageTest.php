<?php

/*
 * The image of the media programs (#1938, ADR 0094): what builds it, what tests it, and what publishes it. The files are read as
 * text, as in ComposeMediaTest
 */

function mediaImageFile(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
}

test('the image holds one program, is built from a fixed base, and has the user of the image of the application (#1938)', function () {
    $dockerfile = mediaImageFile('media/Dockerfile');
    preg_match_all('/^FROM (.+)$/m', $dockerfile, $bases);

    expect($dockerfile)->toMatch('/^ARG GO_IMAGE=golang:\d+\.\d+-\w+@sha256:[0-9a-f]{64}$/m')
        ->and($bases[1])->toBe(['${GO_IMAGE} AS build', 'scratch'])
        ->and($dockerfile)->toContain("\nUSER 1000:1000\n")
        ->and(mediaImageFile('Dockerfile'))->toContain("ARG APP_UID=1000\nARG APP_GID=1000\n")
        ->and(mediaImageFile('.dockerignore'))->toMatch('/^media$/m');
});

test('CI tests the recorder, and asks for a new version when the image changes (#1938)', function () {
    $workflow = mediaImageFile('.github/workflows/rooms.yml');
    $job = explode("\n  recorder:\n", $workflow)[1] ?? '';

    expect($job)->toContain('git diff --quiet "$base" HEAD -- media tools/test/recorder.sh .github/workflows/rooms.yml', '-- media/VERSION; then', "run: bash tools/test/recorder.sh\n")
        ->and(mediaImageFile('.github/workflows/ci.yml'))->toContain(' tools/test/recorder.sh ')
        ->and(mediaImageFile('tools/test/recorder.sh'))->toContain('gofmt -l', 'go vet ./...', 'go test -race ./...', 'govulncheck@v')
        ->and(mediaImageFile('.github/dependabot.yml'))->toContain("package-ecosystem: 'gomod'\n    directory: '/media'", "package-ecosystem: 'docker'\n    directory: '/media'");
});

test('a version of the image is published from main, once, and only when the owner turned the publication on (#1938)', function () {
    $workflow = mediaImageFile('.github/workflows/media-image.yml');

    expect(mediaImageFile('media/VERSION'))->toMatch('/^\d+\.\d+\.\d+\n$/D')
        ->and($workflow)->toContain("    if: github.ref == 'refs/heads/main' && vars.PUBLISH_IMAGE == 'true'\n", "\npermissions:\n  contents: read\n\njobs:\n", 'is published already')
        ->and($workflow)->not->toContain('pull_request')
        // The look comes before the push
        ->and(strpos($workflow, 'docker manifest inspect'))->toBeLessThan((int) strpos($workflow, 'docker push'));
});
