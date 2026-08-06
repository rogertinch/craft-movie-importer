<?php

use tinch\movieimporter\models\Settings;

it('exposes the api key when set directly', function () {
    $settings = new Settings();
    $settings->apiKey = 'abc123';

    expect($settings->getResolvedApiKey())->toBe('abc123');
});

it('returns an empty string when no api key is configured', function () {
    expect((new Settings())->getResolvedApiKey())->toBe('');
});

it('requires an api key to validate', function () {
    $settings = new Settings();

    expect($settings->validate())->toBeFalse();
    expect($settings->getErrors('apiKey'))->not->toBeEmpty();
});

it('rejects a literal api key so it cannot reach project config', function () {
    $settings = new Settings();
    $settings->apiKey = 'sk-live-abc123';

    expect($settings->validate())->toBeFalse();
    expect($settings->getErrors('apiKey'))->not->toBeEmpty();
    expect($settings->getErrors('apiKey')[0])->toContain('$TMDB_API_KEY');
});

it('accepts the $VAR_NAME env reference form', function () {
    $settings = new Settings();
    $settings->apiKey = '$TMDB_API_KEY';

    expect($settings->validate())->toBeTrue();
});

it('accepts the ${VAR_NAME} env reference form', function () {
    $settings = new Settings();
    $settings->apiKey = '${TMDB_API_KEY}';

    expect($settings->validate())->toBeTrue();
});
