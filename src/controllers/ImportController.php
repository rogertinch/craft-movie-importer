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

        $rawTmdbId = $this->request->getRequiredBodyParam('tmdbId');
        $tmdbId = (int)$rawTmdbId;

        // (int) casts a non-numeric or missing tmdbId to 0. Queuing that would
        // report "Import queued." and then 404 silently inside the job — the
        // editor sees a success notice and no entry ever appears.
        if ($tmdbId <= 0) {
            return $this->asFailure('A valid TMDB ID is required.');
        }

        $title = $this->request->getBodyParam('title');

        \Craft::$app->getQueue()->push(new ImportMovieJob([
            'tmdbId' => $tmdbId,
            'movieTitle' => is_string($title) ? $title : null,
        ]));

        return $this->asSuccess('Import queued.');
    }
}
