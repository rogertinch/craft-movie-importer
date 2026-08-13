import js from '@eslint/js';
import globals from 'globals';

/**
 * Lint config for the control-panel bundles under src/web/assets.
 *
 * These are the only JavaScript files in the repo. They are hand-written, have
 * no build step, and are delivered as plain <script> tags by craft\web\AssetBundle
 * — so nothing but this config stands between a stray global or a leftover
 * binding and the control panel of a site that bought the plugin.
 *
 * Not linted: the ~115 lines of inline JS in src/templates/settings.twig (the
 * section -> entry-type cascade). It cannot be linted where it sits; extracting
 * it into its own bundle is a behaviour-carrying refactor and is tracked as its
 * own item in CLAUDE.md.
 */
export default [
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
                Craft: 'readonly',
                Garnish: 'readonly',
                $: 'readonly',
                jQuery: 'readonly',
            },
        },
        rules: {
            // Beyond recommended: rules both bundles already pass, so they cost
            // nothing today and each one catches a way this layer could really
            // break. Verified clean before being added, not adopted on taste.
            eqeqeq: ['error', 'smart'],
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
];
