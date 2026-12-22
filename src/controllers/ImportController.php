<?php

namespace tinch\movieimporter\controllers;

use Craft;
use tinch\movieimporter\jobs\ImportMovieJob;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\ImportAttempt;
use tinch\movieimporter\services\ImportAccess;
use tinch\movieimporter\services\ImportFailure;
use tinch\movieimporter\services\MovieInput;
use yii\web\Response;

class ImportController extends BaseController
{
    public function actionIndex(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        if ($failure = $this->setupFailure('submission')) {
            return $failure;
        }

        $tmdbId = MovieInput::id($this->request->getRequiredBodyParam('tmdbId'));
        if ($tmdbId === null) {
            return $this->asFailure(Craft::t('movie-importer', 'A valid TMDB ID is required.'), ['reason' => 'submission']);
        }

        $primarySiteId = $this->request->getBodyParam('primarySiteId');
        if ($primarySiteId !== null && ((!is_string($primarySiteId) && !is_int($primarySiteId))
            || (string)$primarySiteId !== (string)Craft::$app->getSites()->getPrimarySite()->id)) {
            return $this->asFailure(Craft::t('movie-importer', 'The primary site changed. Reload the page before importing.'), ['reason' => 'submission']);
        }

        $title = $this->request->getBodyParam('title');
        if ($title !== null && !is_string($title)) {
            return $this->asFailure(Craft::t('movie-importer', 'The movie title must be text.'), ['reason' => 'submission']);
        }

        try {
            return $this->submit($tmdbId, $title);
        } catch (\Throwable) {
            $reference = ImportFailure::report('submit', 'failed', $tmdbId);
            return $this->asFailure(Craft::t('movie-importer', 'Submission could not be confirmed. Check recent imports before retrying.'), [
                'reason' => 'submission', 'reference' => $reference,
            ]);
        }
    }

    private function submit(int $tmdbId, ?string $title): Response
    {
        $actor = Craft::$app->getUser()->getIdentity();
        $settings = Plugin::$plugin->getSettings()->resolved();
        $rules = $this->request->getBodyParam('rulesVersion');
        if (!is_string($rules) || !hash_equals($settings->rulesVersion(), $rules)) {
            return $this->asFailure(Craft::t('movie-importer', 'Import settings changed. Reload the page and review the import rules before continuing.'), ['reason' => 'submission']);
        }
        $reimport = $this->request->getBodyParam('reimport', false) === true;
        $links = $this->linkedEntries([$tmdbId]);
        $existing = $links[$tmdbId] ?? null;
        if (!$existing && array_key_exists($tmdbId, $links)) {
            return $this->asFailure(Craft::t('movie-importer', 'This linked entry is unavailable for re-import.'), ['reason' => 'submission']);
        }
        $target = ImportAccess::target($settings, $existing);
        if (!$actor || !$target || !ImportAccess::writable($target, $actor)) {
            return $this->asFailure(Craft::t('movie-importer', 'This destination is unavailable or you cannot save this entry.'), ['reason' => 'submission']);
        }
        if ($existing !== null && !$reimport) {
            return $this->asFailure(Craft::t('movie-importer', 'This movie is already imported. Select re-import to overwrite it.'), ['reason' => 'submission']);
        }
        if ($reimport && !$existing) {
            return $this->asFailure(Craft::t('movie-importer', 'The original entry is unavailable. Search again before importing.'), ['reason' => 'submission']);
        }

        $fingerprint = ImportAccess::fingerprint($settings, $target);
        $review = $this->request->getBodyParam('review');
        if ($reimport && (!is_string($review) || !hash_equals($fingerprint, $review))) {
            return $this->asFailure(Craft::t('movie-importer', 'The entry has changed. Search again before re-importing.'), ['reason' => 'submission']);
        }

        $attempt = ImportAttempt::begin(
            $tmdbId, $actor->id, $target->siteId, $existing?->id,
            $fingerprint,
        );
        try {
            $queueId = Craft::$app->getQueue()->push(new ImportMovieJob([
                'tmdbId' => $tmdbId,
                'movieTitle' => $title === null ? null : mb_substr(strip_tags($title), 0, 200),
                'attemptUid' => $attempt->uid,
            ]));
        } catch (\Throwable) {
            ImportFailure::report('queue', 'submission', $tmdbId, $attempt->uid);
            $queueId = null;
        }
        if ($queueId === null) {
            $attempt->finish('failed', reason: 'submission');
            return $this->asFailure(Craft::t('movie-importer', 'The movie could not be queued.'), ['reason' => 'submission']);
        }

        // Keep the wire key, but never give the browser a Craft queue identifier.
        return $this->asSuccess(Craft::t('movie-importer', 'Import queued.'), ['jobId' => $attempt->uid]);
    }
}
