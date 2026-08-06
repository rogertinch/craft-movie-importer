<?php

namespace tinch\movieimporter\jobs;

use Craft;
use craft\queue\BaseJob;
use tinch\movieimporter\models\ImportResult;
use tinch\movieimporter\Plugin;

class ImportMovieJob extends BaseJob
{
    public int $tmdbId;
    public ?string $movieTitle = null;

    public function execute($queue): void
    {
        $result = Plugin::$plugin->getImport()->import($this->tmdbId);

        foreach ($result->warnings as $warning) {
            Craft::warning("TMDB import {$this->tmdbId}: {$warning}", __METHOD__);
        }

        if ($result->status === ImportResult::STATUS_FAILED) {
            throw new \RuntimeException($result->error ?? 'Import failed.');
        }

        if ($result->status === ImportResult::STATUS_NOT_FOUND) {
            // A missing TMDB ID is a data problem, not a transient one.
            // Log it and let the job succeed so retries do not pile up.
            Craft::warning("TMDB import {$this->tmdbId}: not found", __METHOD__);
        }
    }

    protected function defaultDescription(): ?string
    {
        return $this->movieTitle !== null
            ? "Importing \"{$this->movieTitle}\" from TMDB"
            : "Importing TMDB movie {$this->tmdbId}";
    }
}
