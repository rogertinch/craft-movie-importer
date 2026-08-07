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

        $query = trim((string)$this->request->getBodyParam('query', ''));

        if ($query === '') {
            return $this->asJson(['results' => []]);
        }

        try {
            $results = Plugin::$plugin->getTmdb()->search($query);
        } catch (Throwable $e) {
            Craft::error("TMDB search failed: {$e->getMessage()}", __METHOD__);

            return $this->asFailure($e->getMessage());
        }

        // A small poster thumbnail helps disambiguate same-titled results, but
        // it is best-effort: resolving the image base URL hits the (cached)
        // /configuration endpoint, and a hiccup there must not fail a search
        // that already succeeded.
        $config = Plugin::$plugin->getTmdbConfig();
        $posterUrl = static function (?string $path) use ($config): ?string {
            try {
                return $config->imageUrl($path, 'w92', 'poster');
            } catch (Throwable) {
                return null;
            }
        };

        $payload = array_map(static fn($result): array => [
            'tmdbId' => $result->tmdbId,
            'title' => $result->title,
            'year' => $result->releaseDate !== null ? substr($result->releaseDate, 0, 4) : null,
            'poster' => $posterUrl($result->posterPath),
            'overview' => $result->overview,
        ], $results);

        return $this->asJson(['results' => $payload]);
    }
}
