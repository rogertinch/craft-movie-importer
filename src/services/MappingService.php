<?php

namespace tinch\movieimporter\services;

use tinch\movieimporter\models\FieldMap;
use tinch\movieimporter\tmdb\dto\MovieDetail;

final class MappingService
{
    /**
     * Resolve a movie against a field map.
     *
     * Paths whose TMDB value is null are omitted rather than written as
     * null, so an import never blanks a field an editor filled in by hand.
     *
     * @return array<string, string|int|float> field handle => value
     */
    public function resolveScalars(MovieDetail $movie, FieldMap $map): array
    {
        $resolved = [];

        foreach ($map->toArray() as $handle => $path) {
            $value = $movie->get($path);

            if ($value === null) {
                continue;
            }

            $resolved[$handle] = $value;
        }

        return $resolved;
    }
}
