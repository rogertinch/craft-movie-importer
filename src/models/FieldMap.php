<?php

namespace tinch\movieimporter\models;

use tinch\movieimporter\tmdb\dto\MovieDetail;

final class FieldMap
{
    /**
     * @param array<string, string> $map Craft field handle => TMDB path
     */
    private function __construct(private readonly array $map)
    {
    }

    public static function fromArray(array $config): self
    {
        $allowed = array_keys(MovieDetail::mappablePaths());
        $clean = [];

        foreach ($config as $handle => $path) {
            $handle = (string)$handle;
            $path = is_string($path) ? trim($path) : '';

            if ($handle === '' || $path === '' || !in_array($path, $allowed, true)) {
                continue;
            }

            $clean[$handle] = $path;
        }

        return new self($clean);
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return $this->map;
    }

    public function pathFor(string $fieldHandle): ?string
    {
        return $this->map[$fieldHandle] ?? null;
    }

    /**
     * @return list<string>
     */
    public function handles(): array
    {
        return array_keys($this->map);
    }

    public function isEmpty(): bool
    {
        return $this->map === [];
    }
}
