<?php

namespace tinch\movieimporter\tmdb;

use GuzzleHttp\ClientInterface;
use RuntimeException;
use tinch\movieimporter\tmdb\dto\DownloadedImage;

final class ImageDownloader
{
    public const TIMEOUT = 15;
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/svg+xml' => 'svg',
    ];

    public function __construct(private readonly ClientInterface $client)
    {
    }

    public function download(string $url): DownloadedImage
    {
        // http_errors defaults on, so a 4xx/5xx throws a Guzzle exception here.
        $response = $this->client->request('GET', $url);

        $body = (string)$response->getBody();
        if ($body === '') {
            throw new RuntimeException("Empty response body for image {$url}.");
        }

        $extension = $this->extensionFor($response->getHeaderLine('Content-Type'), $url);

        $path = tempnam(sys_get_temp_dir(), 'tmdb-img-');
        if ($path === false || file_put_contents($path, $body) === false) {
            if ($path !== false) {
                @unlink($path);
            }
            throw new RuntimeException('Could not write downloaded image to a temp file.');
        }

        return new DownloadedImage($path, $extension);
    }

    private function extensionFor(string $contentType, string $url): string
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));
        if (isset(self::EXTENSIONS[$type])) {
            return self::EXTENSIONS[$type];
        }

        $fromUrl = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));
        return $fromUrl !== '' ? $fromUrl : 'jpg';
    }
}
