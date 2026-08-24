<?php

namespace tinch\movieimporter\controllers;

use Craft;
use tinch\movieimporter\jobs\ImportMovieJob;
use yii\web\Response;

class ImportController extends BaseController
{
    public function actionIndex(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $rawTmdbId = $this->request->getRequiredBodyParam('tmdbId');
        $tmdbId = (int)$rawTmdbId;

        // (int) casts a non-numeric or missing tmdbId to 0. Queuing that would
        // report "Import queued." and then 404 silently inside the job — the
        // editor sees a success notice and no entry ever appears.
        if ($tmdbId <= 0) {
            return $this->asFailure('A valid TMDB ID is required.');
        }

        $title = $this->request->getBodyParam('title');
        $reimport = $this->request->getBodyParam('reimport', false) === true;
        $existing = $this->linkedEntries([$tmdbId])[$tmdbId] ?? null;

        if ($existing !== null && !$reimport) {
            return $this->asFailure('This movie is already imported. Select re-import to overwrite it.');
        }

        // The job id is what lets the CP row resolve past "queued": StatusController
        // needs it to tell a job that failed from one that is still waiting. Craft's
        // Queue::push() returns null if a plugin cancelled the push via the queue's
        // beforePush event, so this is nullable by contract, not by accident.
        $jobId = Craft::$app->getQueue()->push(new ImportMovieJob([
            'tmdbId' => $tmdbId,
            'movieTitle' => is_string($title) ? $title : null,
        ]));

        return $this->asSuccess('Import queued.', ['jobId' => $jobId]);
    }
}
