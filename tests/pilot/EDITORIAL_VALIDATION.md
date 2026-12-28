# Selective refresh · Facilitator guide

Set aside 15–20 minutes with a catalog editor who normally works in Craft and has
not seen this flow. Use the candidate in a local test site. Keep this page and the
terminal out of the editor’s view. Read only the task prompts aloud. Never enter
customer data, real credentials or a real TMDB key.

## Prepare the session

Run from the candidate checkout after the [test dependencies](../README.md#fast-checks)
are installed. Use a clean terminal with PHP, PDO PostgreSQL, Node and PostgreSQL
tools (`initdb`, `pg_ctl`, `createdb`) on the path. The launcher uses installed Chrome
on macOS. Elsewhere, install Chromium with `npx --no-install playwright install chromium`
or set `MITEST_BROWSER_CHANNEL=chrome` to use installed Chrome.

1. Run `bash tests/pilot/start-editorial.sh --rehearse` ahead of the session.
   This automated check runs both cases and the usual Control Panel smoke tests.
2. Copy the [blank record](EDITORIAL_RECORD.md) **outside the repository**. Identify
   the candidate tree or commit. Do not record the editor’s name, site or screen.
3. Run `bash tests/pilot/start-editorial.sh` in an interactive terminal.
   Wait for a separate browser window signed in as the fixture editor. Give the
   editor that window. Keep the terminal for the six facilitator prompts.

Each run creates a fresh Craft site, database, queue and local volume under a private
temporary directory. PostgreSQL uses a private socket and the web server listens on
loopback. The launcher excludes inherited Craft and database overrides.
TMDB responses are fictional. The fixture returns just the current task’s
movie for searches. The poster is a small test asset. The exercise checks preservation
of the asset link, not poster recognition. There is no public front end.

## Observe without coaching

Ask about the last published movie they updated, how frequently they do this and
what they had to restore. Ask them to think aloud. Don't name the actions, point to
controls or show expected results. If they get stuck, record where and what assistance
was needed. A review expires after 15 minutes. Reopen it if necessary and record why.

### Summer screening

> The festival has published Summer screening. Bring the running time and score up
> to date. Keep the festival title, our synopsis, the blank tagline and the poster.
> Leave the draft alone. Pause before saving and tell me what visitors will see and when.

1. After the prediction, let them submit. Press Enter at the first terminal prompt
   once Craft shows the pending update. This runs the queue and checks saved values.
2. Ask how they know the update worked and where they would check later. Let them
   explore. Ask what the edit history message and **Empty** mean. Press Enter when
   ready for the separate Winter movie. The browser returns to Search.

### Winter screening

> Update only the running time for Winter screening. Keep the latest editorial
> copy. Pause when you can compare the values, before submitting.

3. With the comparison open, press Enter. This saves a competing edit to the synopsis.
   Ask the editor to continue. Do not explain the conflict or suggest a recovery.
4. When Craft shows that the review changed, ask them to pause. Press Enter to check
   that the stale request saved nothing and created no import attempt.
5. Let them finish without help. Once the new submission is pending, press Enter to
   run the queue. Ask what **Unavailable** means, which copy survived and how they
   would approach replacing an entire movie instead.
6. After discussing the result, press Enter to close the browser and stop the site.
   Closing the participant window or pressing Ctrl+C at a prompt stops the session
   early. Mark it incomplete. A new launch starts clean. The session
   directory printed at startup contains private test data. Never attach it to reports.

## Decision rules

**Summer** should update 105 minutes to 119 and 7.1 to 8.3. **Winter** should reject
the first attempt, then change 105 minutes to 119, keep 7.1 and preserve the competing
editor’s revised synopsis. Both published entries should keep their local title,
blank tagline, poster and separate draft. The session checks these outcomes on disk.
A check failure stops the run. Record the failure before any retry.

Advance only if the editor finishes both tasks unassisted, anticipates immediate
publication, distinguishes **Review changes** from full **Re-import**, and understands
unknown history, empty and unavailable values. Keep the candidate on hold for any
lost work, unexpected overwrite, unclear publication effect or failed recovery.
Document the issue and repeat the affected exercise after correction. An automated
run alone cannot answer these questions or authorize a release.
