<?php

namespace tinch\movieimporter\tmdb\dto;

final class MovieSearchResult
{
    public function __construct(
        public readonly int $tmdbId,
        public readonly string $title,
        public readonly ?string $releaseDate,
        public readonly ?string $posterPath,
        public readonly ?string $overview,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            tmdbId: (int)$data['id'],
            title: (string)($data['title'] ?? ''),
            releaseDate: self::nullify($data['release_date'] ?? null),
            posterPath: self::nullify($data['poster_path'] ?? null),
            overview: self::nullify($data['overview'] ?? null),
        );
    }

    /**
     * TMDB uses empty strings where a null would be more honest.
     */
    private static function nullify(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return ($value === null || $value === '') ? null : $value;
    }
}
