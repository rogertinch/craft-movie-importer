<?php

namespace tinch\movieimporter\tmdb\dto;

trait NullifiesBlankStrings
{
    private static function releaseDate(mixed $date): ?string
    {
        if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)) {
            return null;
        }

        return checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]) ? $date : null;
    }

    /**
     * TMDB uses empty strings where a null would be more honest.
     */
    private static function nullify(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return ($value === null || $value === '') ? null : $value;
    }
}
