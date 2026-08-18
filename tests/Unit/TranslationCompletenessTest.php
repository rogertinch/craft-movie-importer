<?php

/**
 * Guards the same class of defect as TemplateTranslationCategoryTest, one step
 * further along. A call site can pass the literal 'movie-importer' category —
 * so it lexes and compiles correctly, and that test passes — and STILL have no
 * entry in src/translations/en/movie-importer.php. Craft::t() falls back to the
 * source string when a key is missing, so the screen renders perfectly in
 * English and the sentence is simply never offered for translation anywhere
 * else. Invisible here, broken wherever a third party ships a locale file for
 * this plugin — and this one is sold on a public store where they do.
 *
 * SCOPE: every template under src/templates (recursively) and every PHP file
 * under src (recursively). It was deliberately narrowed to four files when the
 * unified-mapping-table branch introduced it, because the translations file was
 * already incomplete and widening it then would have dragged unrelated cleanup
 * into that branch. The 2026-08-18 hardening pass closed the remaining gaps
 * (the CP nav page, the search panel, the image size and genre destination
 * selects), so the narrow scope is no longer buying anything and the guard now
 * covers what it should. Measured before widening: zero missing across src/.
 *
 * Files are read WHOLE, not line by line: a Craft::t( or |t( call wrapping its
 * category and literal across two lines is valid in both languages and would
 * have been silently skipped by a per-line scan.
 *
 * Unit, not integration: no Craft::t() call is made here and no Craft app is
 * booted. Sources are read as plain text and the translations file is
 * `require`d directly — it is a bare PHP array literal with no Craft
 * dependency of its own.
 */
it('has a translation entry for every literal movie-importer string in src', function () {
    $root = realpath(__DIR__ . '/../../src');
    $translations = require $root . '/translations/en/movie-importer.php';

    $missing = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

    foreach ($files as $path => $file) {
        $extension = $file->getExtension();

        if (!in_array($extension, ['twig', 'php'], true)) {
            continue;
        }

        // The catalogue can't be missing an entry for its own keys.
        if (realpath($path) === realpath($root . '/translations/en/movie-importer.php')) {
            continue;
        }

        $source = file_get_contents($path);

        $strings = $extension === 'twig'
            ? tct_twigTranslatedStrings($source)
            : tct_phpTranslatedStrings($source);

        foreach ($strings as $string) {
            if (!array_key_exists($string, $translations)) {
                $relative = ltrim(str_replace($root, '', realpath($path)), DIRECTORY_SEPARATOR);
                $missing[] = "{$relative} — no entry for \"{$string}\"";
            }
        }
    }

    expect(array_values(array_unique($missing)))->toBe([]);
});

/**
 * Every `"literal"|t('movie-importer')` (or `|translate(...)`, the filter's
 * other registered name) in a Twig source. Only the double-quoted-literal form
 * is matched, which is what every call site in these templates uses; a bare
 * variable piped through `|t()` (e.g. `warning|t('movie-importer')`) carries no
 * literal string to check. `/s` so a call split across lines still matches.
 *
 * @return list<string>
 */
function tct_twigTranslatedStrings(string $source): array
{
    preg_match_all(
        '/"((?:[^"\\\\]|\\\\.)*)"\s*\|\s*(?:t|translate)\s*\(\s*[\'"]movie-importer[\'"]\s*\)/us',
        $source,
        $matches,
    );

    return $matches[1];
}

/**
 * Every `Craft::t('movie-importer', 'literal', ...)` in a PHP source. Only the
 * single-quoted-literal form is matched; a variable second argument (e.g.
 * `Craft::t('movie-importer', $label)` for MovieDetail::mappablePaths() labels,
 * or `substr(...)` for role labels) is skipped deliberately — there is no
 * literal to check, and both are covered by their own tests. `/s` so a call
 * split across lines still matches.
 *
 * @return list<string>
 */
function tct_phpTranslatedStrings(string $source): array
{
    preg_match_all(
        '/Craft::t\s*\(\s*[\'"]movie-importer[\'"]\s*,\s*\'((?:[^\'\\\\]|\\\\.)*)\'/us',
        $source,
        $matches,
    );

    return $matches[1];
}
