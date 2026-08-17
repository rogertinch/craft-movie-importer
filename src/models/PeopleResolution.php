<?php

namespace tinch\movieimporter\models;

/**
 * The result of resolving a movie's credits to Craft person entry ids, keyed by
 * the movie-side field handle each role slot writes to, plus any per-person
 * warnings. Craft-free (ints and strings only), like GenreResolution.
 */
final class PeopleResolution
{
    /**
     * @param array<string, list<int>> $idsByHandle Craft field handle => person element ids
     * @param list<string> $warnings
     */
    public function __construct(
        public readonly array $idsByHandle,
        public readonly array $warnings,
    ) {
    }
}
