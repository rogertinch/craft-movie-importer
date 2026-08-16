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
 *
 * The scan also has to reach every *spelling* of the call, not just the
 * tightest one: `|t (` with whitespace before the paren, and `|translate(`
 * — the filter's other registered name — are both valid Twig and just as
 * capable of carrying a smart quote or a wrong category invisibly. Neither
 * appears in a template today, so this is coverage for a defect that hasn't
 * happened yet, not a live hole.
 *
 * Deliberately NOT covered: bare `|t` with no parens at all (e.g.
 * `{{ message|t }}`), which is valid Twig and defaults the category to null
 * — the same silent-fallback failure as a bad category value. It's left out
 * because matching it reliably needs to tell "the translation filter" apart
 * from any other identifier a template might pipe a value through, and a
 * naive `/\|\s*t\b/` risks false positives on unrelated filters or variables
 * ending in `t`. If a future template ever needs a parenless `|t`, revisit
 * this rather than assuming the gap doesn't matter.
 */
it('passes the literal movie-importer string as every template translation category', function () {
    $offenders = [];

    // Recursive rather than glob('*.twig'): src/templates has no subdirectories
    // today, so a flat glob passes — and would keep passing, covering nothing,
    // the day one is added. A guard that silently stops guarding is worse than
    // no guard.
    $templatesDir = realpath(__DIR__ . '/../../src/templates');
    $templates = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($templatesDir),
    );

    foreach ($templates as $path => $file) {
        if ($file->getExtension() !== 'twig') {
            continue;
        }

        // Relative to src/templates, not basename() — the walk is recursive
        // specifically to reach subdirectories, and a bare basename makes
        // e.g. a/index.twig and b/index.twig indistinguishable in a failure.
        $relativePath = ltrim(str_replace($templatesDir, '', realpath($path)), DIRECTORY_SEPARATOR);

        foreach (file($path) as $index => $line) {
            // Every |t( or |translate( call on the line (Craft registers the
            // filter under both names), walked by offset so more than one
            // per line is each checked independently. Whitespace before the
            // paren is allowed, matching what Twig itself accepts.
            if (preg_match_all('/\|\s*(?:t|translate)\s*\(/u', $line, $calls, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }

            foreach ($calls[0] as [$call, $offset]) {
                $tail = substr($line, $offset + strlen($call));

                // The first argument must be the straight-quoted literal
                // 'movie-importer' (or "movie-importer") — not a smart quote,
                // not a variable, and not some other category value.
                if (preg_match('/^\s*([\'"])movie-importer\1/u', $tail) === 1) {
                    continue;
                }

                // Distinguish *why* it failed: a smart quote passes the
                // "straight quote" check but reads as one, so it's reported
                // separately from a straight-quoted wrong category.
                $reason = match (true) {
                    preg_match('/^\s*[\x{2018}\x{2019}\x{201C}\x{201D}]/u', $tail) === 1
                        => 'smart-quoted category (renders correctly in English, untranslatable everywhere else)',
                    preg_match('/^\s*([\'"])([^\'"]*)\1/u', $tail, $m) === 1
                        => "wrong translation category '{$m[2]}'",
                    default => 'malformed call — no recognizable quoted category argument',
                };

                $offenders[] = "{$relativePath}:" . ($index + 1) . " — {$reason}";
            }
        }
    }

    expect($offenders)->toBe([]);
});
