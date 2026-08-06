<?php

namespace tinch\movieimporter\controllers;

use Craft;
use craft\web\Controller;
use Throwable;
use tinch\movieimporter\Plugin;
use yii\web\Response;

class SearchController extends Controller
{
    protected array|int|bool $allowAnonymous = false;

    public function actionIndex(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requireCpRequest();

        $query = trim((string)$this->request->getBodyParam('query', ''));

        if ($query === '') {
            return $this->asJson(['results' => []]);
        }

        try {
            $results = Plugin::$plugin->getTmdb()->search($query);
            $config = Plugin::$plugin->getTmdbConfig();
        } catch (Throwable $e) {
            Craft::error("TMDB search failed: {$e->getMessage()}", __METHOD__);

            return $this->asFailure($e->getMessage());
        }

        return $this->asJson([
            'results' => array_map(static fn($result): array => [
                'tmdbId' => $result->tmdbId,
                'title' => $result->title,
                'year' => $result->releaseDate !== null ? substr($result->releaseDate, 0, 4) : null,
                'posterUrl' => $config->imageUrl($result->posterPath, 'w92'),
                'overview' => $result->overview,
            ], $results),
        ]);
    }
}
