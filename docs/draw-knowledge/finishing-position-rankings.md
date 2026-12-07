# Live rankings from event finishing positions

User decision, 6 December 2026: **Cavaliers Primary School Rankings 2027** uses
the current Cavaliers trials' six U11/U12/U13 boys' and girls' divisions. The
ranking year is a display label; it does not advance ages or rename the source
event. Its source is one explicitly configured event and selected draws.

Use `FlexibleMonradService::state()['positions']` after its Cavaliers/medical
projection. Publish player rows only when that division's `positions_complete`
is true. Unfinished or reopened divisions show **Results under review**, without
provisional numeric rows. A numeric base position alone is not final while
challenges remain unresolved.

Include a unique, definite single player with an active canonical registration
and actual position 1–32. Exclude DNF, inactive/withdrawn/refund/cancel variants,
vacant positions, byes, unknown identities and unplaced players. A medically
retained numeric position remains eligible when the registration is active;
medical classification is not a registration withdrawal. Never expose its
private reason. Preserve the actual position numbers and gaps: do not renumber
remaining players or pad a smaller division to 32.

This is a live event-position source with the existing rankings appearance,
division selector, name search and printing. Do not calculate series points,
counting legs or CTR, use a points-specific player detail route, or save a
duplicate finishing-result run. `DrawResultOrderService` and the ordinary saved
event-results workflow compact positions and therefore cannot supply this list.

Ranking definitions start private. Management and preview require
`event.manage` for the exact source event; a scorekeeper alone cannot manage or
publish them. Changing the configuration must not change source events, draws,
scores, schedules, nominations or series membership. Publication has its own
explicit action and must not invoke series/JTA ranking notifications.

Public requests use strict guest source visibility even for a signed-in staff
visitor. Check the definition and source event/draw publication before cached
rows or conditional 304 responses. Private preview is separate and no-store;
never warm a public cache from staff-only source access. A private source event
hides the public ranking; an unavailable draw clears that division's rows.

Published event-position rankings also belong in the homepage's **Series
Rankings** discovery list, linking to their public event-position page. Apply
the same guest visibility checks as the Rankings directory, including for
signed-in administrators. This placement does not convert them into points
series, change series membership, or publish a private definition or source.

Follow current published positions automatically. Cache bounded projections and
fingerprints covering configuration, draw revisions, relevant outcomes/results,
entry status, identity and publication changes. Coalesce rebuilds rather than
running all draw graphs for every visitor. Background polling pauses while the
page is hidden and retains division/search controls when rows change. It must
also clear stale visible rows when their publication is revoked.

If the public build lock times out, refresh source eligibility and publication,
then recompute the fingerprint and retry only that exact cache key. If still
missing, serve a fresh read-only projection without writing the shared cache or
releasing another request's lock. Retain the final publication recheck. Normal
requests still coalesce builds; contention can incur a duplicate uncached build,
but must not cause an unhandled timeout or fall back to stale/private rows.
The 7 December 2026 isolated SQLite regression run covered held-lock HTML/JSON
responses, changed player identity, draw/ranking publication revoked while
waiting, unchanged source records and reuse of the exact current cached payload.

Owning boundaries: `EventPositionRanking`, `EventPositionRankingPolicy`,
`EventPositionRankingService` and the dedicated event-ranking controllers/views.
Keep the independent source separate from the existing persisted series runs.
Implementation regressions must cover all six divisions, preserved gaps,
medical inclusion, inactive exclusions, duplicate identities, reopened draws,
source-event isolation, publication/cache invalidation and read-only footprints.

Regression owners: `tests/Feature/EventPositionRankingTest.php`,
`tests/Browser/event-position-rankings.cjs` and `DeploymentConfigTest`. The new
definition table requires exactly
`database/migrations/2026_12_06_150000_create_event_position_rankings.php`.
Allowlisting and local migration tests do not authorise production execution,
real ranking creation or publication.
