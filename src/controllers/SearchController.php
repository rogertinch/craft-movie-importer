<?php

namespace tinch\movieimporter\controllers;

use Craft;
use Throwable;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\services\MovieInput;
use yii\web\Response;

class SearchController extends BaseController
{
    public function actionIndex(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        if ($failure = $this->setupFailure()) {
            return $failure;
        }

        $query = $this->request->getBodyParam('query', '');
        if (!is_string($query) || mb_strlen($query) > MovieInput::MAX_QUERY) {
            return $this->asFailure(Craft::t('movie-importer', 'Enter a movie title of up to 150 characters.'), ['reason' => 'invalid']);
        }
        $query = trim($query);

        $rawYear = $this->request->getBodyParam('year');
        if ($rawYear === null || (is_string($rawYear) && trim($rawYear) === '')) {
            $year = null;
        } elseif ((!is_string($rawYear) && !is_int($rawYear)) || preg_match('/^\d{4}$/D', (string)$rawYear) !== 1) {
            return $this->asFailure(Craft::t('movie-importer', 'A four-digit release year is required.'), ['reason' => 'invalid']);
        } else {
            $year = (int)$rawYear;
        }

        if ($query === '') {
            return $this->asJson(['results' => []]);
        }

        try {
            $results = Plugin::$plugin->getTmdb()->search($query, year: $year);
        } catch (Throwable $e) {
            return $this->tmdbFailure($e);
        }

        return $this->asJson(['results' => $this->moviePreviews($results)]);
    }
}
