/**
 * Movie Importer — bulk import shell bootstrapping.
 *
 * This task deliberately stops at validating the server-rendered contract.
 * Parsing, preview requests, and importing arrive in later tasks.
 */
(function () {
    'use strict';

    const requiredHooks = [
        '[data-mi-bulk-input]',
        '[data-mi-bulk-count]',
        '[data-mi-bulk-status]',
        '[data-mi-bulk-review]',
        '[data-mi-bulk-review-view]',
        '[data-mi-bulk-summary]',
        '[data-mi-bulk-table]',
    ];

    function hasRequiredHooks(root) {
        return requiredHooks.every(function (selector) {
            return root.querySelector(selector) !== null;
        });
    }

    function boot(root) {
        if (root.dataset.miBulkBound !== undefined || !hasRequiredHooks(root)) {
            return;
        }

        root.dataset.miBulkBound = 'true';
    }

    document.querySelectorAll('[data-movie-importer-bulk]').forEach(boot);
}());
