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

// ---------------------------------------------------------------------------
// relationMap — the unified relation vocabulary, and the legacy fold
// ---------------------------------------------------------------------------

it('folds a legacy genreFieldHandle into the relation map', function () {
    $settings = new Settings();
    $settings->genreFieldHandle = 'movieGenres';

    expect($settings->genreFields())->toBe(['movieGenres']);
    expect($settings->peopleRoles())->toBe([]);
});

it('folds a legacy peopleMap into the relation map', function () {
    $settings = new Settings();
    $settings->peopleMap = ['movieCast' => 'cast', 'movieDirector' => 'job:Director'];

    expect($settings->peopleRoles())->toBe([
        'movieCast' => 'cast',
        'movieDirector' => 'job:Director',
    ]);
    expect($settings->genreFields())->toBe([]);
});

it('ignores the legacy keys entirely once relationMap is populated', function () {
    $settings = new Settings();
    $settings->genreFieldHandle = 'legacyGenres';
    $settings->peopleMap = ['legacyCast' => 'cast'];
    $settings->relationMap = ['newGenres' => Settings::ROLE_GENRE];

    expect($settings->genreFields())->toBe(['newGenres']);
    expect($settings->peopleRoles())->toBe([]);
});

it('skips an empty legacy people role, matching PeopleMap::fromArray', function () {
    // The phase-7 "—" defect: choosing the blank role posts an empty string
    // that survives in the raw settings array. It must not fold.
    $settings = new Settings();
    $settings->peopleMap = ['movieCast' => '', 'movieDirector' => 'job:Director'];

    expect($settings->peopleRoles())->toBe(['movieDirector' => 'job:Director']);
});

it('resolves a genre/people collision in favour of genre', function () {
    $settings = new Settings();
    $settings->genreFieldHandle = 'sharedField';
    $settings->peopleMap = ['sharedField' => 'cast'];

    expect($settings->genreFields())->toBe(['sharedField']);
    expect($settings->peopleRoles())->toBe([]);
});

it('reports the credit role dropped by a genre/people collision', function () {
    $settings = new Settings();
    $settings->genreFieldHandle = 'sharedField';
    $settings->peopleMap = ['sharedField' => 'cast'];

    expect($settings->getShimDroppedRoles())->toBe(['sharedField' => 'cast']);
});

it('reports no dropped roles when there is no collision', function () {
    $settings = new Settings();
    $settings->genreFieldHandle = 'movieGenres';
    $settings->peopleMap = ['movieCast' => 'cast'];

    expect($settings->getShimDroppedRoles())->toBe([]);
});

it('stops reporting dropped roles once relationMap is populated', function () {
    // The warning must disappear after the admin's first save, not persist.
    $settings = new Settings();
    $settings->genreFieldHandle = 'sharedField';
    $settings->peopleMap = ['sharedField' => 'cast'];
    $settings->relationMap = ['sharedField' => Settings::ROLE_GENRE];

    expect($settings->getShimDroppedRoles())->toBe([]);
});

it('supports more than one field mapped to genres', function () {
    $settings = new Settings();
    $settings->relationMap = [
        'primaryGenres' => Settings::ROLE_GENRE,
        'secondaryGenres' => Settings::ROLE_GENRE,
        'movieCast' => 'cast',
    ];

    expect($settings->genreFields())->toBe(['primaryGenres', 'secondaryGenres']);
    expect($settings->peopleRoles())->toBe(['movieCast' => 'cast']);
});

it('exposes the resolved relation map through relationRoles(), folding legacy keys', function () {
    // The settings screen round-trips a legacy install's mapping under the
    // CURRENT relationMap[handle] name via this accessor when no entry type
    // resolves and no row exists to post it — see settings.twig's rowHandles
    // loop. relationRoles() has to combine both legacy vocabularies the way
    // genreFields()/peopleRoles() individually do.
    $settings = new Settings();
    $settings->genreFieldHandle = 'movieGenres';
    $settings->peopleMap = ['movieCast' => 'cast'];

    expect($settings->relationRoles())->toBe([
        'movieGenres' => Settings::ROLE_GENRE,
        'movieCast' => 'cast',
    ]);
});

it('returns relationMap unchanged from relationRoles() once it is populated', function () {
    $settings = new Settings();
    $settings->relationMap = ['newGenres' => Settings::ROLE_GENRE];
    $settings->genreFieldHandle = 'legacyGenres'; // ignored once relationMap is set

    expect($settings->relationRoles())->toBe(['newGenres' => Settings::ROLE_GENRE]);
});

it('keeps the genre role out of the credit-role vocabulary', function () {
    // peopleRoles() feeds PeopleMap::fromArray(), which validates against
    // PeopleMap::roles(). If 'genre' were ever a valid credit role the two
    // vocabularies would silently overlap.
    expect(\tinch\movieimporter\models\PeopleMap::roles())
        ->not->toContain(Settings::ROLE_GENRE);
});
