<?php

namespace tinch\movieimporter\controllers;

use Craft;
use craft\helpers\UrlHelper;
use tinch\movieimporter\Plugin;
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
        $settings = Plugin::$plugin->getSettings();
        $section = $this->destinationSection();

        // Only when there is something to search into. The unconfigured state is
        // static markup, and registering the bundle for it would publish the
        // assets and register the translations to no purpose.
        if ($section !== null) {
            $this->getView()->registerAssetBundle(SearchAsset::class);
        }

        return $this->renderTemplate('movie-importer/index', [
            'section' => $section,
            'tabs' => $this->pageTabs(),
            'selectedTab' => 'search',
            // Distinguishes "never set up" from "the section it pointed at is
            // gone", because the fix differs: pick one, versus pick a new one.
            'sectionMissing' => $section === null && $settings->defaultSectionId !== null,
            'canConfigure' => $this->canConfigure(),
            'settingsUrl' => UrlHelper::cpUrl('settings/plugins/movie-importer'),
            'reviewUrl' => $this->reviewUrl(),
        ]);
    }

    public function actionBulk(): Response
    {
        $settings = Plugin::$plugin->getSettings();
        $section = $this->destinationSection();

        if ($section !== null) {
            $this->getView()->registerAssetBundle(BulkAsset::class);
        }

        return $this->renderTemplate('movie-importer/bulk', [
            'section' => $section,
            'tabs' => $this->pageTabs(),
            'selectedTab' => 'bulk',
            'sectionMissing' => $section === null && $settings->defaultSectionId !== null,
            'canConfigure' => $this->canConfigure(),
            'settingsUrl' => UrlHelper::cpUrl('settings/plugins/movie-importer'),
            'reviewUrl' => $this->reviewUrl(),
        ]);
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
