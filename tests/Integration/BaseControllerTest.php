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

/** The same guard on a controller that opts out of needing a destination. */
function bc_optionalGuard(): callable
{
    $controller = new class('movie-importer', Plugin::$plugin) extends BaseController {
        protected bool $requiresDestination = false;

        public function callGuard(): void
        {
            $this->requireImportPermission();
        }
    };
    return fn() => $controller->callGuard();
}

it('lets a destination-optional action through when nothing is configured', function () {
    // The CP index has to render and explain itself; a fresh install reached its
    // own nav item and got a raw 403 before this.
    Plugin::$plugin->getSettings()->defaultSectionId = null;

    expect(fn() => (bc_optionalGuard())())->not->toThrow(Throwable::class);
});

it('lets a destination-optional action through when the section has been deleted', function () {
    Plugin::$plugin->getSettings()->defaultSectionId = 99999999;

    expect(fn() => (bc_optionalGuard())())->not->toThrow(Throwable::class);
});

it('still enforces entry permissions on a destination-optional action once configured', function () {
    // Opting out of the destination requirement must not opt out of authorisation.
    Plugin::$plugin->getSettings()->defaultSectionId = Seeder::moviesSectionId();
    Craft::$app->getUser()->setIdentity(null);

    (bc_optionalGuard())();
})->throws(ForbiddenHttpException::class);
