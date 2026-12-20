<?php

namespace tinch\movieimporter\models;

/**
 * The states StatusController reports to the control panel.
 *
 * These strings are a wire contract, not an internal enum: the client owns the
 * label, icon and affordance for each one (see the STATES table in
 * web/assets/search/dist/search.js), and the server owns deriving which one
 * applies. That split is deliberate — sharing behaviour across the HTTP
 * boundary would mean generating JS from PHP, which is more machinery than a
 * five-value vocabulary is worth.
 *
 * They are named here because the PHP side both *produces* and *compares* them,
 * and a typo in either direction fails silently by routing to the pending path.
 * The JS side matches on the same keys.
 *
 * Distinct from ImportResult::STATUS_*, which is what the import itself reports
 * to the queue job. The mapping that matters: an import that ran and wrote no
 * link (ImportResult::STATUS_NOT_FOUND) surfaces here as NOTHING_IMPORTED.
 */
final class ImportState
{
    /** This attempt saved an entry that still matches the link and permissions. */
    public const IMPORTED = 'imported';

    /** This attempt failed, expired or needs a new review. */
    public const FAILED = 'failed';

    /** The job is over and wrote no link — TMDB had nothing for that id. */
    public const NOTHING_IMPORTED = 'nothing-imported';

    /** Still queued, or running, or on a driver that cannot say. */
    public const PENDING = 'pending';

    /** The current actor cannot verify the outcome of this request. */
    public const UNKNOWN = 'unknown';
}
