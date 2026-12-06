# Automatic feed-in challenge slots

User decision, 5 December 2026: each fixed starting-pair slot in a Feed-in Monrad
draw fills as soon as its own base position is settled. Show a known player beside
**Awaiting player** when the other position is unfinished. The pair becomes ready
when both required source lineages are settled; unrelated unfinished placement
matches do not block it. No extra release button or manual participant assignment
is required.

`FlexibleMonradService::progression()` supplies the runtime feed-in flag and
canonical terminal-outcome metadata. `FlexibleMonradProgression` checks only the
required source ancestry before exposing each slot. A partial score, uncertain
winner or unfinished required feeder must not qualify a player. The fixed source
paths, bracket identities and selected pairs stay unchanged. Legacy fixed graphs
without this runtime mode and rolling follow-on challenges retain their existing
gates; rolling current ranks must never be shown speculatively.

The public and admin renderer labels an unknown challenge slot **Awaiting player**
and retains its original position source as a tooltip. Pending challenges remain
unscoreable. A known side must not be hidden merely because the other side is
pending.

The convenor's court list must use the same canonical ready pair for names,
ready counts, next-on-court eligibility and call buttons, even while the fixture's
stored participant IDs are empty. Reading the page must not synchronize fixtures.
Pending, conflicting, ineligible and automatic outcomes remain uncallable.
Calling a ready challenge on court rechecks event, draw, sources, assigned venue
and the displayed pair under the draw writer's lock order. A server-bound
participant revision covers its ordered pair, draw revision and booking; stale
or missing evidence requires a refresh. Only that legitimate action may fill
compatible empty participant IDs and update playing status, without invoking
global reconciliation or changing any schedule or score. Regression:
`tests/Feature/Draw/FlexibleMonradReadyParticipantTest.php`.

Challenge-decline decision, 6 December 2026: the scorer may record a refusal for
one specific challenge and only for a player already canonically confirmed in
that challenge. An unknown opponent does not prevent recording the intent, but
no winner, W/O or booking release may be invented before both players qualify.
Bind the intent to the exact player and fixture; a replacement player never
inherits it. Earlier played/previous-result evidence remains authoritative.
When the exact pair qualifies, the opponent receives an ordinary match-only W/O;
the refusal never creates event absence, entry withdrawal or DNF. Two declining
players require review instead of an arbitrary winner. Pending cancellation is
audited and repeat-safe; clearing an applied outcome must remove its intent
before canonical rollback, retaining descendant and booking-conflict guards.
Internal actor/audit metadata is not a public draw payload.
Regression owners: `tests/Unit/FlexibleMonradChallengeDeclineTest.php` and
`tests/Feature/Draw/ChallengeDeclineTest.php`; modal save/cancel and scroll cleanup
are covered by `tests/Browser/challenge-decline.cjs` with fictional Blade exports.

Scheduling must use the same fixed feed-in source dependencies: only the pair's
actual feeder paths, rather than the legacy all-base prerequisites. Mixed daily
planning prefers pairs whose two canonical players are known when they compete
for the same available time, before draw order. It must still respect feeder
release, court availability, player rest and daily limits. Explicit sequential
planning and rolling challenge gates retain their separate ordering rules.
Reviewed-slot saving must revalidate the same dependencies; an empty persisted
participant slot is compatible with its canonical player, but a conflicting
nonempty participant or changed source result requires a fresh preview. See
`FeedInReadyFirstScheduleTest` and `DayBatchLiveResultsTest`.

Existing same-draw previous-result rules still apply when both players are known:
carry the earlier qualifying decisive played result in destination-player order,
retain its original match reference, and keep it read-only. Do not create another
played match or copy set rows. Walkovers, retirements and incomplete results are
not eligible played-result sources. See
[Previous result stands](monrad-absence-and-carried-results.md#previous-result-stands).

Carried matches display normal per-player scores and a green
"Previous result · First result stands" badge, with the source match in its tooltip.

Reading the draw must not change fixtures, revisions, scores, working bookings or
published snapshots. A legitimate on-court action can persist its validated ready
pair without changing bookings. Later legitimate score entry uses the existing
canonical resolver, which can persist newly qualified participants and release
bookings for automatic carried outcomes. Do not use a blanket withdrawal reconciliation or
manual registration-ID edits simply to populate names.

Regression owners: `tests/Unit/FlexibleMonradLiveChallengeSlotsTest.php`,
`tests/Feature/Draw/FlexibleMonradChallengeTest.php`, and
`tests/Browser/feed-in-challenge-slots.cjs`. Keep fixed-default, rolling-isolation,
required-partial, one-known-side, previous-result provenance and read-only
footprint coverage. Browser fixtures use fictional records and intercepted
requests; local evidence does not establish deployment or live state.
