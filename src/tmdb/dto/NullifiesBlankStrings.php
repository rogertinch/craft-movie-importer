<?php

namespace tinch\movieimporter\tmdb\dto;

trait NullifiesBlankStrings
{
    /**
     * TMDB uses empty strings where a null would be more honest.
     */
    private static function nullify(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return ($value === null || $value === '') ? null : $value;
    }
}
