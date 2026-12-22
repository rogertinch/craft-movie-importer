<?php

namespace tinch\movieimporter\controllers;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\helpers\UrlHelper;
use tinch\movieimporter\models\ImportState;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\ImportAttempt;
use tinch\movieimporter\services\ImportAccess;
use tinch\movieimporter\services\ImportFailure;
use tinch\movieimporter\web\assets\bulk\BulkAsset;
use tinch\movieimporter\web\assets\search\SearchAsset;
use yii\web\Response;

/**
 * Renders the plugin's CP section index (Settings → hasCpSection nav item).
 *
 * The action name is dictated by Yii module routing: with hasCpSection set,
 * the nav item links to the bare plugin handle ("movie-importer"), which
 * resolves to this module's defaultRoute ("default") and, absent an
 * explicit action segment, the controller's defaultAction ("index").
 */
class DefaultController extends BaseController
{
    /**
     * The nav item this controller backs is added by installing the plugin, so
     * it exists before anyone has configured anything. Refusing here meant a
     * fresh install led straight from its own nav item to a raw Yii 403 — the
     * first thing a buyer sees. Explaining the gap is this page's job when
     * there is nothing to search into; the endpoints that would actually write
     * still refuse.
     */
    protected bool $requiresDestination = false;

    public function actionIndex(): Response
    {
        return $this->renderPage('movie-importer/index', 'search', SearchAsset::class);
    }

    public function actionBulk(): Response
    {
        return $this->renderPage('movie-importer/bulk', 'bulk', BulkAsset::class);
    }

    private function renderPage(string $template, string $selectedTab, string $assetBundle): Response
    {
        $settings = Plugin::$plugin->getSettings()->resolved();
        $issue = ImportAccess::setupIssue($settings);
        $section = $this->destinationSection();
        $ready = $section && !$issue;

        // The unavailable state is static markup. Publishing an asset bundle
        // there would register scripts, styles, and translations to no purpose.
        if ($ready) {
            $this->getView()->registerAssetBundle($assetBundle);
        }

        return $this->renderTemplate($template, [
            'section' => $ready ? $section : null,
            'setupIssue' => $section ? $issue : null,
            'readOnlyAdmin' => Craft::$app->getUser()->getIsAdmin() && !$this->canConfigure(),
            'siteWarnings' => $section ? ImportAccess::siteWarnings($settings) : [],
            'recentImports' => $section ? $this->recentImports($settings) : [],
            'tabs' => $this->pageTabs(),
            'selectedTab' => $selectedTab,
            // Distinguishes "never set up" from "the section it pointed at is
            // gone", because the fix differs: pick one, versus pick a new one.
            'sectionMissing' => $section === null && ($settings->defaultSectionId !== null || $settings->defaultSectionUid),
            'canConfigure' => $this->canConfigure(),
            'settingsUrl' => UrlHelper::cpUrl('settings/plugins/movie-importer'),
            'reviewUrl' => $this->reviewUrl(),
        ]);
    }

    /**
     * Recover outcomes without browser storage. One row per film from the
     * user's last 50 submissions, with no API calls or queue payloads.
     */
    private function recentImports(Settings $settings): array
    {
        $actor = Craft::$app->getUser()->getIdentity();
        if (!$actor || !ImportAccess::allowed($actor, $this->destinationSection())) {
            return [];
        }
        try {
            $latest = [];
            $completed = [];
            foreach (ImportAttempt::visibleTo($actor->id)->orderBy(['id' => SORT_DESC])->limit(50)->all() as $attempt) {
                $id = (int)$attempt->tmdbId;
                if (isset($latest[$id])) {
                    continue;
                }
                $latest[$id] = $attempt;
                if ($attempt->state === ImportState::IMPORTED) {
                    $completed[] = $id;
                }
            }
            $entries = $completed ? $this->linkedEntries($completed) : [];
            $rows = [];
            foreach ($latest as $id => $attempt) {
                $entry = null;
                $outcome = $attempt->outcome();
                if ($attempt->state === ImportState::IMPORTED) {
                    $entry = $this->completedEntry($attempt, $entries[$id] ?? null, $settings, $actor);
                    if (!$entry) {
                        $outcome = ['state' => ImportState::UNKNOWN];
                    }
                }
                $rows[] = $outcome + [
                    'tmdbId' => $id,
                    'submitted' => DateTimeHelper::toDateTime($attempt->dateCreated),
                    'title' => $entry?->title,
                    'editUrl' => $entry?->getCpEditUrl(),
                ];
            }
            return $rows;
        } catch (\Throwable) {
            ImportFailure::report('recent', 'unavailable');
            return [];
        }
    }

    /**
     * The CP section's two navigation targets, shared by both page actions.
     */
    protected function pageTabs(): array
    {
        return [
            'search' => [
                'label' => Craft::t('movie-importer', 'Search'),
                'url' => UrlHelper::cpUrl('movie-importer'),
            ],
            'bulk' => [
                'label' => Craft::t('movie-importer', 'Bulk import'),
                'url' => UrlHelper::cpUrl('movie-importer/bulk'),
            ],
        ];
    }

    /**
     * Whether to offer the settings link at all. Plugin settings are an admin
     * surface and are read-only when admin changes are disallowed, so pointing
     * a non-admin at a screen they cannot act on is worse than telling them who
     * can.
     */
    protected function canConfigure(): bool
    {
        return Craft::$app->getUser()->getIsAdmin()
            && Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
    }

    /**
     * Imports are queued and create disabled entries in the configured section,
     * so "review them" points there (falling back to the Entries index if no
     * section is configured yet).
     *
     * Resolves the destination through destinationSection() rather than
     * re-deriving it: this used to read the settings and call getSectionById()
     * itself, which left two copies of the "is a destination configured, and
     * does it still exist?" rule that could drift apart. Kept parameterless so
     * the method stays independently exercisable — the test drives it by
     * setting defaultSectionId, which only works while the resolution lives
     * here.
     */
    protected function reviewUrl(): string
    {
        $section = $this->destinationSection();

        return $section !== null
            ? UrlHelper::cpUrl('entries/' . $section->handle)
            : UrlHelper::cpUrl('entries');
    }
}
