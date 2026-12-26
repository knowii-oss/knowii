<?php

/*
 * The files of a free lesson (#1881, ADR 0086, design 12, rule 8): its own ones, and no other.
 */

beforeEach(function () {
    freePreviewSetUp($this);
});

test('a member downloads the file of a free lesson, as an attachment that no cache keeps', function () {
    $answer = previewAsk($this->c['member'], 'GET', previewPath($this->lesson, '/materials/'.$this->file->cuid.'/download'))->assertOk();

    expect($answer->streamedContent())->toBe('the file of Three lines')
        ->and($answer->headers->get('Content-Disposition'))->toStartWith('attachment')->toContain('three-lines.pdf')
        ->and($answer->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($answer->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

test('each other file gives 404 under the address of a free lesson', function (string $of) {
    previewAsk($this->c['member'], 'GET', previewPath($this->lesson, '/materials/'.$this->otherFiles[$of]->cuid.'/download'))->assertNotFound();
})->with(['another lesson', 'another free lesson', 'the section', 'the course']);

test('a link has no file, and the address of the course stays closed for the file of a free lesson', function () {
    previewAsk($this->c['member'], 'GET', previewPath($this->lesson, '/materials/'.$this->link->cuid.'/download'))->assertNotFound();
    $course = "/api/v1/communities/{$this->community->cuid}/spaces/{$this->course->cuid}/materials";
    previewAsk($this->c['member'], 'GET', $course.'/'.$this->file->cuid.'/download')->assertForbidden();
    previewAsk($this->c['member'], 'GET', $course)->assertForbidden();
});
