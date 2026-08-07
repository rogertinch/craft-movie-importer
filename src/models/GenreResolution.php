<?php

namespace tinch\movieimporter\models;

/**
 * The result of resolving a movie's TMDB genres to Craft entry ids:
 * the related element ids plus any per-genre warnings. Craft-free (holds only
 * ints and strings) so it stays in the isolated model layer.
 */
final class GenreResolution
{
    /**
     * @param list<int> $ids
     * @param list<string> $warnings
     */
    public function __construct(
        public readonly array $ids,
        public readonly array $warnings,
    ) {
    }
}
