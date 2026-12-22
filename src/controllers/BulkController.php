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
        if ($failure = $this->setupFailure()) {
            return $failure;
        }

        $input = $this->request->getRequiredBodyParam('input');
        if (!is_string($input)) {
            return $this->asFailure(Craft::t('movie-importer', 'Pasted movies must be text.'), ['reason' => 'invalid']);
        }

        try {
            $rows = (new BulkInputParser())->parse($input);
        } catch (LengthException $e) {
            return $this->asFailure($this->inputMessage($e->getMessage()), ['reason' => 'invalid']);
        }

        return $this->asJson(['rows' => array_map(
            function (BulkInputRow $row): array {
                $data = $row->toArray();
                if ($row->error !== null) {
                    $data['reason'] = $row->error;
                    $data['error'] = $this->inputMessage($row->error);
                }
                return $data;
            },
            $rows,
        )]);
    }

    private function inputMessage(string $reason): string
    {
        return match ($reason) {
            'invalid-id' => Craft::t('movie-importer', 'TMDB IDs must be positive integers.'),
            'invalid-host' => Craft::t('movie-importer', 'Only themoviedb.org movie URLs are supported.'),
            'invalid-path' => Craft::t('movie-importer', 'TMDB URL must reference a movie.'),
            'empty-title' => Craft::t('movie-importer', 'Movie title cannot be empty.'),
            'long-title' => Craft::t('movie-importer', 'Enter a movie title of up to 150 characters.'),
            'too-many' => Craft::t('movie-importer', 'Paste no more than 50 movies at a time.'),
            'too-long' => Craft::t('movie-importer', 'Paste no more than 10,000 characters at a time.'),
            default => Craft::t('movie-importer', 'Pasted movies must be text.'),
        };
    }

    public function actionMovie(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        if ($failure = $this->setupFailure()) {
            return $failure;
        }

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
