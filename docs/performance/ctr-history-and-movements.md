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

### Enriched prospective capture

The additive `2026_12_05_200000_enrich_player_rating_archive.php` migration adds
nullable versioned scale context to each build and unrounded fitted `strength`
(double precision) plus compact activity context to each player/pool observation.
It never changes or backfills existing observations. If only the original archive
schema exists, successful saves continue retaining the original basic archive;
exact retries remain unchanged after the enrichment migration is applied.

Version 1 retains each independent pool's component membership, convergence and
anchor flags, recent-reference membership and IDs, and the calculation's policy
(including classification) and confidence-policy version. The current unanchored
solver uses component-centred logistic strength; this is not a fixed calibrated
scale. Unexpected or unspecified anchor metadata is explicitly marked unspecified.
No names, contacts, raw match rows or opponent lists are copied into this context.
Scale context is limited to 2 MiB and 30,000 membership occurrences per build.

Activity retains the player's own accepted-match, recent-match, opponent/event,
proxy-date and finishing-evidence counters; last direct/eligible activity dates;
and connection status/age/reference date. Missing metrics remain null rather than
invented zeroes. The accepted-match and proxy-match histograms count the pool's
accepted evidence by its confidence date, without storing individual match rows.
An available empty histogram means no accepted matches; null means unavailable.
Proxy dates must not establish that a match was actually played during an award
period. `recent_played` uses the confidence policy's 90-day window, not a weekly
or monthly count, and rolling-counter subtraction is not period participation.
Capture bounds accepted matches across all pools at 100,000 and each player's
activity JSON at 32 KiB. Invalid or oversized enrichment fails the transaction
instead of truncating data or replacing the last coherent current rating.

These private fields prepare future continuity and activity checks. They neither
relax the existing movement eligibility rules nor implement a stable-scale mover
metric, weekly/monthly awards, automatic publication or notifications.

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

### Reconstructed Instagram months

Starting with the January 2027 report, the first-day Instagram command builds
both private snapshots in a month-specific batch before requesting publication.
Existing verified artifacts are reused on retry. Explicitly configured historical
batches remain read-only. Previews never trigger a rebuild or substitute partial
saved dates. Green/Yellow appears first when available. Orange and Red share
one image with independent rankings when both qualify.

For a reconstructed month, compare the previous month's closing
ratings with the last day of the requested month. Both cutoffs include the
entire SAST day. The saved-score rules above remain unchanged.

When membership changes, `InstagramReconstructedMovers` can show a separate
reference-adjusted estimate within one pool. A strict majority of each recent
group must be shared, with at least ten shared eligible players. These are
editorial safeguards. Both fitted groups must have converged without trial
anchors. Centre each date's strengths on the same eligible players, then apply
the model's score conversion and rounding. Label these gains as adjusted in
the graphic and caption. They can differ from individual profile changes.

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

### Separate exact-date reconstructions

`php artisan player-ratings:reconstruct YYYY-MM-DD` checks a retrospective
all-player calculation without saving. Add `--save` to retain an immutable
private artifact at
`storage/app/private/player-rating-reconstructions/YYYY-MM-DD.json`.
The date is an inclusive Africa/Johannesburg calendar cutoff using canonical
evidence dates; proxy dates do not establish verified match completion times.
This is a reconstruction using the model and currently available published
source records at build time, not proof of what was displayed on that date.

The artifact records its actual build time, model/policy/source provenance,
historical publication guard, independent Red/Orange/Green-Yellow pools,
confidence and comparison context, and rated-player counts. Players without
eligible evidence in a pool remain unrated; no other pool or zero is substituted.
Conflicting saves for the same date are rejected and the existing file retained.
These files contain private source identity context: do not publish them or
expose them through a new reader without authorization and publication checks.
The command never replaces current ratings, monthly histories or actual archive
rows. Production execution still requires explicit authorization.
Focused regressions: `tests/Unit/PlayerRatingReconstructionTest.php`.

Local code and tests do not create a production archive. Deployment, the exact
allowlisted migration and subsequent successful canonical saves are separate
steps. Do not run all pending migrations, backdate new builds, reconstruct old
days into the actual archive, or trigger notification jobs to populate a report.

Owning sources are `PlayerRatingArchive`, `PlayerRatingMovements`, the archive
guard in `PlayerAbilitySnapshotStore`, and `PlayerRatingMovementsController`.
The page is **CTR → Movements** for Super Users. The required migration is
`database/migrations/2026_12_05_190000_create_player_rating_archive.php`, explicitly
listed in `deploy.config`. Enriched capture additionally requires
`database/migrations/2026_12_05_200000_enrich_player_rating_archive.php`, also
explicitly allowlisted. These paths do not authorize production execution.
Focused regressions live in
`tests/Feature/PlayerRatingMovementsTest.php`; deployment allowlist checks live
in `tests/Unit/DeploymentConfigTest.php`.

## Monthly Instagram comparisons

An entry in `instagram.monthly_reconstructions` selects one private reconstruction
batch and two inclusive dates in the reporting month. Keep the batch in the
private storage tree used by `PlayerRatingReconstruction::loadBatch`. Verify both
artifacts on the deployment host before enabling a report. The publisher checks
integrity, current model and policy, source visibility and CTR approval. If the
configured pair fails validation, withhold the post without switching to archived
scores. Other months use eligible saved builds. Never copy these estimates into
the actual build archive.

Only pools with eligible gains appear. A single pool uses signed slide 1 as a
standalone image. Two or three pools use a carousel without a cover. Rank gains
at four decimal places and round only for display. See
`InstagramCalendarMonthMoversTest` and `InstagramMonthlySingleImageTest`.
