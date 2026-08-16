<?php

namespace tinch\movieimporter\tmdb\dto;

/**
 * One entry from a movie's images.logos array.
 *
 * Unlike poster_path and backdrop_path, TMDB designates no primary logo, so
 * MovieDetail::logoPath() chooses one from a list of these. The language is
 * what that choice turns on; voteAverage is carried but not currently read by
 * any selection logic — it is deliberate groundwork for a deferred phase that
 * lets an editor pick among logos in the CP, so don't delete it as dead code.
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
