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
