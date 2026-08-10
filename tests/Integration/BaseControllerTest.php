<?php

use craft\elements\User;
use tinch\movieimporter\controllers\BaseController;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use yii\web\ForbiddenHttpException;

/** Anonymous concrete subclass exposing the protected guard for direct testing. */
function bc_guard(): callable
{
    $controller = new class('movie-importer', Plugin::$plugin) extends BaseController {
        public function callGuard(): void
        {
            $this->requireImportPermission();
        }
    };
    return fn() => $controller->callGuard();
}

beforeEach(function () {
    // Start from a known settings baseline; the settings model is an in-memory
    // singleton whose mutations aren't rolled back with the DB transaction.
    $s = Plugin::$plugin->getSettings();
    $s->defaultSectionId = null;
});

afterEach(function () {
    Craft::$app->getUser()->setIdentity(null);
    Plugin::$plugin->getSettings()->defaultSectionId = null;
});

it('forbids when no destination section is configured', function () {
    Plugin::$plugin->getSettings()->defaultSectionId = null;

    (bc_guard())();
})->throws(ForbiddenHttpException::class);

it('forbids when the configured section no longer exists', function () {
    Plugin::$plugin->getSettings()->defaultSectionId = 99999999;

    (bc_guard())();
})->throws(ForbiddenHttpException::class);

it('forbids when the section is valid but no user is authenticated', function () {
    Plugin::$plugin->getSettings()->defaultSectionId = Seeder::moviesSectionId();
    Craft::$app->getUser()->setIdentity(null);

    (bc_guard())();
})->throws(ForbiddenHttpException::class);

it('passes when the section is valid and an admin is authenticated', function () {
    Plugin::$plugin->getSettings()->defaultSectionId = Seeder::moviesSectionId();
    $admin = User::find()->admin(true)->status(null)->one();
    expect($admin)->not->toBeNull();
    Craft::$app->getUser()->setIdentity($admin);

    expect(fn() => (bc_guard())())->not->toThrow(Throwable::class);
});
