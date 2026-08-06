<?php

namespace tinch\movieimporter\tmdb;

final class TmdbConfig
{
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
     * The image size names TMDB offers for a group ('poster' or 'backdrop').
     *
     * @return list<string>
     */
    public function sizes(string $group): array
    {
        return array_values($this->config()['images']["{$group}_sizes"] ?? []);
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
