<?php

namespace tinch\movieimporter\tmdb\dto;

final class MovieDetail
{
    use NullifiesBlankStrings;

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
        /** @var list<Genre> */
        public readonly array $genres,
        /** @var list<Logo> */
        public readonly array $logos,
        public readonly ?int $voteCount,
        public readonly ?int $budget,
        public readonly ?int $revenue,
        public readonly ?string $status,
        public readonly ?string $homepage,
        public readonly ?string $originalLanguage,
        /** @var list<Credit> */
        public readonly array $credits,
    ) {
    }

    /** @return list<array> */
    private static function namedRows(mixed $rows): array
    {
        return array_values(array_filter(is_array($rows) ? $rows : [], static fn($row) =>
            is_array($row) && is_int($row['id'] ?? null) && $row['id'] > 0 && $row['id'] <= 2147483647
            && self::nullify($row['name'] ?? null) !== null
        ));
    }

    public static function fromArray(array $data): self
    {
        return new self(
            tmdbId: (int)$data['id'],
            title: (string)($data['title'] ?? ''),
            originalTitle: self::nullify($data['original_title'] ?? null),
            overview: self::nullify($data['overview'] ?? null),
            releaseDate: self::releaseDate($data['release_date'] ?? null),
            runtime: isset($data['runtime']) ? (int)$data['runtime'] : null,
            tagline: self::nullify($data['tagline'] ?? null),
            voteAverage: isset($data['vote_average']) ? (float)$data['vote_average'] : null,
            posterPath: self::nullify($data['poster_path'] ?? null),
            backdropPath: self::nullify($data['backdrop_path'] ?? null),
            imdbId: self::nullify($data['imdb_id'] ?? null),
            genres: array_map(Genre::fromArray(...), self::namedRows($data['genres'] ?? [])),
            logos: self::logosFrom($data),
            voteCount: isset($data['vote_count']) ? (int)$data['vote_count'] : null,
            budget: self::nullifyZero($data['budget'] ?? null),
            revenue: self::nullifyZero($data['revenue'] ?? null),
            status: self::nullify($data['status'] ?? null),
            homepage: self::nullify($data['homepage'] ?? null),
            originalLanguage: self::nullify($data['original_language'] ?? null),
            credits: self::creditsFrom($data),
        );
    }

    /**
     * TMDB reports an unknown budget or revenue as 0 rather than null, and does
     * so often. Mapping that literally would write "0" over whatever an editor
     * entered by hand, so treat it as absent and let MappingService omit it.
     *
     * Deliberately not applied to vote_average or vote_count, where zero is a
     * truthful reading rather than a missing figure.
     */
    private static function nullifyZero(mixed $value): ?int
    {
        return ($value === null || (int)$value === 0) ? null : (int)$value;
    }

    /**
     * TMDB puts no logo_path on the movie record — only images.logos, which
     * arrives because getMovie() sends append_to_response=images. Entries with
     * no usable file_path are dropped here so logoPath() never has to guard
     * against them.
     *
     * @return list<Logo>
     */
    private static function logosFrom(array $data): array
    {
        $logos = [];

        $rows = $data['images']['logos'] ?? [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row) || !is_string($row['file_path'] ?? null)) {
                continue;
            }

            $logo = Logo::fromArray($row);

            if ($logo->filePath !== '') {
                $logos[] = $logo;
            }
        }

        return $logos;
    }

    /**
     * Credits arrive because getMovie() sends append_to_response=credits.
     * Credits with no person id or no name are dropped here so creditsForRole()
     * never has to guard against them, mirroring logosFrom().
     *
     * @return list<Credit>
     */
    private static function creditsFrom(array $data): array
    {
        $credits = [];

        foreach (['cast', 'crew'] as $kind) {
            foreach (self::namedRows($data['credits'][$kind] ?? []) as $row) {
                $credits[] = $kind === 'cast' ? Credit::cast($row) : Credit::crew($row);
            }
        }

        return $credits;
    }

    /**
     * The credits to import into one role slot, in TMDB's own order.
     *
     * Deduplicated by person id and only then limited: the same person id
     * appears up to twice within a single department (measured 2026-08-17), so
     * limiting first could return fewer distinct people than asked for.
     *
     * Cast is not re-sorted — TMDB emits it in ascending billing order already,
     * the same property phase 6 relied on for logos. Crew carries no order
     * field at all, so a crew slot is payload order by necessity.
     *
     * @return list<Credit>
     */
    public function creditsForRole(string $role, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $seen = [];
        $out = [];

        foreach ($this->credits as $credit) {
            if (!$credit->matchesRole($role) || isset($seen[$credit->personId])) {
                continue;
            }

            $seen[$credit->personId] = true;
            $out[] = $credit;

            if (count($out) === $limit) {
                break;
            }
        }

        return $out;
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
            'vote_count' => $this->voteCount,
            'budget' => $this->budget,
            'revenue' => $this->revenue,
            'status' => $this->status,
            'homepage' => $this->homepage,
            'original_language' => $this->originalLanguage,
            'imdb_id' => $this->imdbId,
            default => null,
        };
    }

    /**
     * The relative path of the logo to import, or null when none fits.
     *
     * TMDB designates no primary logo the way it does poster_path, so this
     * chooses: the site language, then English, then whatever TMDB ranks first
     * in any language. Candidates are walked in payload order because TMDB
     * already sorts them by vote_average descending — re-sorting would discard
     * that ranking for no gain.
     *
     * The final step must not exclude language-neutral logos: measured
     * 2026-08-16, "Eddie Izzard: Glorious" has two logos and both are
     * language-neutral, so filtering them out would import nothing for it.
     */
    public function logoPath(?string $language): ?string
    {
        foreach ([self::primarySubtag($language), 'en'] as $wanted) {
            if ($wanted === null) {
                continue;
            }

            foreach ($this->logos as $logo) {
                if (self::primarySubtag($logo->language) === $wanted) {
                    return $logo->filePath;
                }
            }
        }

        return $this->logos[0]->filePath ?? null;
    }

    /**
     * The language part of a locale, lowercased: 'en-US' and 'EN' both give
     * 'en'. Applied to both sides of the comparison rather than only the
     * caller's argument — TMDB emits bare two-letter codes today, and
     * normalising one side alone would break silently if that ever changed.
     *
     * A blank or missing language gives null, which the loop above skips, so a
     * language-neutral logo can never satisfy a request for a real language.
     */
    private static function primarySubtag(?string $language): ?string
    {
        if ($language === null || trim($language) === '') {
            return null;
        }

        return strtolower(explode('-', trim($language))[0]);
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
            'status' => 'Status',
            'release_date' => 'Release date',
            'runtime' => 'Runtime (minutes)',
            'original_language' => 'Original language',
            'budget' => 'Budget',
            'revenue' => 'Revenue',
            'homepage' => 'Homepage',
            'vote_average' => 'TMDB rating',
            'vote_count' => 'TMDB vote count',
            'imdb_id' => 'IMDb ID',
            'id' => 'TMDB ID',
        ];
    }
}
