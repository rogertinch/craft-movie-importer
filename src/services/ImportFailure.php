<?php

namespace tinch\movieimporter\services;

use Craft;
use Throwable;
use tinch\movieimporter\tmdb\TmdbAuthException;
use tinch\movieimporter\tmdb\TmdbException;
use tinch\movieimporter\tmdb\TmdbNotFoundException;
use tinch\movieimporter\tmdb\TmdbRateLimitException;
use tinch\movieimporter\tmdb\TmdbTransientException;

final class ImportFailure
{
    /** Log only internal stage/reason codes and identifiers, never exception or field text. */
    public static function report(
        string $stage,
        string $reason,
        ?int $id = null,
        ?string $reference = null,
        ?int $attempt = null,
        ?int $delayMs = null,
    ): string {
        $reference ??= \craft\helpers\StringHelper::UUID();
        $context = "stage=$stage reason=$reason reference=$reference";
        if ($id !== null) {
            $context .= " tmdbId=$id";
        }
        if ($attempt !== null && $delayMs !== null) {
            $context .= " attempt=$attempt delayMs=$delayMs";
        }
        Craft::warning($context, __METHOD__);
        return $reference;
    }

    /** Only a request for a specific movie can confirm a missing record. */
    public static function reason(Throwable $error, bool $movie = false): string
    {
        return match (true) {
            $error instanceof TmdbAuthException => 'configuration',
            $error instanceof TmdbRateLimitException => 'throttled',
            $movie && $error instanceof TmdbNotFoundException => 'not-found',
            default => 'unavailable',
        };
    }

    public static function detailReason(Throwable $error): string
    {
        if ($error instanceof TmdbException && !$error instanceof TmdbTransientException
            && !$error instanceof TmdbAuthException && $error->getCode() === 0) {
            return 'invalid-response';
        }
        return self::reason($error, true);
    }

    public static function message(string $reason): string
    {
        return match ($reason) {
            'asset-move' => Craft::t('movie-importer', 'Saving this entry would move existing artwork. Ask an administrator to review restricted upload folders.'),
            'invalid-response' => Craft::t('movie-importer', 'TMDB returned invalid movie details. Check the movie ID before submitting again.'),
            'configuration' => Craft::t('movie-importer', 'Ask an administrator to check the TMDB API key.'),
            'throttled' => Craft::t('movie-importer', 'TMDB asked us to slow down. Try again later.'),
            'not-found' => Craft::t('movie-importer', 'TMDB has no record for this movie ID.'),
            default => Craft::t('movie-importer', 'TMDB is unavailable or returned an invalid response. Please try again.'),
        };
    }
}
