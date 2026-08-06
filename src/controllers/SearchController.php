<?php

namespace tinch\movieimporter\controllers;

use Craft;
use Throwable;
use tinch\movieimporter\Plugin;
use yii\web\Response;

class SearchController extends BaseController
{
    public function actionIndex(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requireCpRequest();
        $this->requireImportPermission();

        $query = trim((string)$this->request->getBodyParam('query', ''));

        if ($query === '') {
            return $this->asJson(['results' => []]);
        }

        // imageUrl() is inside the try because it is what actually fetches
        // TMDB's configuration endpoint — a bad key or TMDB downtime throws
        // here, not in search().
        try {
            $results = Plugin::$plugin->getTmdb()->search($query);
            $config = Plugin::$plugin->getTmdbConfig();

            $payload = array_map(static fn($result): array => [
                'tmdbId' => $result->tmdbId,
                'title' => $result->title,
                'year' => $result->releaseDate !== null ? substr($result->releaseDate, 0, 4) : null,
                'posterUrl' => $config->imageUrl($result->posterPath, 'w92'),
                'overview' => $result->overview,
            ], $results);
        } catch (Throwable $e) {
            Craft::error("TMDB search failed: {$e->getMessage()}", __METHOD__);

            return $this->asFailure($e->getMessage());
        }

        return $this->asJson(['results' => $payload]);
    }
}
