import js from '@eslint/js';
import globals from 'globals';

/**
 * Lint config for the plugin's JavaScript.
 *
 * The bundles under src/web/assets are the only JavaScript the plugin delivers
 * to a browser. They are hand-written, have no build step, and are served as
 * plain <script> tags by craft\web\AssetBundle — so nothing but this config
 * stands between a stray global or a leftover binding and the control panel of
 * a site that bought the plugin.
 *
 * Scope lives HERE rather than in the npm script's argument, so that a .js file
 * added anywhere else in the repo is linted rather than silently skipped. A
 * check that cannot see a file cannot report a regression in it.
 *
 * Not linted: the ~115 lines of inline JS in src/templates/settings.twig (the
 * section -> entry-type cascade). It cannot be linted where it sits; extracting
 * it into its own bundle is a behaviour-carrying refactor and is tracked as its
 * own item in CLAUDE.md.
 */
export default [
    {
        // ESLint ignores node_modules and .git on its own but does NOT read
        // .gitignore, and Composer's vendor/ carries 512 .js files — without
        // this, `eslint .` reports ~19,800 problems in other people's code and
        // reads as a broken config. Only directories that actually contain JS
        // are listed; add to this if another ever does.
        ignores: ['vendor/**'],
    },
    js.configs.recommended,
    {
        files: ['src/web/assets/**/*.js'],
        languageOptions: {
            ecmaVersion: 2022,

            // Both bundles are IIFEs loaded as plain scripts. Calling them
            // modules would change scoping semantics to describe a delivery
            // mechanism they do not use.
            sourceType: 'script',

            globals: {
                ...globals.browser,

                // Declaring these is what makes no-undef mean anything here.
                // Without them every Craft API call is an error, the rule gets
                // switched off, and the one class of defect that actually
                // reaches production in this layer stops being checked.
                //
                // Note the `/** global: Craft */` headers at the top of both
                // bundles are a *Craft* source convention and are inert to
                // ESLint, which reads only `/* global Craft */`. Verified. So a
                // new global has to be declared here — following the in-file
                // convention alone leaves no-undef firing with no obvious cause.
                Craft: 'readonly',
                Garnish: 'readonly',
                MovieImporterImportTracker: 'readonly',
                $: 'readonly',
                jQuery: 'readonly',
            },
        },
        rules: {
            // Beyond recommended: rules both bundles already pass, so they cost
            // nothing today and each one catches a way this layer could really
            // break. Verified clean before being added, not adopted on taste.
            //
            // eqeqeq defaults to 'always' here rather than 'smart', which would
            // wave through `x == null`. Both bundles pass the strict form, so
            // the looser option buys nothing and only widens what slips through.
            eqeqeq: 'error',
            curly: 'error',
            'no-var': 'error',
            'prefer-const': 'error',
            'no-shadow': 'error',
            'consistent-return': 'error',
            'no-else-return': 'error',
            'no-implicit-globals': 'error',
            'no-throw-literal': 'error',

            // Deliberately NOT enabled: prefer-arrow-callback. The bundles trip
            // it 26 times, all of them plain style, and satisfying it means
            // rewriting 26 callbacks — a diff that would bury whatever real
            // change it travelled with. Leave it off.
        },
    },
    {
        files: ['tests/js/**/*.js'],
        languageOptions: {
            ecmaVersion: 2022,
            sourceType: 'module',
            globals: {
                ...globals.node,
                ...globals.browser,
                ...globals.vitest,
            },
        },
    },
];
