# Wilson series organiser workflow

The event workspace remains the canonical place for entries, draws, schedules,
scores, communications and event finance. This workflow adds series ownership,
private next-leg setup and read-only operator guidance around those tools.

## Series coordinators and leg administrators

New series explicitly assign their creator as coordinator. Existing series have
no inferred coordinator: historical event-manager access to ranking/settings
continues until an authorised operator explicitly reviews and saves coordinators.
The review explains that configuring ownership restricts series-wide changes to
those coordinators. Event administrators retain their own event access and can
view their series without being allowed to publish overall rankings.

Before ownership is configured, an admin assigned to every series event can
manage the structure and initialise coordinators; an empty historical series
requires Super User setup. After configuration, coordinators manage structure.
Attaching, removing or copying an event also requires permission on that event;
moving between series requires authority over both series. Coordinator status
does not grant private entries, event finance, payer checkout or series-wide mail
access. Existing communication audience permissions remain independent.

Coordinator saves use explicit acknowledgement, a current-state fingerprint and
transactional reauthorisation. No migration backfills historical owners or
changes account roles. The exact additive schema migration is
`database/migrations/2026_12_14_120000_add_series_coordinators.php`; its deployment
allowlist entry never authorises executing it on production.

Legacy MySQL event tables can retain required `DATE` start/end columns even
though the canonical creation schema and setup forms allow undated drafts.
Next-leg copying needs the schema alignment migration
`database/migrations/2026_12_14_130000_allow_undated_event_drafts.php` as well.
It changes only date nullability, without assigning or changing event dates.
SQLite-only tests do not establish legacy MySQL schema compatibility. The
alignment is forward-only: original nullability was not recorded, so automatic
rollback must not tighten constraints on an already-nullable installation.

## Preparing the next leg

For Wilson series, start on the tournament dashboard. The guided form creates
a one-day private Individual draft with a generated town and season name, or
a separate Masters draft without open divisions. Masters qualification and
invitations remain separate actions. The checklist and draw suggestions are
advisory and never schedule matches or publish results.

Choose the standard 28 existing divisions or an authorised regular leg on the
current page. Standard setup stops if a category identity is ambiguous or
missing. A previous leg supplies active divisions, limits, pathways and contact
settings. Review the new fee and closing days. Base-following division fees
stay null so subsequent event fee edits apply. Preserve keeps differing explicit
amounts, including zero. Uniform removes those exceptions in the new draft only.
See WilsonSeriesSetup and WilsonSeriesAdministrationTest.

The separate exact-copy option below retains the original event type, including
legacy Individual PDF, and clears dates.

Use **My series** and the series events screen to create a private leg or copy
setup from an event you administer in that series. The creator retains event
administration access. Next-leg copying uses an explicit setup whitelist:
event information, contact/organiser, fees, type, venue notes, pathway, logo and
division definitions, fee overrides, limits and ordering. Dates must be reviewed.
The saved calendar region is retained when that optional column exists; copying
also works without the calendar module. A retained inactive region is still draft
setup for review, without changing discovery or publication rules.

Entries, orders, money, director entitlements, nominations, invitations, draws,
bookings, scores and results are not copied. Division locks and cancellation
state are not copied. The leg starts private with registration closed; publishing
and opening registration remain explicit actions through event settings.

## Registration assistance

Assigned event admins with the admin role can use **Help with a registration**
from ordinary individual entries. Enter the full first name and surname supplied
by the parent. The bounded exact-name lookup returns only division and a minimal
confirmed, withdrawn or unconfirmed state for that event. Namesakes must be
resolved with the parent. Masters and Trials retain their dedicated workflows.

The lookup never confirms payment, expires/cancels a checkout, grants ownership,
or returns payer, contact, order, wallet or provider information. The Super User
pending-checkout panel and counts retain their original access restriction.
Ask the payer to check My entries; reported completed payments with unconfirmed
registration require central verification before another entry is created.

## Readiness and closing an event

The individual dashboard's expandable checklist links existing setup, entry,
draw, schedule and final-position tools. Division close-out compares active paid
entry counts with saved final positions, identifying absent positions and count
differences. Cancelled divisions are labelled separately. Counts do not prove
completion, correctness or that every expected match was played. Review
withdrawals, nonparticipants and intentional omissions explicitly.

This is advisory guidance; it does not replace publication checks or prevent
legitimate partial results. Draw/schedule/results publication remain separate.
Payment execution, destructive played-result recovery, CTR certification and
the executable assistant pilot retain their existing permissions.

## Verification

An earlier combined run passed on isolated SQLite in memory: **112 tests,
1,306 assertions, no skips**. It included `WilsonSeriesAdministrationTest`,
`WilsonEventAssistanceTest`, `EventOperationsPendingCheckoutTest`,
`EventDashboardPresentationTest`, `EventCopyTest`, `RankingPublicationTest`,
`DeploymentConfigTest` and `AssistantRepairLibraryTest`.

