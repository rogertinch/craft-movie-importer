<?php

namespace tinch\movieimporter\controllers;

use Craft;
use craft\elements\Entry;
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
        // after — one indexed query over the batch of returned ids, plus one
        // element query to turn those links into edit URLs so an imported row
        // points at the entry itself rather than at a section index. Best-effort
        // like the poster above: a lookup failure leaves rows un-flagged rather
        // than failing a search that already succeeded.
        $editUrls = [];
        if ($results !== []) {
            try {
                $editUrls = $this->editUrls(array_column($results, 'tmdbId'));
            } catch (Throwable $e) {
                Craft::error("Movie Importer link lookup failed: {$e->getMessage()}", __METHOD__);
            }
        }

        $payload = array_map(static fn($result): array => [
            'tmdbId' => $result->tmdbId,
            'title' => $result->title,
            'year' => $result->releaseDate !== null ? substr($result->releaseDate, 0, 4) : null,
            'poster' => $posterUrl($result->posterPath),
            'overview' => $result->overview,
            'imported' => array_key_exists($result->tmdbId, $editUrls),
            'editUrl' => $editUrls[$result->tmdbId] ?? null,
        ], $results);

        return $this->asJson(['results' => $payload]);
    }

    /**
     * Edit URLs for whichever of these TMDB ids are already imported, keyed by
     * TMDB id. Entries are fetched with ->status(null) for the same reason
     * ImportService uses it: imports land disabled, and ElementQuery defaults to
     * enabled-only, so without it a freshly imported title would look unimported.
     *
     * A link whose element has been hard-deleted yields no entry and is dropped,
     * which correctly re-offers the title for import.
     *
     * The value is nullable: Element::getCpEditUrl() returns null for an element
     * with no editable CP URL, and a key present with a null value still means
     * "imported" — only the destination is missing.
     *
     * @param list<int> $tmdbIds
     * @return array<int, string|null>
     */
    protected function editUrls(array $tmdbIds): array
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;

        $elementIds = LinkRecord::importedElementIds($tmdbIds, LinkRecord::TYPE_MOVIE, $siteId);

        if ($elementIds === []) {
            return [];
        }

        // Only getCpEditUrl() is read off these, which needs sectionId/slug and
        // no custom fields — skip the field-layout work a populated element pays.
        $entries = Entry::find()
            ->id(array_values($elementIds))
            ->siteId($siteId)
            ->status(null)
            ->withCustomFields(false)
            ->indexBy('id')
            ->all();

        $urls = [];
        foreach ($elementIds as $tmdbId => $elementId) {
            if (isset($entries[$elementId])) {
                $urls[$tmdbId] = $entries[$elementId]->getCpEditUrl();
            }
        }

        return $urls;
    }
}
