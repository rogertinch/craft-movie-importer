<?php

namespace tinch\movieimporter\tmdb;

use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use tinch\movieimporter\tmdb\dto\DownloadedImage;

final class ImageDownloader
{
    public const TIMEOUT = 15;
    public const MAX_BYTES = 20 * 1024 * 1024;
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

    public function download(string $url, bool $allowSvg = false): DownloadedImage
    {
        if (!preg_match('~\Ahttps://image\.tmdb\.org/t/p/(?:original|[wh][1-9][0-9]*)/[\w-]+\.[a-zA-Z0-9]+\z~', $url)) {
            throw new RuntimeException('Unexpected TMDB image URL.');
        }

        $deadline = hrtime(true) + self::TIMEOUT * 1_000_000_000;
        $limit = self::MAX_BYTES;
        $response = $this->client->request('GET', $url, [
            // cURL may buffer even with stream enabled. Reject a known
            // oversized body before transfer and abort unknown lengths in flight.
            'on_headers' => function ($headers) use (&$limit, $allowSvg) {
                if ($headers instanceof ResponseInterface) {
                    [, , $limit] = $this->metadata($headers, $allowSvg);
                }
            },
            'progress' => static function ($total, $received) use (&$limit, $deadline) {
                if ($received > $limit || hrtime(true) > $deadline) {
                    throw new RuntimeException('Image transfer stopped.');
                }
            },
            'stream' => true, 'allow_redirects' => false, 'decode_content' => false,
            'timeout' => self::TIMEOUT, 'connect_timeout' => 5, 'read_timeout' => 5,
        ]);
        $path = null;
        $complete = false;
        try {
            // Custom transports need not invoke either callback.
            [$type, $extension, $limit, $length] = $this->metadata($response, $allowSvg);
            $path = tempnam(sys_get_temp_dir(), 'tmdb-img-');
            if (!$path) {
                throw new RuntimeException('Cannot create an image file.');
            }
            $this->copy($response, $path, $limit, $length, $deadline);
            if ($extension === 'svg') {
                ImageValidation::staticLogo($path);
            } else {
                ImageValidation::raster($path, $type);
            }
            $complete = true;
            return new DownloadedImage($path, $extension);
        } finally {
            if (!$complete && $path && is_file($path)) {
                unlink($path);
            }
            $response->getBody()->close();
        }
    }

    /** @return array{string, string, int, string} */
    private function metadata(ResponseInterface $response, bool $allowSvg): array
    {
        $type = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
        $extension = self::EXTENSIONS[$type] ?? null;
        if ($response->getStatusCode() !== 200 || !$extension || ($extension === 'svg' && !$allowSvg)) {
            throw new RuntimeException('Unsupported image response.');
        }
        $limit = $extension === 'svg' ? 1024 * 1024 : self::MAX_BYTES;
        $length = $response->getHeaderLine('Content-Length');
        if ($length !== '' && (!ctype_digit($length) || (int)$length > $limit)) {
            throw new RuntimeException('Invalid image length.');
        }
        return [$type, $extension, $limit, $length];
    }

    private function copy(ResponseInterface $response, string $path, int $limit, string $length, int $deadline): void
    {
        $file = fopen($path, 'wb');
        if (!$file) {
            throw new RuntimeException('Cannot open temporary file.');
        }
        try {
            $body = $response->getBody();
            $bytes = 0;
            while (!$body->eof()) {
                $chunk = $body->read(65536);
                $bytes += strlen($chunk);
                if (hrtime(true) > $deadline || $bytes > $limit || ($chunk === '' && !$body->eof())
                    || fwrite($file, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('Image transfer stopped.');
                }
            }
            if (!$bytes || ($length !== '' && (int)$length !== $bytes) || !fflush($file)) {
                throw new RuntimeException('Incomplete image transfer.');
            }
        } finally {
            fclose($file);
        }
    }
}
