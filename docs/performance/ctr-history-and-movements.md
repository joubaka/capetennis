# Saved CTR history and movement reports

CTR movement reports compare actual retained successful calculations, not
reconstructed ratings or points awarded for a match. The normal calculation
schedule stays at 03:02 Africa/Johannesburg. Reads never calculate, enqueue a
refresh, archive data or change a rating.

## Capture and dates

After the archive migration is applied, each successful canonical current-rating
save retains its build provenance and compact player ratings in the same
transaction. Exact retries are idempotent; a different same-day calculation is
a separate immutable build. A failed calculation or archive write must not
replace the coherent saved current rating. No historical day is manufactured
from today's calculation or the reconstructed monthly history.

Reports select the latest retained successful build on each exact requested
SAST calendar date. Daily, weekly and monthly presets compare the selected end
date with the previous day, seven days earlier or the previous calendar month;
custom dates allow a specific Monday, Friday or other baseline. Requested dates
and actual build times remain visible. Missing days do not silently use another
day's rating. Retention begins with successful saves after deployment and the
reviewed migration; comparisons require both dates to have archived data.

## Meaning of movement

Only compare one independent ball pool at a time: Red, Orange or normal
Green/Yellow CTR. Both endpoint scores must be comparable, with the same model,
policy, comparison group and recent reference group. A changed group, newly rated player, absent endpoint
or local estimate is reported separately rather than assigned a fabricated gain
or loss. An unchanged value is different from an unavailable comparison.

The initial comparison-group and recent-reference checks are conservative: a changed membership hash
can prevent a ranked delta even when a future reviewed reference-continuity
method might establish comparability. Do not relax it by accepting arbitrary
overlapping players. A saved-score increase is not proof of improved playing
ability; recency, evidence and the comparison network can affect fitted values.

## Access and historical validity

Movement reports are Super User only and private/no-store. Names come from
current canonical player identities. Filters and pagination must remain bounded;
an event filter resolves participants from that exact current event rather than
trusting supplied player IDs or granting access to another event's data.

An archived calculation remains a record of what was actually saved. Normal
registration lifecycle changes and replacement of finishing-position rows do
not erase that record. Its read guard still checks live positive publication
gates, captured event/division/player relationships, source identity and ball
context. Revocation, ambiguous or reassigned identities and changed pools must
withhold the affected comparison. This historical-record guard does not weaken
the strict validation required to build or replace current ratings or history.

Archived rows are not public draw payloads, Plus membership or private opponent
history permissions. The existing linked-player/opponent restrictions continue
to govern ordinary Plus draw viewers.

## Operations

Local code and tests do not create a production archive. Deployment, the exact
allowlisted migration and subsequent successful canonical saves are separate
steps. Do not run all pending migrations, backdate new builds, reconstruct old
days into the actual archive, or trigger notification jobs to populate a report.

Owning sources are `PlayerRatingArchive`, `PlayerRatingMovements`, the archive
guard in `PlayerAbilitySnapshotStore`, and `PlayerRatingMovementsController`.
The page is **CTR → Movements** for Super Users. The required migration is
`database/migrations/2026_12_05_190000_create_player_rating_archive.php`, explicitly
listed in `deploy.config`. Focused regressions live in
`tests/Feature/PlayerRatingMovementsTest.php`; deployment allowlist checks live
in `tests/Unit/DeploymentConfigTest.php`.
