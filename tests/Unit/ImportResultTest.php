<?php

use tinch\movieimporter\models\ImportResult;

it('reports created and updated as successes', function () {
    expect(ImportResult::created(12)->isSuccess())->toBeTrue();
    expect(ImportResult::updated(12)->isSuccess())->toBeTrue();
});

it('reports not-found and failed as unsuccessful', function () {
    expect(ImportResult::notFound(550)->isSuccess())->toBeFalse();
    expect(ImportResult::failed('boom')->isSuccess())->toBeFalse();
});

it('carries the element id and warnings', function () {
    $result = ImportResult::created(99, ['poster download failed']);

    expect($result->elementId)->toBe(99);
    expect($result->warnings)->toBe(['poster download failed']);
    expect($result->status)->toBe(ImportResult::STATUS_CREATED);
});

it('carries an error message when failed', function () {
    expect(ImportResult::failed('entry invalid')->error)->toBe('entry invalid');
});
