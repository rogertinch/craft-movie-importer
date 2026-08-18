<?php

/**
 * Guards the same class of defect as TemplateTranslationCategoryTest, one
 * step further: a call site can pass the literal 'movie-importer' category
 * (so it lexes and compiles correctly) and STILL have no entry in
 * src/translations/en/movie-importer.php. Craft::t() falls back to the
 * source string when a key is missing (View.php / MessageSource behaviour),
 * so the screen renders perfectly in English and the sentence is simply
 * never offered for translation in any other locale — invisible here,
 * broken wherever a third party ships a locale file for this plugin.
 *
 * Scope is deliberately narrow: only the four files this branch (the
 * unified-mapping-table refactor) rewrote —
 *   - src/templates/settings.twig
 *   - src/templates/_settings/_map-table.twig
 *   - src/templates/_settings/_map-row.twig
 *   - src/services/MappingOptionsBuilder.php
 * — not every template and PHP call site in src/. The translations file was
 * ALREADY incomplete before this branch touched anything (StatusController's
 * messages, index.twig, _search-modal.twig and the rest carry gaps of their
 * own), and widening this scan to cover them would drag unrelated cleanup
 * into a branch that didn't create those gaps. This is a choice, not an
 * oversight — if a future change touches one of those other files, it
 * deserves its own completeness pass (or this scan's file list grows to
 * include it).
 *
 * Unit, not integration: no Craft::t() call is made here, no Craft app is
 * booted. The four files are read as plain text and the translations array
 * is `require`d directly — it's a bare PHP array literal with no Craft
 * dependency of its own.
 */
it('has a translation entry for every literal movie-importer string in the files this branch owns', function () {
    $translations = require __DIR__ . '/../../src/translations/en/movie-importer.php';

    $files = [
        'templates/settings.twig' => 'twig',
        'templates/_settings/_map-table.twig' => 'twig',
        'templates/_settings/_map-row.twig' => 'twig',
        'services/MappingOptionsBuilder.php' => 'php',
    ];

    $missing = [];

    foreach ($files as $relativePath => $kind) {
        $path = __DIR__ . '/../../src/' . $relativePath;
        $lines = file($path);

        foreach ($lines as $index => $line) {
            $strings = $kind === 'twig'
                ? tct_extractTwigTranslatedStrings($line)
                : tct_extractPhpTranslatedStrings($line);

            foreach ($strings as $string) {
                if (!array_key_exists($string, $translations)) {
                    $missing[] = "{$relativePath}:" . ($index + 1) . " — no entry for \"{$string}\"";
                }
            }
        }
    }

    expect($missing)->toBe([]);
});

/**
 * Every `"literal"|t('movie-importer')` (or `|translate(...)`, the filter's
 * other registered name) on one line of a Twig template. Only the
 * double-quoted-literal form is matched — every call site in these three
 * templates uses it (verified by grep before writing this), and a bare
 * variable piped through `|t()` (e.g. `warning|t('movie-importer')`, which
 * _map-row.twig also has for its already-translated $warning value) carries
 * no literal string to check here.
 *
 * @return list<string>
 */
function tct_extractTwigTranslatedStrings(string $line): array
{
    if (preg_match_all(
        '/"((?:[^"\\\\]|\\\\.)*)"\s*\|\s*(?:t|translate)\s*\(\s*[\'"]movie-importer[\'"]\s*\)/u',
        $line,
        $matches,
    ) === 0) {
        return [];
    }

    return $matches[1];
}

/**
 * Every `Craft::t('movie-importer', 'literal', ...)` on one line of a PHP
 * file. Only the single-quoted-literal form is matched, matching every
 * literal call site in MappingOptionsBuilder.php; a variable second argument
 * (e.g. `Craft::t('movie-importer', $label)` for MovieDetail::mappablePaths()
 * labels, or `Craft::t('movie-importer', substr(...))` for role labels) is
 * skipped deliberately — there is no literal string to check, and both are
 * covered by their own tests elsewhere (MovieDetailTest, PeopleMapTest-style
 * role coverage) rather than this one.
 *
 * @return list<string>
 */
function tct_extractPhpTranslatedStrings(string $line): array
{
    if (preg_match_all(
        '/Craft::t\s*\(\s*[\'"]movie-importer[\'"]\s*,\s*\'((?:[^\'\\\\]|\\\\.)*)\'/u',
        $line,
        $matches,
    ) === 0) {
        return [];
    }

    return $matches[1];
}
