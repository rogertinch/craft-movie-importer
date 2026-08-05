<?php

namespace tinch\movieimporter\tmdb\dto;

final class MovieDetail
{
    public function __construct(
        public readonly int $tmdbId,
        public readonly string $title,
        public readonly ?string $originalTitle,
        public readonly ?string $overview,
        public readonly ?string $releaseDate,
        public readonly ?int $runtime,
        public readonly ?string $tagline,
        public readonly ?float $voteAverage,
        public readonly ?string $posterPath,
        public readonly ?string $backdropPath,
        public readonly ?string $imdbId,
        /** @var list<string> */
        public readonly array $genres,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            tmdbId: (int)$data['id'],
            title: (string)($data['title'] ?? ''),
            originalTitle: self::nullify($data['original_title'] ?? null),
            overview: self::nullify($data['overview'] ?? null),
            releaseDate: self::nullify($data['release_date'] ?? null),
            runtime: isset($data['runtime']) ? (int)$data['runtime'] : null,
            tagline: self::nullify($data['tagline'] ?? null),
            voteAverage: isset($data['vote_average']) ? (float)$data['vote_average'] : null,
            posterPath: self::nullify($data['poster_path'] ?? null),
            backdropPath: self::nullify($data['backdrop_path'] ?? null),
            imdbId: self::nullify($data['imdb_id'] ?? null),
            genres: array_values(array_map(
                static fn(array $genre): string => (string)$genre['name'],
                $data['genres'] ?? [],
            )),
        );
    }

    /**
     * Resolve a TMDB field name to its value. This is the contract the
     * field-mapping UI writes against, so the accepted paths are the
     * snake_case keys TMDB itself uses.
     */
    public function get(string $path): string|int|float|null
    {
        return match ($path) {
            'id' => $this->tmdbId,
            'title' => $this->title,
            'original_title' => $this->originalTitle,
            'overview' => $this->overview,
            'release_date' => $this->releaseDate,
            'runtime' => $this->runtime,
            'tagline' => $this->tagline,
            'vote_average' => $this->voteAverage,
            'imdb_id' => $this->imdbId,
            default => null,
        };
    }

    /**
     * Paths offered in the mapping UI, in display order.
     *
     * @return array<string, string> path => human label
     */
    public static function mappablePaths(): array
    {
        return [
            'title' => 'Title',
            'original_title' => 'Original title',
            'tagline' => 'Tagline',
            'overview' => 'Overview',
            'release_date' => 'Release date',
            'runtime' => 'Runtime (minutes)',
            'vote_average' => 'TMDB rating',
            'imdb_id' => 'IMDb ID',
            'id' => 'TMDB ID',
        ];
    }

    private static function nullify(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return ($value === null || $value === '') ? null : $value;
    }
}
