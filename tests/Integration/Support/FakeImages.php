<?php

namespace tinch\movieimporter\tests\Integration\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tmdb\ImageDownloader;

/**
 * Points Plugin::$plugin->getImageDownloader() at a REAL ImageDownloader whose
 * HTTP layer serves canned responses, so applyImages() writes a real temp file
 * and creates a real Craft asset without touching the network. Only the socket
 * is faked — mirroring FakeTmdb — which is what keeps the downloader's own
 * temp-file write and Content-Type -> extension derivation genuinely exercised.
 */
final class FakeImages
{
    /**
     * A response QUEUE rather than a single response, for two reasons: one
     * import can download three images, and the dedup test relies on an EMPTY
     * queue throwing when the code asks for a download it should not have made.
     */
    public static function inject(Response ...$responses): void
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);

        // Private since PHP 8.1 needs no setAccessible() — that call is itself
        // deprecated on 8.5. Same approach as FakeTmdb.
        (new \ReflectionProperty(Plugin::class, 'imageDownloader'))
            ->setValue(Plugin::$plugin, new ImageDownloader($client));
    }

    /**
     * A genuine 1x1 PNG. Craft indexes the saved asset and reads its
     * dimensions, so a stub body would fail there rather than in the code under
     * test.
     */
    public static function png(): string
    {
        return file_get_contents(__DIR__ . '/../../fixtures/pixel.png');
    }

    /**
     * Asset FILES do not roll back with the per-test DB transaction — only the
     * element rows do. Call this in beforeEach AS WELL AS afterEach:
     * ImportService sets avoidFilenameConflicts, so a single file left behind by
     * an interrupted run turns the next asset into "…-poster_1.png" and breaks
     * the filename assertion. Self-healing beats correct-only-on-a-clean-run.
     */
    public static function wipeUploads(): void
    {
        $dir = Seeder::uploadsPath();
        if (!is_dir($dir)) {
            return;
        }

        foreach (glob($dir . '/*') ?: [] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
}
