<?php

namespace tinch\movieimporter\controllers;

use Craft;
use tinch\movieimporter\jobs\ImportMovieJob;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\ImportAttempt;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\services\ImportAccess;
use tinch\movieimporter\services\ImportFailure;
use tinch\movieimporter\services\MovieInput;
use tinch\movieimporter\services\RefreshReview;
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

        if ($failure = $this->siteFailure(false)) {
            return $failure;
        }

        if ($this->request->getBodyParam('fields') !== null || $this->request->getBodyParam('token') !== null) {
            return $this->reviewFailure();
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

    private function siteFailure(bool $required): ?Response
    {
        $primarySiteId = $this->request->getBodyParam('primarySiteId');
        if (($required || $primarySiteId !== null) && ((!is_string($primarySiteId) && !is_int($primarySiteId))
            || (string)$primarySiteId !== (string)Craft::$app->getSites()->getPrimarySite()->id)) {
            return $this->asFailure(Craft::t('movie-importer', 'The primary site changed. Reload the page before importing.'), ['reason' => 'submission']);
        }
        return null;
    }

    private function rulesFailure(Settings $settings): ?Response
    {
        $rules = $this->request->getBodyParam('rulesVersion');
        if (!is_string($rules) || !hash_equals($settings->rulesVersion(), $rules)) {
            return $this->asFailure(Craft::t('movie-importer', 'Import settings changed. Reload the page and review the import rules before continuing.'), ['reason' => 'submission']);
        }
        return null;
    }

    private function submit(int $tmdbId, ?string $title): Response
    {
        $actor = Craft::$app->getUser()->getIdentity();
        $settings = Plugin::$plugin->getSettings()->resolved();
        if ($failure = $this->rulesFailure($settings)) {
            return $failure;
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

        return $this->enqueue($tmdbId, $title, $actor->id, $target->siteId, $existing?->id, $fingerprint);
    }

    public function actionReview(): Response
    {
        return $this->selective(false);
    }

    public function actionRefresh(): Response
    {
        return $this->selective(true);
    }

    private function selective(bool $submit): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $tmdbId = MovieInput::id($this->request->getRequiredBodyParam('tmdbId'));
        $actor = Craft::$app->getUser()->getIdentity();
        $settings = Plugin::$plugin->getSettings()->resolved();
        if (!$settings->selectiveRefresh || !$tmdbId || !$actor || ImportAccess::setupIssue($settings)) {
            return $this->reviewFailure();
        }

        if ($failure = $this->siteFailure(true) ?? $this->rulesFailure($settings)) {
            return $failure;
        }

        try {
            $entry = $this->linkedEntries([$tmdbId])[$tmdbId] ?? null;
            if (!$entry || !ImportAccess::target($settings, $entry) || !ImportAccess::writable($entry, $actor)
                || !RefreshReview::canKeepTitle($entry)) {
                return $this->reviewFailure();
            }
            $link = LinkRecord::forTmdbId($tmdbId, LinkRecord::TYPE_MOVIE, $entry->siteId);
            if ($link?->elementId !== $entry->id) {
                return $this->reviewFailure();
            }
            $local = ImportAccess::fingerprint($settings, $entry);
            $scope = RefreshReview::scope($actor->id, $link, $local);
            if ($submit) {
                $fields = $this->request->getBodyParam('fields');
                $approval = RefreshReview::approve($scope, $this->request->getBodyParam('token'), $fields);
                if (!$approval || !RefreshReview::configIsCurrent()) {
                    return $this->reviewFailure();
                }
                return $this->enqueue($tmdbId, null, $actor->id, $entry->siteId, $entry->id, $approval, $fields);
            }

            $review = $this->request->getBodyParam('review');
            if (!is_string($review) || !hash_equals($local, $review)) {
                return $this->reviewFailure();
            }
            $movie = Plugin::$plugin->getTmdb()->getMovie($tmdbId, credits: false, images: false);
            if (!RefreshReview::configIsCurrent()) {
                return $this->reviewFailure();
            }
            $comparison = new RefreshReview($settings, $entry, $movie);
            return $this->asJson($comparison->preview($scope) + ['entryTitle' => $entry->title]);
        } catch (\Throwable $e) {
            if (!$submit) {
                return $this->tmdbFailure($e, $tmdbId);
            }
            $reference = ImportFailure::report('refresh', 'failed', $tmdbId);
            return $this->asFailure(Craft::t('movie-importer', 'Submission could not be confirmed. Check recent imports before retrying.'), [
                'reason' => 'submission', 'reference' => $reference,
            ]);
        }
    }

    private function reviewFailure(): Response
    {
        return $this->asFailure(Craft::t('movie-importer', 'This review is unavailable or has changed. Search again and review the fields.'), ['reason' => 'conflict']);
    }

    private function enqueue(
        int $tmdbId,
        ?string $title,
        int $actorId,
        int $siteId,
        ?int $expectedId,
        string $fingerprint,
        ?array $fields = null,
    ): Response {
        $attempt = ImportAttempt::begin(
            $tmdbId, $actorId, $siteId, $expectedId,
            $fingerprint,
        );
        try {
            $queueId = Craft::$app->getQueue()->push(new ImportMovieJob([
                'tmdbId' => $tmdbId,
                'movieTitle' => $title === null ? null : mb_substr(strip_tags($title), 0, 200),
                'attemptUid' => $attempt->uid,
                'refreshFields' => $fields,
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
