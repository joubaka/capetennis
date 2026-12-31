# Cape Tennis unified-platform release checklist

Use this checklist only after the named phase changes are reviewed and committed. Do not treat command availability as a passing result.

## Missing static files on shared hosting

- [ ] After each deployment, run `php scripts/check-caretaker-assets.php` from the local Cape Tennis checkout. Require exit 0 and 20 completed checks with no high or blocked results. Follow the [caretaker workflow](../caretaker/DAILY_WORKFLOW.md) for any failure.
- [ ] Check deliberately absent JS and CSS files with uncached GETs on both public hostnames. Require HTTP 404 and no PHP opening tag without printing the body. Also verify a real script, stylesheet, uploaded logo, public page and authenticated dashboard.
- [ ] If a missing script returns the PHP front controller as text, obtain hosting repair authority. A zero-byte placeholder can contain a confirmed absent path temporarily. Never overwrite a real asset. Keep a private backup of the served configuration and verify it has not changed before atomic replacement.
- [ ] Keep the missing-file guard before the Laravel catch-all in the **served** web root. The current asset deployment does not sync the root `.htaccess`. Preserve real files, directories, authorization headers, the event-logo image fallback and the finance PDF route. Recheck the original URL after removing any temporary placeholder. Roll back incompatible rules while keeping containment in place.

On 2026-12-30 the LiteSpeed web root sent a missing script through the front-controller fallback. Returning 404 before that fallback stopped source delivery for the tested missing JS and CSS paths. The old URL returned 404 without a placeholder on both hosts. Existing assets and Laravel pages loaded.

## Repository and build

- [ ] Confirm branch and commit: `git status -sb`, `git rev-parse HEAD`.
- [x] Validate Composer manifest: `composer validate --no-check-publish`.
- [x] Run PHP syntax checks on changed files.
- [x] Run `git diff --check`.
- [ ] Build frontend assets with the project’s approved production build command.
- [ ] Render and inspect the five role journeys at mobile and desktop widths.

## Database and migrations

- [ ] Start the approved disposable test database; do not use production data for migration rehearsal.
- [ ] Run the focused identity, ownership, entry, payment, refund, draw, team-draw, ranking, API, finance, governance, and new My Tennis tests.
- [ ] Run the complete PHPUnit suite and record failures by test and environment.
- [ ] Run `php artisan schema:audit` and `php artisan schema:integrity-check`.
- [ ] Inspect pending migrations and rehearse forward/rollback paths safely.
- [ ] Run duplicate-player, orphan-fixture, orphan-draw-child, duplicate-result, team-draw, and finance-integrity commands.

## Competition and finance

- [ ] Verify event lifecycle illegal-transition tests.
- [ ] Verify draw publication/lock/readiness and score rollback tests.
- [ ] Verify round-robin to playoff progression and team format end-to-end tests.
- [ ] Verify gross inflow, fees, refunds/liabilities, payouts, and balance reconcile with no payment-method double counting.
- [ ] Confirm event overview GET requests do not create expense or payment records.

## Security and integrations

- [ ] Keep rendered QA pages outside `public/`. When retiring previously tracked snapshots, check every served document root for stale copies. After approved cleanup, verify the retired URLs return 404 on both public hostnames without printing response bodies.
- [ ] Run authorization/policy suite, including cross-event and cross-family isolation.
- [ ] Run public-data leakage and disciplinary privacy tests.
- [ ] Run JTA v1 contract, token scope/expiry, throttle, pagination, `updated_since`, and full-snapshot tests.
- [ ] Review PayFast signature, amount, COMPLETE-state, locking, and idempotency behavior.
- [ ] Review production config for secrets, diagnostics, queue workers, scheduler, and mail rate limits.

## Operations and rollback

- [ ] Inspect the deployment shell's `umask`. Use a process-scoped `(umask 022; deploy-ct main ... )` for an approved deployment: a retained `0077` mask can make Git-created public files `0600`, and `scripts/deployment-assets.php` preserves their source permissions. Verify changed assets with fresh HTTP requests as well as content hashes; matching hashes do not establish web readability. If an asset returns 403, inspect its exact source and served file modes and restore only the affected public files to the reviewed web-readable mode (normally `0644`). This check does not authorize a deployment or unrelated permission changes.
- [ ] Investigate untracked production assets before clearing a dirty checkout: an uploaded logo can be referenced by a live event even though Git does not track it. Preserve its public URL in the configured web root as well as any private backup; moving the only copy out of the deployment source before asset sync can produce a live 404. Verify the exact referenced asset with an uncached HTTP request after deployment, rather than relying on a desktop's cached image.
- [ ] Run `php artisan platform:preflight --strict` in the release environment.
- [ ] Run `php artisan platform:health-check` after queue/scheduler startup.
- [ ] Verify a recent backup with `php artisan platform:verify-backup`.
- [ ] Record deployment commit, migration list, environment variables, queue/scheduler requirements, and rollback commit.
- [ ] Perform post-deployment smoke checks only after explicit deployment approval.

## Current environment note

At the 21 August 2026 audit, `.env.testing` targeted MySQL `ct_testing`; both WAMP database services were stopped and the current PHP runtime reported no usable MySQL/SQLite PDO modules. Database-dependent checks therefore remain unverified and must not be represented as green.
