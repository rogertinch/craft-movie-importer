<?php

namespace tinch\movieimporter\tmdb;

/** A read may be retried. Never attach the original request, URI or response. */
class TmdbTransientException extends TmdbException
{
    public function __construct(string $message, public readonly ?int $retryAfter = null, int $status = 0)
    {
        parent::__construct($message, $status);
    }
}
