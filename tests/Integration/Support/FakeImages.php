<?php

namespace tinch\movieimporter\tests\Integration\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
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
     * Captured by Guzzle's history middleware on the last inject()ed client.
     * MockHandler discards the request it was asked to serve — it only ever
     * looks at the response queue — so this is the ONLY place the requested
     * URL (and therefore which TMDB path/size the caller resolved for each
     * image type) is observable at all.
     *
     * @var list<\GuzzleHttp\Psr7\Request>
     */
    private static array $history = [];

    /**
     * A response QUEUE rather than a single response, for two reasons: one
     * import can download three images, and the dedup test relies on an EMPTY
     * queue throwing when the code asks for a download it should not have made.
     */
    public static function inject(Response ...$responses): void
    {
        // Reset per call, not per test, so a test that injects twice (e.g. the
        // dedup re-import) can still isolate the second batch of requests.
        self::$history = [];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history(self::$history));
        $client = new Client(['handler' => $stack]);

        // Private since PHP 8.1 needs no setAccessible() — that call is itself
        // deprecated on 8.5. Same approach as FakeTmdb.
        (new \ReflectionProperty(Plugin::class, 'imageDownloader'))
            ->setValue(Plugin::$plugin, new ImageDownloader($client));
    }

    /**
     * The URL of every request made since the last inject() call, in request
     * order. This is what lets a test tell posterPath/posterSize apart from
     * backdropPath/backdropSize — the asset filename and links row are both
     * keyed by $type, not by which TMDB field or setting supplied the value,
     * so a swap between two types is otherwise invisible to every assertion.
     *
     * @return list<string>
     */
    public static function requestedUrls(): array
    {
        return array_map(static fn($tx) => (string)$tx['request']->getUri(), self::$history);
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
     * A canned 200 PNG response built from png(). Every image-import test that
     * wants a successful download injects exactly this response shape;
     * centralising it here is what keeps a change to it a one-line edit
     * instead of a repo-wide find/replace.
     *
     * The `image/png` content type is load-bearing, not incidental: the
     * fixture's poster_path ends ".jpg", and ImageImportTest's extension test
     * asserts the stored asset is ".png" precisely because the header and the
     * URL disagree. Serving image/jpeg here would make that test pass whether
     * ImageDownloader read the header or the path — i.e. prove nothing.
     */
    public static function pngResponse(): Response
    {
        return new Response(200, ['Content-Type' => 'image/png'], self::png());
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
