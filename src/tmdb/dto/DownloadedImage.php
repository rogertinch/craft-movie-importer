<?php

namespace tinch\movieimporter\tmdb\dto;

final class DownloadedImage
{
    public function __construct(
        public readonly string $path,
        public readonly string $extension,
    ) {
    }
}
