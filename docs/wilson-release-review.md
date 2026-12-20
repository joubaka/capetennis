# Wilson administration: local release review

Reviewed on 15 December 2026 against `main` at
`7f03c680e03440a2316a6da90f1fb638e1e0fd95`. Changes remain uncommitted.
This document is a proposed release scope, not authorization to execute it.

## Result and evidence

Ordinary event administrators can manage their assigned Wilson events through
the existing workspace. Explicit series coordinators control series structure;
historical ranking access remains until ownership is deliberately configured.
Registration assistance is minimal and event-scoped. Next-leg copying retains
setup only, leaves dates unset and starts private with registration closed.

The authenticated local browser rehearsal used a dedicated ordinary admin and
four fictional contact-free players. It completed six round-robin matches,
saved six private match times, recorded six winners and saved four private
positions. Next-leg copying retained division setup without competition history.
Both event pages were unavailable to guests; unrelated-event management returned
403. The session was logged out and its temporary credential invalidated.

Independent quality and authorization reviews found no remaining blocking Wilson
defect. Verification totals and database-recovery limits are recorded in
[the workflow guide](wilson-admin-workflow.md). Local browser and SQLite evidence
does not establish production behavior or MySQL contention guarantees.
The final scoped bundle passed 187 tests / 1,774 assertions; a separate overlapping
identity-fixture/guard/library compatibility bundle passed 73 / 1,137. Both had
no skips. Routes, Blade compilation, PHP syntax, debug scanning and whitespace
checks passed. Final read-back confirmed the local application and private
rehearsal counts were unchanged.

## Proposed commit boundaries

1. Test isolation: `tests/CreatesApplication.php`,
   `tests/Support/TestingDatabaseSafety.php`,
   `tests/Unit/TestingDatabaseSafetyTest.php`, the MySQL CI opt-in and corresponding
   verification/knowledge guidance. Include the Masters identity-replacement and
   Wilson U9 snapshot test fixture-path changes: their unique SQLite files now
   live under `storage/framework/testing`, as required by the guard.
   The existing dedicated score-contention
   database remains supported only with explicit exact-name configuration and
   the strict `ct_testing_stale_save_` namespace; primary `ct` remains forbidden.
2. Wilson administration: series controller/model/policy and setup-copy service;
   shared administrator-selection validation and minimal projections; registration
   assistance; advisory checklist; scoped dashboard/navigation views; Wilson
   regressions and browser fixture harness; the two migrations below; workflow,
   RK-018 and relevant knowledge guidance. Include the catalogue-specific LF rule
   in `.gitattributes` so a Windows checkout cannot exceed the library's byte cap
   through automatic CRLF conversion.

Use hunk-level review for `EventController.php`, `EventSettingsController.php`,
event create/edit/settings views, `routes/web.php`, `deploy.config`,
`DeploymentConfigTest.php` and shared knowledge. Those files also contain calendar
work. Do not stage these whole files for a Wilson-only commit.

Exclude calendar controllers/models/migrations/views/tests, frontend calendar
changes and compiled assets, `debug.log`, attachments and temporary QA/recovery
artifacts. The current `Event.php` diff is calendar-only. Review the generic
Home-to-Events menu wording separately before inclusion. Do not revert excluded
work. Run verification against the eventual isolated commit candidate as well;
current combined-checkout evidence is not that candidate's result.

The optional calendar-region copy is compatible with either package: it only
copies a source attribute when present and does not query calendar configuration
or require its schema. Inactive saved classification remains private setup for
review; it does not bypass publication or normal calendar settings validation.

## Migration and operational plan

Only these exact migration paths belong to a Wilson-only deployment:

- `database/migrations/2026_12_14_120000_add_series_coordinators.php`
- `database/migrations/2026_12_14_130000_allow_undated_event_drafts.php`

Their allowlist entries and `DeploymentConfigTest` are reviewed. The broader
current `MIGRATION_PATHS` list includes unrelated historical/calendar migrations;
it is not the approved execution list for this release.

After fresh explicit authorization for production access, deployment and the
listed production migrations, establish the actual revision, backup and schema
state. Keep dependent routes unavailable during code/schema
transition, execute only the reviewed required paths, refresh the normal route/
view caches, then verify an ordinary admin's own-event access and unrelated-event
denial. Preserve existing series owners and publication states. Configuring an
existing series' coordinators remains an explicit operator action.

No Wilson-specific compiled asset build, worker, scheduler, mail transport or
provider configuration change is required. Retain the standard release process
for existing workers. Publishing, opening registration, sending communications
and financial actions remain separate operations with their existing authority.

Date nullability alignment is forward-only: automatic migration rollback throws
because original constraints were not recorded. A code reversal should retain
the additive schema; removing coordinator tables would discard assignments and
requires its own reviewed plan. Do not use a broad batch rollback.

## Remaining boundaries

- No commit, push, pull request, deployment, production migration or live
  production verification has been performed for this scope.
- Replaying a next-leg POST can create another private draft. Form double-click
  protection is not network idempotency.
- The local database wipe's cause remains unconfirmed. The user-approved
  7 December recovery matched all 299 table counts before new rehearsal records
  were added; the incident schema and original recovery exports are preserved.
  The test guard protects Laravel-managed connections, not arbitrary raw PDO,
  subprocesses or explicitly qualified cross-database SQL.
- Four unrelated local migrations remain pending after recovery: onsite PayFast
  attempts, director clothing allocations, clothing supplier costs and camp
  participation options. They were not included in Wilson migration execution.
