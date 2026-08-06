<?php

namespace tinch\movieimporter\controllers;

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
        $this->requireCpRequest();
        $this->requireImportPermission();

        return $this->renderTemplate('movie-importer/index');
    }
}
