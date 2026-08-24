<?php

namespace tinch\movieimporter\controllers;

use Craft;
use Throwable;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tmdb\TmdbRateLimitException;
use yii\web\Response;

class SearchController extends BaseController
{
    public function actionIndex(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $query = trim((string)$this->request->getBodyParam('query', ''));

        $rawYear = $this->request->getBodyParam('year');
        if ($rawYear === null || (is_scalar($rawYear) && trim((string)$rawYear) === '')) {
            $year = null;
        } elseif (!is_scalar($rawYear) || preg_match('/^\d{4}$/D', (string)$rawYear) !== 1) {
            return $this->asFailure('A four-digit release year is required.');
        } else {
            $year = (int)$rawYear;
        }

        if ($query === '') {
            return $this->asJson(['results' => []]);
        }

        try {
            $results = Plugin::$plugin->getTmdb()->search($query, year: $year);
        } catch (TmdbRateLimitException $e) {
            Craft::error("TMDB search failed: {$e->getMessage()}", __METHOD__);

            return $this->asFailure($e->getMessage(), ['retryAfter' => $e->retryAfter]);
        } catch (Throwable $e) {
            Craft::error("TMDB search failed: {$e->getMessage()}", __METHOD__);

            return $this->asFailure($e->getMessage());
        }

        return $this->asJson(['results' => $this->moviePreviews($results)]);
    }
}
