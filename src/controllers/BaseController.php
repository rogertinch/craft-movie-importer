<?php

namespace tinch\movieimporter\controllers;

use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\models\Section;
use craft\web\Controller;
use Throwable;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\ImportAttempt;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\services\ImportAccess;
use tinch\movieimporter\services\ImportFailure;
use tinch\movieimporter\tmdb\dto\MovieSearchResult;
use tinch\movieimporter\tmdb\TmdbRateLimitException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

abstract class BaseController extends Controller
{
    protected array|int|bool $allowAnonymous = false;

    /**
     * Actions that cannot do anything useful without a destination section, and
     * must refuse rather than degrade. The one exception is the CP index, whose
     * whole job when unconfigured is to explain that (see DefaultController).
     */
    protected bool $requiresDestination = true;

    /**
     * Every action in this plugin is a CP-only, permission-gated operation,
     * so both checks run here rather than being repeated (and forgotten) in
     * each action. Actions add their own request-shape guards
     * (requirePostRequest/requireAcceptsJson) as needed.
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requireImportPermission();

        return true;
    }

    /**
     * Importing writes entries into the configured section, so authorisation
     * follows Craft's own per-section entry permissions. requireCpRequest()
     * only proves the caller is signed in — without this, any CP user with no
     * entry permissions at all could queue imports and burn TMDB quota.
     *
     * A missing destination is a *configuration* problem, not an authorisation
     * one, and this used to conflate the two: a freshly installed plugin threw
     * a raw 403 from the nav item the install had just added. Actions that
     * genuinely cannot proceed still refuse; the index opts out and explains.
     */
    protected function requireImportPermission(): void
    {
        $section = $this->destinationSection();

        if ($section === null) {
            if ($this->requiresDestination) {
                throw new ForbiddenHttpException(Craft::t('movie-importer', 'Movie Importer has no destination section configured.'));
            }

            return;
        }

        // A section outside the primary site can only show the setup page.
        if (!$this->requiresDestination && !in_array(Craft::$app->getSites()->getPrimarySite()->id, $section->getSiteIds(), true)) {
            $this->requirePermission('accessPlugin-movie-importer');
            return;
        }

        if (!ImportAccess::allowed(Craft::$app->getUser()->getIdentity(), $section)) {
            throw new ForbiddenHttpException(Craft::t('movie-importer', 'You cannot import movies into this site.'));
        }
    }

    /**
     * The configured destination, or null if the plugin has not been set up yet
     * or the section it pointed at has since been deleted. Non-throwing so the
     * two cases can be told apart by a caller that wants to render rather than
     * refuse.
     */
    protected function destinationSection(): ?Section
    {
        $settings = Plugin::$plugin->getSettings()->resolved();

        if ($settings->defaultSectionId === null) {
            return null;
        }

        return Craft::$app->getEntries()->getSectionById($settings->defaultSectionId);
    }

    /**
     * The entries the given TMDB ids link to, keyed by TMDB id — one indexed
     * link query plus one entry query, whatever the number of ids.
     *
     * Omit trashed elements. Keep a null marker for unresolved live links.
     *
     * Entries are fetched with ->status(null) for the same reason ImportService
     * uses it: imports land disabled, and ElementQuery defaults to enabled-only,
     * so without it a freshly imported title would look unimported.
     *
     * @param list<int> $tmdbIds
     * @return array<int, Entry|null>
     */
    protected function linkedEntries(array $tmdbIds): array
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;

        $elementIds = LinkRecord::importedElementIds($tmdbIds, LinkRecord::TYPE_MOVIE, $siteId);

        if ($elementIds === []) {
            return [];
        }

        // Load the mapped values for authorization and refresh conflict checks.
        $entries = Entry::find()
            ->id(array_values($elementIds))
            ->siteId($siteId)
            ->status(null)
            ->indexBy('id')
            ->all();

        $unresolved = LinkRecord::liveTargets(array_diff($elementIds, array_keys($entries)));
        $linked = [];
        foreach ($elementIds as $tmdbId => $elementId) {
            if (isset($entries[$elementId]) || isset($unresolved[$elementId])) {
                $linked[$tmdbId] = $entries[$elementId] ?? null;
            }
        }

        return $linked;
    }

    /** Recheck stale tabs before review or submission. Status polling needs no TMDB key. */
    protected function setupFailure(string $reason = 'configuration'): ?Response
    {
        $issue = ImportAccess::setupIssue(Plugin::$plugin->getSettings()->resolved());
        return $issue ? $this->asFailure($issue, ['reason' => $reason]) : null;
    }

    protected function tmdbFailure(Throwable $error, ?int $movie = null): Response
    {
        $reason = ImportFailure::reason($error, $movie !== null);
        $data = ['reason' => $reason];
        if ($error instanceof TmdbRateLimitException) {
            $data['retryAfter'] = $error->retryAfter;
        }
        if ($reason !== 'not-found') {
            $data['reference'] = ImportFailure::report($movie === null ? 'search' : 'preview', $reason, $movie);
        }

        return $this->asFailure(ImportFailure::message($reason), $data);
    }

    /** Only the same, still-accessible target can confirm a successful import. */
    protected function completedEntry(ImportAttempt $attempt, ?Entry $entry, Settings $settings, User $actor): ?Entry
    {
        return $entry && $entry->id === (int)$attempt->elementId && ImportAccess::target($settings, $entry)
            && ImportAccess::writable($entry, $actor) ? $entry : null;
    }

    /**
     * Resolve a list of TMDB results into the consistent CP preview payload.
     * Poster and imported-link enrichment are deliberately best-effort: a
     * successful TMDB response still gives editors usable rows when either
     * supporting dependency is temporarily unavailable.
     *
     * @param list<MovieSearchResult> $movies
     * @return list<array{tmdbId:int,title:string,year:?string,poster:?string,overview:?string,imported:bool,editUrl:?string,blocked:bool,review:?string}>
     */
    protected function moviePreviews(array $movies): array
    {
        Plugin::$plugin->beginImageOperation();
        $linkedEntries = [];
        if ($movies !== []) {
            try {
                $linkedEntries = $this->linkedEntries(array_column($movies, 'tmdbId'));
            } catch (Throwable) {
                ImportFailure::report('links', 'lookup');
            }
        }

        $actor = Craft::$app->getUser()->getIdentity();
        $settings = Plugin::$plugin->getSettings()->resolved();
        return array_map(function (MovieSearchResult $movie) use ($linkedEntries, $actor, $settings): array {
            try {
                $poster = Plugin::$plugin->getTmdbConfig()->imageUrl($movie->posterPath, 'w92', 'poster');
            } catch (Throwable) {
                $poster = null;
            }

            $entry = $linkedEntries[$movie->tmdbId] ?? null;
            $imported = array_key_exists($movie->tmdbId, $linkedEntries);
            $blocked = $imported && (!$entry || !$actor || !ImportAccess::target($settings, $entry)
                || !ImportAccess::writable($entry, $actor));

            return [
                'tmdbId' => $movie->tmdbId,
                'title' => $movie->title,
                'year' => $movie->releaseDate !== null ? substr($movie->releaseDate, 0, 4) : null,
                'poster' => $poster,
                'overview' => $movie->overview,
                'imported' => $imported,
                'editUrl' => $blocked ? null : $entry?->getCpEditUrl(),
                'blocked' => $blocked,
                'review' => $entry && !$blocked ? ImportAccess::fingerprint($settings, $entry) : null,
            ];
        }, $movies);
    }
}
