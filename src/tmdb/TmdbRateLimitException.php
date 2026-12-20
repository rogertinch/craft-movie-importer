<?php

namespace tinch\movieimporter\tmdb;

class TmdbRateLimitException extends TmdbTransientException
{
    public function __construct(string $message, int $retryAfter = 1)
    {
        parent::__construct($message, $retryAfter, 429);
    }
}
