<?php

namespace tinch\movieimporter\controllers;

use Craft;
use craft\elements\Entry;
use craft\models\Section;
use craft\web\Controller;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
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

    /**
     * The entries the given TMDB ids link to, keyed by TMDB id — one indexed
     * link query plus one entry query, whatever the number of ids.
     *
     * A key is present for every id that has a link. The value is null when the
     * link's element no longer exists (hard-deleted rather than cascaded), which
     * the two callers treat differently on purpose: search re-offers the title
     * for import, while status still reports it imported because the link proves
     * the import ran. Returning entries rather than URLs is what keeps that
     * distinction available to both.
     *
     * Entries are fetched with ->status(null) for the same reason ImportService
     * uses it: imports land disabled, and ElementQuery defaults to enabled-only,
     * so without it a freshly imported title would look unimported.
     *
     * @param list<int> $tmdbIds
     * @return array<int, Entry|null>
     */
    protected function linkedEntries(array $tmdbIds): array
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;

        $elementIds = LinkRecord::importedElementIds($tmdbIds, LinkRecord::TYPE_MOVIE, $siteId);

        if ($elementIds === []) {
            return [];
        }

        // Only getCpEditUrl() is read off these, which needs sectionId/slug and
        // no custom fields — skip the field-layout work a populated element pays.
        $entries = Entry::find()
            ->id(array_values($elementIds))
            ->siteId($siteId)
            ->status(null)
            ->withCustomFields(false)
            ->indexBy('id')
            ->all();

        $linked = [];
        foreach ($elementIds as $tmdbId => $elementId) {
            $linked[$tmdbId] = $entries[$elementId] ?? null;
        }

        return $linked;
    }
}
