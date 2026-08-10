<?php

use tinch\movieimporter\controllers\DefaultController;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tests\Integration\Support\Seeder;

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