Rendered synthetic fixtures passed registration assistance, checklist, series
events, duplicate-click protection and coordinator review checks at 320, 390,
768 and 1440 pixels through `tests/Browser/wilson-admin-workflow.cjs`.
Independent quality checks passed PHP syntax, route registration, isolated Blade
compilation, debug-call scan and diff whitespace checks. These checks do not
establish live deployment, MySQL concurrency, real parent support outcomes, mail
delivery or provider behaviour. A repeated direct next-leg POST may create
another private draft; form double-click protection is not network idempotency.

Local WAMP verification applied the coordinator and date-alignment migrations
by their exact paths. A MySQL-backed HTTP-kernel/service smoke run passed 37
checks using an ordinary assigned Wilson admin, including series/event screens,
exact-name registration assistance, private next-leg creation and unrelated-admin
rejection. All HTTP-kernel smoke-run mutations were rolled back; historical ownership stayed
unconfigured, existing date checksums and record counts matched, and mail/jobs
were suppressed. The browser loaded the local public site; authenticated
verification initially used the HTTP kernel. A subsequent signed-in browser
rehearsal used a dedicated local account with only the ordinary admin role.
Through the normal UI it created its own Wilson series and private event,
attached a Wilson A division with a cap, entered four contact-free synthetic
players, generated six round-robin matches, created two courts, saved six private
match times, recorded six results and saved four final positions. Next-leg
copying opened canonical settings and retained only setup, with no entrants or
competition history. Both events remained unpublished with registration closed;
guest requests showed Event Not Available, and unrelated-event administration
returned 403. No publication or communication action was taken.

That rehearsal exposed a legacy event administrator picker that loaded the full
account directory. Administrator selection now uses bounded existing admin/
Super User names and IDs plus retained event assignments, without contact emails.
Canonical settings use a dedicated administrator lookup and the same selection
validation; director/scorer searches retain their separate purposes. Series leg
creation and Edit links open the canonical settings workspace. See
`EventAdminPickerPrivacyTest` for projection, assignment and compatibility checks.
Undated draft cards say Dates not set rather than In progress; this is a
presentation correction and does not change lifecycle or publication state.
A local database incident removed the initial rehearsal and application data.
Its cause remains unconfirmed; the regression command specified SQLite in memory,
but that alone does not prove which process changed MySQL. With explicit user
approval, the 7 December export was restored locally after all 299 table counts
matched, including empty tables. The incident schema and SQL backup were retained.
The two Wilson migrations and two existing calendar migrations required by the
current homepage were applied by exact path; other pending migrations were left
untouched. Production was not accessed or changed.

The entire signed-in rehearsal above was repeated after recovery. Its private
records now remain available locally: four entries, six saved private match times,
six recorded winners and four private final positions. The next leg retained its
division, Wilson A level and entry cap, with no entrants or competition history.
Read-back checks confirmed zero published draws/times/results, zero gross and
Cape Tennis fees, and no event mail logs. Both guest event pages were unavailable;
unrelated-event administration returned 403. The session was signed out and its
temporary password invalidated afterward. The local homepage and event feed
loaded successfully after maintenance mode was removed.

`EventDraftDatesMigrationTest` covers legacy/canonical schema alignment and
forward-only reversal safety. An earlier follow-up regression run, including
deadline settings and the date compatibility tests, passed 124 tests and 1,354
assertions with no skips on isolated SQLite. No production action was performed.

After the local database incident, `TestingDatabaseSafety` was installed before
test providers boot. It checks effective configuration, managed aliases and
actual PDO targets before SQL/transactions. The guarded rerun passed **173 tests,
1,672 assertions, no skips**, covering the Wilson/settings/privacy/date suites,
the undated-card correction and 27 database-safety tests. This run used SQLite
memory, explicitly disabled MySQL tests and supplied unusable MySQL credentials.
That test run is separate from the subsequently verified database recovery and
does not identify the process that emptied MySQL. See the verification playbook for guard
scope and explicit MySQL-test opt-in requirements.

The completion review passed **187 tests, 1,774 assertions, no skips** on guarded
SQLite memory, including shared calendar/settings compatibility. Focused checks
cover saved-region copying and copying without the optional calendar column.
The database guard also preserves the existing dedicated score-contention test
workflow through an exact explicitly declared, strictly named disposable database;
the application database remains forbidden. This compatibility was verified
through configuration regressions, without running real MySQL contention tests.
See [the scoped release review](wilson-release-review.md) for proposed commit
boundaries, exact migration paths and remaining release authority.

The final repeat after removing the calendar fillable/schema dependencies also
passed 187 tests and 1,774 assertions with no skips. A separate compatibility run
of the two relocated identity suites, database guard and repair library passed
73 tests and 1,137 assertions with no skips. Those totals overlap; they are not
an aggregate count of unique tests. Route registration, isolated Blade compilation,
PHP syntax, debug-call scanning and whitespace checks passed. Final local read-back
confirmed unchanged application counts and the same private rehearsal records,
zero recorded amounts/mail and maintenance mode disabled. The catalogue's LF
checkout rule keeps its byte limit consistent on Windows.
