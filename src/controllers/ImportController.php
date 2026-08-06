<?php

namespace tinch\movieimporter\controllers;

use tinch\movieimporter\jobs\ImportMovieJob;
use yii\web\Response;

class ImportController extends BaseController
{
    public function actionIndex(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requireCpRequest();
        $this->requireImportPermission();

        $tmdbId = (int)$this->request->getRequiredBodyParam('tmdbId');
        $title = $this->request->getBodyParam('title');

        \Craft::$app->getQueue()->push(new ImportMovieJob([
            'tmdbId' => $tmdbId,
            'movieTitle' => is_string($title) ? $title : null,
        ]));

        return $this->asSuccess('Import queued.');
    }
}
