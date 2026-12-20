<?php

namespace tinch\movieimporter\services;

final class MovieInput
{
    public const MAX_QUERY = 150;
    public const MAX_PASTE = 10000;

    /** Only canonical decimal IDs fit the signed integer column. Paste strips padding first. */
    public static function id(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }

        $digits = (string)$value;
        if (!preg_match('/^[1-9][0-9]{0,9}$/D', $digits)
            || (strlen($digits) === 10 && strcmp($digits, '2147483647') > 0)) {
            return null;
        }

        return (int)$digits;
    }
}
