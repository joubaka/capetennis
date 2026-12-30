# Daily Cape Tennis caretaker workflow

This workflow is read-only. It reports meaningful changes and risks; it does not repair them.

## First check on every run

Run `php scripts/check-caretaker-assets.php` before routine repository checks. This is a public HTTPS check on both Cape Tennis hostnames. It compares normal and revalidated GETs for the retired League script, its known query variant and missing JS and CSS controls. It also checks real JS and CSS. Do not print, save, quote or attach response bodies or headers.

- **Critical (exit 3)** — a PHP opening marker was detected. Immediately report possible source exposure through the caretaker result and stop. Include only the time, affected public URL, cache mode, status and inspected byte count (up to 512 KiB). Do not fetch the body again. Request supervised hosting review using the [release checklist](../platform/release-checklist.md).
- **High (exit 1)** — missing assets must return 404. Real assets must return 200 with nonempty content and the correct media type. Flag unexpected statuses, redirects or media types.
- **Blocked (exit 2 or incomplete execution)** — report a coverage gap for network, TLS, permission, missing script or runtime failures. Never bypass TLS checks. Report blocked results even when another check is high.
- **Healthy (exit 0)** — require 20 completed checks with zero high or blocked results. Continue the normal workflow. A daily sample cannot rule out earlier or intermittent exposure.

Never purge caches, change hosting rules or send external messages from a caretaker run.

## Checks

1. Capture branch, HEAD, upstream divergence, worktree status, and recent commits.
2. Review changed files and classify affected domains: identity, registration, finance, withdrawal/refund, draws/fixtures, rankings/publication, mail, or deployment.
3. Check whether `composer.json`, `composer.lock`, `package.json`, `package-lock.json`, routes, migrations, `deploy.config`, or CI configuration changed.
4. Inspect recent available CI status without triggering workflows.
5. Compare new migrations with `deploy.config` only to flag mismatches; never edit the allowlist automatically.
6. Look for conflict markers and obvious secret-bearing files entering Git status. Run `php scripts/check-debug-calls.php app database routes` for executable debug calls; do not use a text search that flags comments or legitimate methods.
7. Read existing test results only when available. Do not run the complete suite as part of the daily check.
8. Rank findings as critical, high, normal, or informational and name the evidence.

## Notification policy

Stay quiet if there is no meaningful change. Notify when any of these occurs:

- a new failure, regression signal, or merge conflict;
- an unreviewed financial, registration, publication, mail, security, or migration change;
- dependency or deployment configuration drift;
- a dirty worktree or unpushed work that creates a material handoff risk;
- an approval, missing prerequisite, or owner decision is required.

## Report shape

- Current state: branch, HEAD, cleanliness, and what changed.
- Priority findings: evidence, impact, and recommended next step.
- Verification: checks observed or run, with failures and gaps.
- Approval queue: consequential next actions awaiting the owner.
- Readiness: `ready for supervised work`, `needs review`, or `blocked`; never call production ready without release and live evidence.
