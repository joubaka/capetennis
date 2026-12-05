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

Existing same-draw previous-result rules still apply when both players are known:
carry the earlier qualifying decisive played result in destination-player order,
retain its original match reference, and keep it read-only. Do not create another
played match or copy set rows. Walkovers, retirements and incomplete results are
not eligible played-result sources. See
[Previous result stands](monrad-absence-and-carried-results.md#previous-result-stands).

Carried matches display normal per-player scores and a green
"Previous result · First result stands" badge, with the source match in its tooltip.

Reading the draw must not change fixtures, revisions, scores, working bookings or
published snapshots. Later legitimate score entry uses the existing canonical
resolver, which can persist the newly qualified participants and release bookings
for automatic carried outcomes. Do not use a blanket withdrawal reconciliation or
manual registration-ID edits simply to populate names.

Regression owners: `tests/Unit/FlexibleMonradLiveChallengeSlotsTest.php`,
`tests/Feature/Draw/FlexibleMonradChallengeTest.php`, and
`tests/Browser/feed-in-challenge-slots.cjs`. Keep fixed-default, rolling-isolation,
required-partial, one-known-side, previous-result provenance and read-only
footprint coverage. Browser fixtures use fictional records and intercepted
requests; local evidence does not establish deployment or live state.
