<?php

namespace tinch\movieimporter\tmdb;

final class TmdbConfig
{
    /**
     * What TMDB offered per group when this was written, for use when the live
     * /configuration payload is unavailable.
     *
     * Kept here rather than at the call site: this class is the one that knows
     * TMDB's image vocabulary, and a caller rendering a <select> should not have
     * to carry a second, drifting copy of it.
     *
     * @var array<string, list<string>>
     */
    private const FALLBACK_SIZES = [
        'poster' => ['w92', 'w154', 'w185', 'w342', 'w500', 'w780', 'original'],
        'backdrop' => ['w300', 'w780', 'w1280', 'original'],
        'logo' => ['w45', 'w92', 'w154', 'w185', 'w300', 'w500', 'original'],
        'profile' => ['w45', 'w185', 'h632', 'original'],
    ];

    private ?array $config = null;

    /**
     * @param callable|null $cache function(string $key, callable $generate): array
     */
    public function __construct(
        private readonly TmdbClient $client,
        private $cache = null,
    ) {
    }

    /**
     * Build an absolute TMDB image URL from a relative path.
     *
     * TMDB documents that base URLs and available sizes come from the
     * configuration endpoint rather than being hardcoded.
     */
    public function imageUrl(?string $path, string $size = 'w500', string $group = 'poster'): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $images = $this->config()['images'] ?? [];
        $base = $images['secure_base_url'] ?? 'https://image.tmdb.org/t/p/';
        $available = $images["{$group}_sizes"] ?? [];

        if (!in_array($size, $available, true)) {
            $size = 'original';
        }

        return $base . $size . $path;
    }

    /**
     * The image size names TMDB offers for a group ('poster', 'backdrop' or 'logo').
     *
     * @return list<string>
     */
    public function sizes(string $group): array
    {
        return array_values($this->config()['images']["{$group}_sizes"] ?? []);
    }

    /**
     * The size names to offer when the live configuration cannot be read.
     * Callers still decide when to fall back — this only says what to fall back
     * to.
     *
     * @return list<string>
     */
    public static function fallbackSizes(string $group): array
    {
        return self::FALLBACK_SIZES[$group] ?? [];
    }

    private function config(): array
    {
        if ($this->config !== null) {
            return $this->config;
        }

        $generate = fn(): array => $this->client->getConfiguration();

        $this->config = $this->cache !== null
            ? ($this->cache)('movie-importer:tmdb-config', $generate)
            : $generate();

        return $this->config;
    }
}
