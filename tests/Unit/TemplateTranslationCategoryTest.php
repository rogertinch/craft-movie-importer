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
 */
it('passes a straight-quoted string literal as every template translation category', function () {
    $offenders = [];

    foreach (glob(__DIR__ . '/../../src/templates/*.twig') as $path) {
        foreach (file($path) as $index => $line) {
            // Any |t( whose first argument is not a straight ' or " quote.
            if (preg_match('/\|\s*t\(\s*(?![\'"])/u', $line) === 1) {
                $offenders[] = basename($path) . ':' . ($index + 1);
            }
        }
    }

    expect($offenders)->toBe([]);
});
