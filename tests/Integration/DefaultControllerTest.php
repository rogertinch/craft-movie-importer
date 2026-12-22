<?php

use tinch\movieimporter\controllers\DefaultController;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use craft\events\RegisterUrlRulesEvent;
use craft\helpers\UrlHelper;
use craft\web\UrlManager;
use yii\base\Event;
use yii\web\Response;
use tinch\movieimporter\web\assets\bulk\BulkAsset;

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

/**
 * Exercise the action's real decision-making while replacing only Craft's web
 * response formatter, which is unavailable in this console integration app.
 *
 * @return array{string,array,array}
 */
function dc_bulkPage(): array
{
    $view = Craft::$app->getView();
    $view->assetBundles = [];

    $controller = new class('movie-importer', Plugin::$plugin) extends DefaultController {
        public string $renderedTemplate;
        public array $renderedVariables;

        public function renderTemplate(string $template, array $variables = [], ?string $templateMode = null): Response
        {
            $this->renderedTemplate = $template;
            $this->renderedVariables = $variables;

            return new Response();
        }
    };
    $controller->actionBulk();

    return [$controller->renderedTemplate, $controller->renderedVariables, $view->assetBundles];
}

beforeEach(function () {
    $this->configureDestination();
});

afterEach(function () {
    Craft::$app->getView()->assetBundles = [];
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

it('leaves CP route handlers off the console application', function () {
    $event = new RegisterUrlRulesEvent();
    Event::trigger(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, $event);
    expect($event->rules)->not->toHaveKey('movie-importer');
});

it('registers the bulk import CP route before the bare section route', function () {
    $event = new RegisterUrlRulesEvent();
    Plugin::registerCpRoutes($event);

    expect($event->rules)->toMatchArray([
        'movie-importer/bulk' => 'movie-importer/default/bulk',
        'movie-importer' => 'movie-importer/default/index',
    ]);
    expect(array_keys($event->rules))->toContain('movie-importer/bulk', 'movie-importer');
    expect(array_search('movie-importer/bulk', array_keys($event->rules)))
        ->toBeLessThan(array_search('movie-importer', array_keys($event->rules)));
});

it('renders the configured bulk action with its selected tab and asset bundle', function () {
    Plugin::$plugin->getSettings()->defaultSectionId = Seeder::moviesSectionId();

    [$template, $variables, $assetBundles] = dc_bulkPage();

    expect($template)->toBe('movie-importer/bulk');
    expect($variables['section'])->not->toBeNull();
    expect($variables['selectedTab'])->toBe('bulk');
    expect($variables['tabs']['bulk']['url'])->toBe(UrlHelper::cpUrl('movie-importer/bulk'));
    expect($variables['reviewUrl'])->toContain('entries/' . Seeder::MOVIES_SECTION);
    expect($assetBundles)->toHaveKey(BulkAsset::class);
});

it('renders an unavailable destination state without the bulk asset bundle', function (?int $sectionId, bool $sectionMissing) {
    Plugin::$plugin->getSettings()->defaultSectionId = $sectionId;

    [$template, $variables, $assetBundles] = dc_bulkPage();

    expect($template)->toBe('movie-importer/bulk');
    expect($variables['section'])->toBeNull();
    expect($variables['sectionMissing'])->toBe($sectionMissing);
    expect($variables['selectedTab'])->toBe('bulk');
    expect($assetBundles)->not->toHaveKey(BulkAsset::class);
})->with([
    'never configured' => [null, false],
    'deleted section' => [99999999, true],
]);

it('blocks unavailable movie setups before publishing review assets', function ($type, $key, $problem) {
    $s = Plugin::$plugin->getSettings();
    $s->defaultSectionId = Seeder::moviesSectionId();
    $s->defaultEntryTypeHandle = $type;
    $s->apiKey = $key;
    [, $vars, $assets] = dc_bulkPage();
    expect($vars['section'])->toBeNull()
        ->and($vars['setupIssue'])->toContain($problem)
        ->and($assets)->not->toHaveKey(BulkAsset::class);
})->with([
    ['missing_type', 'fixture', 'entry type'],
    [Seeder::MOVIES_TYPE, '$MI_NO_SUCH_CREDENTIAL', 'API key'],
]);

it('keeps a scalar-only import available with an incomplete optional destination', function () {
    $s = Plugin::$plugin->getSettings();
    $s->defaultSectionId = Seeder::moviesSectionId();
    $s->peopleSectionId = null;
    $s->relationMap = [Seeder::PEOPLE_CAST_FIELD => 'cast'];
    [, $vars, $assets] = dc_bulkPage();
    expect($vars['section'])->not->toBeNull()
        ->and($assets)->toHaveKey(BulkAsset::class)
        ->and(implode(' ', $vars['siteWarnings']))->toContain('Credits will be skipped');
});
