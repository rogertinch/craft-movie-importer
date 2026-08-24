<?php

use tinch\movieimporter\controllers\DefaultController;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use craft\events\RegisterUrlRulesEvent;
use craft\helpers\UrlHelper;
use craft\web\UrlManager;
use yii\base\Event;

function dc_reviewUrl(): string
{
    $controller = new class('movie-importer', Plugin::$plugin) extends DefaultController {
        public function callReviewUrl(): string
        {
            return $this->reviewUrl();
        }
    };
    return $controller->callReviewUrl();
}

function dc_pageTabs(): array
{
    $controller = new class('movie-importer', Plugin::$plugin) extends DefaultController {
        public function callPageTabs(): array
        {
            return $this->pageTabs();
        }
    };

    return $controller->callPageTabs();
}

afterEach(function () {
    Plugin::$plugin->getSettings()->defaultSectionId = null;
});

it('points the review URL at the configured section', function () {
    Plugin::$plugin->getSettings()->defaultSectionId = Seeder::moviesSectionId();

    expect(dc_reviewUrl())->toContain('entries/' . Seeder::MOVIES_SECTION);
});

it('falls back to the entries index when no section is configured', function () {
    Plugin::$plugin->getSettings()->defaultSectionId = null;

    expect(dc_reviewUrl())->toContain('entries');
    expect(dc_reviewUrl())->not->toContain('entries/');
});

it('shares real CP URLs between the search and bulk tabs', function () {
    expect(dc_pageTabs())->toBe([
        'search' => [
            'label' => 'Search',
            'url' => UrlHelper::cpUrl('movie-importer'),
        ],
        'bulk' => [
            'label' => 'Bulk import',
            'url' => UrlHelper::cpUrl('movie-importer/bulk'),
        ],
    ]);
});

it('registers the bulk import CP route before the bare section route', function () {
    $event = new RegisterUrlRulesEvent();
    Event::trigger(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, $event);

    expect($event->rules)->toMatchArray([
        'movie-importer/bulk' => 'movie-importer/default/bulk',
        'movie-importer' => 'movie-importer/default/index',
    ]);
    expect(array_keys($event->rules))->toContain('movie-importer/bulk', 'movie-importer');
    expect(array_search('movie-importer/bulk', array_keys($event->rules)))
        ->toBeLessThan(array_search('movie-importer', array_keys($event->rules)));
});
