<?php

namespace tinch\movieimporter\tmdb\dto;

/**
 * One entry from a movie's images.logos array.
 *
 * Unlike poster_path and backdrop_path, TMDB designates no primary logo, so
 * MovieDetail::logoPath() chooses one from a list of these. The language is
 * what that choice turns on; voteAverage is carried because it is the ordering
 * TMDB already applied, and reading it back makes that ordering visible.
 */
final class Logo
{
    use NullifiesBlankStrings;

    public function __construct(
        public readonly string $filePath,
        public readonly ?string $language,
        public readonly float $voteAverage,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            filePath: (string)($data['file_path'] ?? ''),
            language: self::nullify($data['iso_639_1'] ?? null),
            voteAverage: (float)($data['vote_average'] ?? 0),
        );
    }
}
