<?php

namespace tinch\movieimporter\controllers;

use Craft;
use LengthException;
use Throwable;
use tinch\movieimporter\models\BulkInputRow;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\services\BulkInputParser;
use tinch\movieimporter\tmdb\TmdbNotFoundException;
use tinch\movieimporter\tmdb\TmdbRateLimitException;
use yii\web\Response;

class BulkController extends BaseController
{
    public function actionParse(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $input = $this->request->getRequiredBodyParam('input');
        if (!is_string($input)) {
            return $this->asFailure('Pasted movies must be text.');
        }

        try {
            $rows = (new BulkInputParser())->parse($input);
        } catch (LengthException $e) {
            return $this->asFailure($e->getMessage());
        }

        return $this->asJson(['rows' => array_map(
            static fn(BulkInputRow $row): array => $row->toArray(),
            $rows,
        )]);
    }

    public function actionMovie(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $rawTmdbId = $this->request->getRequiredBodyParam('tmdbId');
        if (!is_scalar($rawTmdbId) || preg_match('/^[1-9]\d*$/D', (string)$rawTmdbId) !== 1) {
            return $this->asFailure('A valid TMDB ID is required.');
        }

        $normalizedTmdbId = ltrim((string)$rawTmdbId, '0');
        if (strlen($normalizedTmdbId) > strlen((string)PHP_INT_MAX)
            || (strlen($normalizedTmdbId) === strlen((string)PHP_INT_MAX)
                && strcmp($normalizedTmdbId, (string)PHP_INT_MAX) > 0)) {
            return $this->asFailure('A valid TMDB ID is required.');
        }
        $tmdbId = (int)$normalizedTmdbId;

        try {
            $movie = Plugin::$plugin->getTmdb()->getMoviePreview($tmdbId);
        } catch (TmdbNotFoundException $e) {
            return $this->asFailure($e->getMessage());
        } catch (TmdbRateLimitException $e) {
            Craft::error("TMDB movie preview failed: {$e->getMessage()}", __METHOD__);

            return $this->asFailure($e->getMessage(), ['retryAfter' => $e->retryAfter]);
        } catch (Throwable $e) {
            Craft::error("TMDB movie preview failed: {$e->getMessage()}", __METHOD__);

            return $this->asFailure($e->getMessage());
        }

        return $this->asJson(['movie' => $this->moviePreviews([$movie])[0]]);
    }
}
