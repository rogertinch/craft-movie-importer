<?php

namespace tinch\movieimporter\controllers;

use craft\web\Controller;
use tinch\movieimporter\jobs\ImportMovieJob;
use yii\web\Response;

class ImportController extends Controller
{
    protected array|int|bool $allowAnonymous = false;

    public function actionIndex(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requireCpRequest();

        $tmdbId = (int)$this->request->getRequiredBodyParam('tmdbId');
        $title = $this->request->getBodyParam('title');

        \Craft::$app->getQueue()->push(new ImportMovieJob([
            'tmdbId' => $tmdbId,
            'movieTitle' => is_string($title) ? $title : null,
        ]));

        return $this->asSuccess('Import queued.');
    }
}
