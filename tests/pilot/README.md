# Movie Importer pilot

The standalone exercises use fictional records and stay outside the Composer package.
Never enter customer data in these examples. They have no telemetry or external service.

## Run the two editor exercises

Open [Review changes](index.html) or [Release market](market.html) in a browser. If local
scripts are restricted, run `python3 -m http.server 8088 --bind 127.0.0.1 --directory tests/pilot`
from the checkout and visit [the local pilot](http://127.0.0.1:8088/). Reload to start over.
The browser exercises need neither Craft nor an API key. Use `npm run test:js -- tests/js/pilot.test.js`
for the automated cases.

### Review changes

Ask an editor about the last time they refreshed a published movie. Record which values
they had to restore by hand and how often that happens. Then let them try these tasks
without suggesting controls.

1. Update runtime and rating. Keep the festival synopsis, cleared tagline and custom artwork.
   Before applying, ask the editor to predict what a visitor would see.
2. Reset the example and select a field. Expand **Try a change during review**, simulate an
   edit, then apply the selection. Ask the editor to recover and identify the newer value.
3. Switch to **Legacy import**, then **Draft**. Ask which values are safe to replace and why.

**Observe** whether the editor updates only two fields, recognizes when the prior import
is unknown, and understands the effect on a published entry. Record unexpected choices,
hesitation and any lost work. An accidental overwrite warrants design review.

The standalone prototype uses fictional history. The Craft pilot treats all earlier edits
as unknown and asks the editor to choose every replacement.

### Selective refresh in Craft

For the standalone candidate, start with the [facilitator guide](EDITORIAL_VALIDATION.md)
and a private copy of the [session record](EDITORIAL_RECORD.md). The local launcher
provides two fictional movies and an editor account. It needs no customer site.
Use the following staging alternative only with permission.

Use a staging copy of a catalog with permission to test edits and TMDB access. The
[opt-in review](../../README.md#selective-refresh) writes to that site.
Keep it separate from production. Start with a linked, enabled entry with two changed
numbers, local copy, a cleared plain-text field, a poster and a separate draft.

1. Ask the editor to refresh the two facts without touching the copy or artwork.
   Before submission, ask which version readers will see. Check the canonical entry,
   poster, draft and recent imports after the queue finishes.
2. On a second movie, have another editor save different copy after the comparison
   opens. Try the old selection. Confirm no fields changed, then observe whether
   the first editor can review the new values and finish without help.
3. Ask what **Empty**, **Unavailable** and unknown edit history mean and when
   the editor would use **Re-import** instead.

Record only anonymized outcomes using the decision guide below. Keep any confusing
choice, unexpected overwrite or failed recovery open for review. Automated tests
cannot establish how a catalog editor interprets these controls.

### Release market

Start with a venue’s actual example. Ask which opening it would publish, which language
the audience needs, and what it usually does when a translation or local date is missing.

1. Try French with Canada, then switch only the market to the United States. Check whether
   the limited release is appropriate. Ask whether the venue wants the first limited date
   or the regular opening when both exist.
2. Try Spanish with Mexico. Compare the two same-year movies. Ask what should happen to
   existing translated copy and the venue’s own screening date.

The pilot proposes the earliest regular theatrical date in that country, then the earliest
limited date, then no date. Streaming and premieres do not qualify. English fallback
is visible for comparison only. This is a sample rule for interviews. It does not change
TMDB requests, Craft site language or mapped fields.

## Read-only inventory exercise for developers

Use only a generated [disposable Craft host](../README.md#disposable-craft-host) with its
`MITEST_*` variables still exported and some synthetic imports. The command requires
the host marker and does not bootstrap a site, call TMDB or run the queue. Run this from
the repository root, substituting the test site ID and cutoff.

```sh
php tests/pilot/inventory.php 1 2026-01-01 37
```

The arguments are a positive site ID, UTC cutoff day, optional limit (1–100, default 50)
and optional checkpoint. Each JSON response contains movie IDs with their local status,
page counts and a `next` value. Pass the returned marker as the fourth argument to the same
command. Stop when `next` is null. Keep checkpoints with their original fixture. The upper
link ID excludes later inserts, but edits and deletions between pages can change the results.
Use a fixed test dataset for comparisons.

| Status | What the scan knows |
| --- | --- |
| `recent` | Last import was on or after the cutoff. |
| `older` | Last import predates the cutoff. This says nothing about remote changes. |
| `unknown` | The local link has no import timestamp. |
| `missing-target` | No usable canonical entry at this site, including soft deletion, draft or revision. |
| `invalid-id` | The local movie ID is not positive. |

This scan cannot establish remote deletion, destination compatibility or editorial ownership.
It has no update mode. Ask operators how often they have more than 50 movies to check,
which interruption cost them time and whether a local report alone would solve it.

## Record a decision

Record the role, anonymized example, number of films, frequency, task outcome, unexpected
effects and time spent. Keep observations separate from feature requests and test results.
Use a small first round with editors and a site operator. Confirm the team can maintain
the workflow before adding production code. Revisit each proposal independently.
