<?php

namespace tinch\movieimporter\tmdb;

class TmdbRateLimitException extends TmdbException
{
    public function __construct(string $message, public readonly int $retryAfter = 1)
    {
        parent::__construct($message);
    }
}
