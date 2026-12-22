<?php

use tinch\movieimporter\Plugin;
use tinch\movieimporter\services\Destination;
use tinch\movieimporter\tests\Integration\Support\Seeder;

it('resolves only a type assigned to the chosen section and site', function () {
    $site = Craft::$app->getSites()->getPrimarySite()->id;
    $section = Seeder::moviesSectionId();
    $handle = Seeder::moviesEntryTypeHandle();
    $destination = Destination::resolve($section, $handle, $site);
    expect($destination->available())->toBeTrue()
        ->and($destination->entryType->handle)->toBe($handle)
        ->and(Destination::resolve($section, Seeder::genresEntryTypeHandle(), $site)->available())->toBeFalse()
        ->and(Destination::resolve($section, $handle, -1)->available())->toBeFalse()
        ->and(Destination::resolve(null, $handle, $site)->available())->toBeFalse();
});

it('creates the replaceable API transport lazily and shares it within the plugin', function () {
    $plugin = Plugin::$plugin;
    $calls = 0;
    $plugin->set('tmdbHttp', function () use (&$calls) {
        $calls++;
        return new GuzzleHttp\Client(['handler' => new GuzzleHttp\Handler\MockHandler([])]);
    });
    expect($plugin->has('tmdb', true))->toBeFalse();
    $plugin->getImport();
    expect($calls)->toBe(0);
    expect($plugin->getTmdb())->toBe($plugin->getTmdb())
        ->and($calls)->toBe(1)
        ->and($plugin->has('imageDownloader', true))->toBeFalse();
});

it('screens singles and known section and type exclusions for related entries', function () {
    $section = Craft::$app->getEntries()->getSectionById(Seeder::genresSectionId());
    $original = $section->type;
    try {
        $destination = Destination::resolve($section->id, Seeder::genresEntryTypeHandle(), Craft::$app->getSites()->getPrimarySite()->id);
        $section->type = craft\models\Section::TYPE_SINGLE;
        expect($destination->available())->toBeFalse();
        $section->type = craft\models\Section::TYPE_STRUCTURE;
        expect($destination->available())->toBeTrue();
        $field = clone Seeder::field(Seeder::GENRES_FIELD_STAR);
        $policy = new tinch\movieimporter\services\ImportMappingPolicy();
        expect($policy->canRelate($field, $destination))->toBeTrue();
        $condition = craft\elements\Entry::createCondition();
        $condition->addConditionRule(new craft\elements\conditions\entries\TypeConditionRule(['values' => [Seeder::movieEntryType()->uid]]));
        $field->setSelectionCondition($condition);
        expect($policy->canRelate($field, $destination))->toBeFalse();
    } finally {
        $section->type = $original;
    }
});
