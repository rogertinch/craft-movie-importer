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

it('defaults the image sizes and map', function () {
    $settings = new Settings();
    expect($settings->posterSize)->toBe('w780')
        ->and($settings->backdropSize)->toBe('w1280')
        ->and($settings->imageMap)->toBe([]);
});

it('validates string sizes when assigned valid values', function () {
    $settings = new Settings();
    $settings->apiKey = '$TMDB_API_KEY';
    $settings->posterSize = 'w780';
    $settings->backdropSize = 'original';
    expect($settings->validate())->toBeTrue();
});

it('allows mass assignment of the image map via the safe rule', function () {
    $settings = new Settings();
    $settings->setAttributes(['imageMap' => ['moviePoster' => 'poster']]);
    expect($settings->imageMap)->toBe(['moviePoster' => 'poster']);
});

it('defaults the genre settings to null', function () {
    $settings = new Settings();
    expect($settings->genreSectionId)->toBeNull()
        ->and($settings->genreEntryTypeHandle)->toBeNull()
        ->and($settings->genreFieldHandle)->toBeNull();
});

it('validates when genre settings are configured', function () {
    $settings = new Settings();
    $settings->apiKey = '$TMDB_API_KEY';
    $settings->genreSectionId = 5;
    $settings->genreEntryTypeHandle = 'genre';
    $settings->genreFieldHandle = 'movieGenres';
    expect($settings->validate())->toBeTrue();
});

it('defaults logoSize to the largest sized option TMDB offers for logos', function () {
    // Not 'original': logo PNGs run to 4294px wide, and the default should not
    // put multi-megabyte transparent PNGs into a volume. 'original' stays
    // selectable in the settings UI.
    expect((new Settings())->logoSize)->toBe('w500');
});

it('defaults the people settings to unconfigured', function () {
    $s = new Settings();

    expect($s->peopleSectionId)->toBeNull();
    expect($s->peopleEntryTypeHandle)->toBeNull();
    expect($s->peopleMap)->toBe([]);
    expect($s->personImageFieldHandle)->toBeNull();
    expect($s->peopleLimit)->toBe(10);
    expect($s->profileSize)->toBe('w185');
});

it('validates with the people settings populated', function () {
    $s = new Settings();
    $s->apiKey = '$TMDB_API_KEY';
    $s->peopleSectionId = 3;
    $s->peopleEntryTypeHandle = 'person';
    $s->peopleMap = ['movieCast' => 'cast'];
    $s->peopleLimit = 25;
    $s->personImageFieldHandle = 'headshot';
    $s->profileSize = 'w185';

    expect($s->validate())->toBeTrue();
});
