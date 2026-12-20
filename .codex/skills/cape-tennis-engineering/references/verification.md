# Verification playbooks

Match verification to the changed risk. Never describe an unrun check as passing.

## Baseline

- Record `git status --short`, branch, and HEAD.
- Inspect the scoped diff and run `git diff --check` after edits.
- Run PHP syntax checks on changed PHP files.
- Run `php scripts/check-debug-calls.php app database routes` when checking for executable `dd()`, `dump()`, or `var_dump()` calls.
- Confirm relevant route registration and compile Blade views when routes or views change.

## Focused Laravel tests

- Prefer explicit SQLite `:memory:` for compatible focused suites; run database-refresh suites serially.
- `Tests\Support\TestingDatabaseSafety` rejects unsafe effective configurations before providers boot and checks managed connections and their actual PDO targets before SQL/transactions. MySQL requires `CT_TEST_ALLOW_MYSQL=1`, `APP_ENV=testing` and a loopback host. The normal database is exactly `ct_testing`; the existing score-contention workflow may instead explicitly declare `CT_STALE_SAVE_MYSQL_DATABASE`, which must exactly match the target and the strict `ct_testing_stale_save_[a-z0-9_]+` pattern. The application database `ct` is always rejected. SQLite files must resolve inside `storage/framework/testing`.
- Keep environment, connection and database explicit, clear `DATABASE_URL`/`DB_URL`, and use a unique nonexistent `APP_CONFIG_CACHE` and `APP_ROUTES_CACHE`. For SQLite runs, use deliberately unusable MySQL credentials as an additional safeguard. Environment variables alone do not establish isolation.
- The guard covers Laravel-managed connections, not direct PDO calls, independent subprocesses or cross-database SQL. Review those separately; never point destructive test commands at an application database.
- Use a writable `VIEW_COMPILED_PATH` if Windows permissions block compiled views.
- Start with the smallest relevant test class or filter. Run the full feature suite for cross-cutting registration or payment changes when the database environment is known safe.
- Financial changes need coverage for authorization, cross-event isolation, idempotency, exact amounts, and record counts.

## Browser QA

For affected journeys, verify a fresh page at narrow phone, wider phone, tablet, and desktop widths. Check:

- loading, empty, validation, error, success, and selected states;
- fixed-header overlap, clipping, horizontal overflow, modal/dropdown stacking, and touch targets;
- the actual deployed or locally served asset version, not only the source file;
- role and privacy boundaries using legitimate accounts and memberships.

Browser QA is separate from Blade compilation and HTTP feature tests. Live payment, mail delivery, and physical-device behavior require their own evidence.

## Release readiness

- Inspect `deploy.config`, the exact proposed commit, pending migrations, and the approved `MIGRATION_PATHS` list.
- Do not add every pending migration automatically.
- Record required asset build, queue worker, scheduler, cache, and mail-rate prerequisites.
- A push or server-side pull is not deployment proof. Record post-deployment route, page, migration, worker, and smoke-test evidence separately.
