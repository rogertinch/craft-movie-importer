<?php

namespace tinch\movieimporter\controllers;

use Craft;
use craft\helpers\UrlHelper;
use tinch\movieimporter\Plugin;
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
    public function actionIndex(): Response
    {
        return $this->renderTemplate('movie-importer/index', [
            'reviewUrl' => $this->reviewUrl(),
        ]);
    }

    /**
     * Imports are queued and create disabled entries in the configured section,
     * so "review them" points there (falling back to the Entries index if no
     * section is configured yet).
     */
    protected function reviewUrl(): string
    {
        $settings = Plugin::$plugin->getSettings();

        if ($settings->defaultSectionId !== null) {
            $section = Craft::$app->getEntries()->getSectionById($settings->defaultSectionId);
            if ($section !== null) {
                return UrlHelper::cpUrl('entries/' . $section->handle);
            }
        }

        return UrlHelper::cpUrl('entries');
    }
}
