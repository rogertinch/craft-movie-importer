<?php

namespace tinch\movieimporter\controllers;

use Craft;
use craft\models\Section;
use craft\web\Controller;
use tinch\movieimporter\Plugin;
use yii\web\ForbiddenHttpException;

abstract class BaseController extends Controller
{
    protected array|int|bool $allowAnonymous = false;

    /**
     * Actions that cannot do anything useful without a destination section, and
     * must refuse rather than degrade. The one exception is the CP index, whose
     * whole job when unconfigured is to explain that (see DefaultController).
     */
    protected bool $requiresDestination = true;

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
     *
     * A missing destination is a *configuration* problem, not an authorisation
     * one, and this used to conflate the two: a freshly installed plugin threw
     * a raw 403 from the nav item the install had just added. Actions that
     * genuinely cannot proceed still refuse; the index opts out and explains.
     */
    protected function requireImportPermission(): void
    {
        $section = $this->destinationSection();

        if ($section === null) {
            if ($this->requiresDestination) {
                throw new ForbiddenHttpException('Movie Importer has no destination section configured.');
            }

            return;
        }

        $this->requirePermission("saveEntries:{$section->uid}");
    }

    /**
     * The configured destination, or null if the plugin has not been set up yet
     * or the section it pointed at has since been deleted. Non-throwing so the
     * two cases can be told apart by a caller that wants to render rather than
     * refuse.
     */
    protected function destinationSection(): ?Section
    {
        $settings = Plugin::$plugin->getSettings();

        if ($settings->defaultSectionId === null) {
            return null;
        }

        return Craft::$app->getEntries()->getSectionById($settings->defaultSectionId);
    }
}
