<?php

namespace tinch\movieimporter\controllers;

use Craft;
use LengthException;
use Throwable;
use tinch\movieimporter\models\BulkInputRow;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\services\BulkInputParser;
use tinch\movieimporter\services\MovieInput;
use yii\web\Response;

class BulkController extends BaseController
{
    public function actionParse(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $input = $this->request->getRequiredBodyParam('input');
        if (!is_string($input)) {
            return $this->asFailure(Craft::t('movie-importer', 'Pasted movies must be text.'), ['reason' => 'invalid']);
        }

        try {
            $rows = (new BulkInputParser())->parse($input);
        } catch (LengthException $e) {
            return $this->asFailure(Craft::t('movie-importer', $e->getMessage()), ['reason' => 'invalid']);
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

        $tmdbId = MovieInput::id($this->request->getRequiredBodyParam('tmdbId'));
        if ($tmdbId === null) {
            return $this->asFailure(Craft::t('movie-importer', 'A valid TMDB ID is required.'), ['reason' => 'invalid']);
        }

        try {
            $movie = Plugin::$plugin->getTmdb()->getMoviePreview($tmdbId);
        } catch (Throwable $e) {
            return $this->tmdbFailure($e, $tmdbId);
        }

        return $this->asJson(['movie' => $this->moviePreviews([$movie])[0]]);
    }
}
