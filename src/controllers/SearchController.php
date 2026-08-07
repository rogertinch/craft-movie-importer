<?php

namespace tinch\movieimporter\controllers;

use Craft;
use Throwable;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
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

        // Flag titles already imported (into the primary site, matching the
        // import's own dedup) so the editor sees it before clicking, not only
        // after — one indexed query over the batch of returned ids. Best-effort
        // like the poster above: a lookup failure leaves rows un-flagged rather
        // than failing a search that already succeeded.
        $importedIds = [];
        if ($results !== []) {
            try {
                $importedIds = array_flip(array_map('intval', LinkRecord::find()
                    ->select('tmdbId')
                    ->where([
                        'tmdbId' => array_map(static fn($result): int => $result->tmdbId, $results),
                        'type' => LinkRecord::TYPE_MOVIE,
                        'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                    ])
                    ->column()));
            } catch (Throwable) {
                $importedIds = [];
            }
        }

        $payload = array_map(static fn($result): array => [
            'tmdbId' => $result->tmdbId,
            'title' => $result->title,
            'year' => $result->releaseDate !== null ? substr($result->releaseDate, 0, 4) : null,
            'poster' => $posterUrl($result->posterPath),
            'overview' => $result->overview,
            'imported' => isset($importedIds[$result->tmdbId]),
        ], $results);

        return $this->asJson(['results' => $payload]);
    }
}
