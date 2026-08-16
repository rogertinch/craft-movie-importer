<?php

/**
 * Guards a defect class that shipped on the logo-import branch and that the
 * ENTIRE test suite passed with, in both suites, at every level.
 *
 * A smart quote around a translation category — `|t(‘movie-importer’)` instead
 * of `|t('movie-importer')` — is not a Twig syntax error. Twig's name token
 * accepts high bytes (`[a-zA-Z_\x7f-\xff]`), so U+2018/U+2019 begin a valid
 * identifier: the argument lexes as the expression `‘movie - importer’` and
 * compiles to `(($context["‘movie"] ?? null) - ($context["importer’"] ?? null))`
 * — verified in Craft's compiled template cache, not inferred — which is
 * `null - null`, i.e. the integer 0.
 *
 * `Craft::t(0, $message)` then falls back to the source string, so the page
 * renders perfectly in English and the sentence is permanently untranslatable
 * in every other locale. That is the same failure mode the project already
 * records for missing translation entries: invisible on an English site,
 * broken everywhere else — and this plugin ships to a public store where third
 * parties write the locale files.
 *
 * No render test can catch it, because the render is correct. Only reading the
 * source can.
 *
 * The check also has to pin the category *value*, not just its quoting: a
 * straight-quoted `|t('site')` or `|t('app')` is just as untranslatable for
 * this plugin's strings (Craft would look them up in the wrong message
 * catalogue) but would slip past a check that only rejects bad quote
 * characters. So every `|t(` in a plugin template must be followed by the
 * literal `'movie-importer'` (or the double-quoted equivalent) — nothing else
 * passes.
 */
it('passes the literal movie-importer string as every template translation category', function () {
    $offenders = [];

    // Recursive rather than glob('*.twig'): src/templates has no subdirectories
    // today, so a flat glob passes — and would keep passing, covering nothing,
    // the day one is added. A guard that silently stops guarding is worse than
    // no guard.
    $templates = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(__DIR__ . '/../../src/templates'),
    );

    foreach ($templates as $path => $file) {
        if ($file->getExtension() !== 'twig') {
            continue;
        }

        foreach (file($path) as $index => $line) {
            // Every |t( call on the line, walked by offset so more than one
            // per line is each checked independently.
            if (preg_match_all('/\|\s*t\(/u', $line, $calls, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }

            foreach ($calls[0] as [$call, $offset]) {
                $tail = substr($line, $offset + strlen($call));

                // The first argument must be the straight-quoted literal
                // 'movie-importer' (or "movie-importer") — not a smart quote,
                // not a variable, and not some other category value.
                if (preg_match('/^\s*([\'"])movie-importer\1/u', $tail) !== 1) {
                    $offenders[] = basename($path) . ':' . ($index + 1);
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});
