<?php

namespace tinch\movieimporter\tests\Integration\Support;

use tinch\movieimporter\models\Settings;

/**
 * Resets groups of Settings keys that leak across test FILES.
 *
 * Plugin::$plugin->getSettings() is a singleton. The per-test DB transaction
 * rolls back rows, not this in-memory object, so whatever the last-run test
 * left on it is what the next test starts from — and Pest loads every test
 * file into one process, so "last-run" depends on file/test execution order,
 * not proximity in the same file.
 *
 * This surfaced concretely (2026-08-17): PeopleImportTest's pi_configure()
 * points peopleMap/peopleSectionId/peopleEntryTypeHandle at real seeded
 * fixtures, and neither ImportServiceTest's is_configure() nor
 * ImageImportTest's ii_configure() cleared those keys — both were written
 * before the people settings existed. Under
 * `--order-by=random --random-order-seed=1786988830`, a people test running
 * first left `peopleMap` pointed at a field
 * (`mitest_tagline`, a PlainText field) that fails
 * ImportMappingPolicy::isEntriesRelation(), so every later ImportServiceTest
 * import silently grew a `warnings` array those tests assert is empty.
 *
 * One shared reset per settings group, called from every configure() helper
 * that doesn't itself want that group active, is what keeps the next new
 * setting from repeating this: one call site to update, not one per file.
 */
final class SettingsReset
{
    /**
     * Clears every people-mapping key back to its Settings default. Call from
     * any test file's per-test configure() helper that isn't itself testing
     * the people-import path.
     */
    public static function people(Settings $settings): void
    {
        $settings->peopleMap = [];
        $settings->peopleSectionId = null;
        $settings->peopleEntryTypeHandle = null;
        $settings->personImageFieldHandle = null;
        $settings->peopleLimit = 10;
        // relationMap spans both groups, so both reset it. Clearing it in only
        // one leaves the other able to leak a mapping across files — the exact
        // failure this class was written for.
        $settings->relationMap = [];
    }

    /**
     * Clears every genre-mapping key back to its Settings default. Existed as
     * an inline reset in is_configure()/ii_configure() already; centralised
     * here alongside people() so both groups have one home and a future
     * settings addition only needs one new method, not a new inline block per
     * file.
     */
    public static function genres(Settings $settings): void
    {
        $settings->genreSectionId = null;
        $settings->genreEntryTypeHandle = null;
        $settings->genreFieldHandle = null;
        $settings->relationMap = [];
    }
}
