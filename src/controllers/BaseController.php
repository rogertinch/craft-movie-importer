<?php

namespace tinch\movieimporter\controllers;

use Craft;
use craft\web\Controller;
use tinch\movieimporter\Plugin;
use yii\web\ForbiddenHttpException;

abstract class BaseController extends Controller
{
    protected array|int|bool $allowAnonymous = false;

    /**
     * Every action in this plugin is a CP-only, permission-gated operation,
     * so both checks run here rather than being repeated (and forgotten) in
     * each action. Actions add their own request-shape guards
     * (requirePostRequest/requireAcceptsJson) as needed.
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requireImportPermission();

        return true;
    }

    /**
     * Importing writes entries into the configured section, so authorisation
     * follows Craft's own per-section entry permissions. requireCpRequest()
     * only proves the caller is signed in — without this, any CP user with no
     * entry permissions at all could queue imports and burn TMDB quota.
     */
    protected function requireImportPermission(): void
    {
        $settings = Plugin::$plugin->getSettings();

        if ($settings->defaultSectionId === null) {
            throw new ForbiddenHttpException('Movie Importer has no destination section configured.');
        }

        $section = Craft::$app->getEntries()->getSectionById($settings->defaultSectionId);

        if ($section === null) {
            throw new ForbiddenHttpException('Movie Importer’s destination section no longer exists.');
        }

        $this->requirePermission("saveEntries:{$section->uid}");
    }
}
