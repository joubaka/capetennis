# Three-day feed-in trials schedule

User decision, 3 December 2026: generated individual 16- and 32-line feed-in
draws can use a three-day programme with no more than three matches per player
per day. The Schedule page supplies venues, courts, daily opening/finishing
times, match duration, player rest and court gap. The preset generates a full
private preview; saving and publishing remain separate actions.

The modern Draws hub's **Schedule all draws** entry opens the compact full-event
setup on the Schedule page. The scope is the complete current event draw set,
independent of row selections, searches or publication filters. Set all three
days' hours and select real event venue/court labels independently per draw/division,
including separate boys' and girls' selections. Selected court counts remain visible.
Each division uses a native expandable section, initially collapsed, whose header
updates its selected venue/court summary; closing a section never changes settings.
Different divisions may select the same venue or physical court: the shared calendar
serializes bookings on that court, rather than multiplying its capacity.

The server requires every current draw, exactly one court pool per draw/division and every configured
match. Unsupported, ungenerated or locked draws block this preset explicitly;
new draws added after preview invalidate the full-event save. Round court pools
are expanded and normalized through `RoundVenueSetup` in memory during preview,
then saved atomically with the complete schedule only after capacity, scope and
stale-state checks. Existing saved and played bookings are not automatically
moved. There is no venue-only or partial-day save in this mode. Failure must
leave both bookings and court preferences unchanged. See `EventThreeDayProgramme`,
`EventThreeDayProgrammeTest` and `tests/Frontend/event-three-day-schedule.test.cjs`.

Saved per-draw settings prefill each division independently; explicit empty settings
remain empty. Otherwise current per-draw round/court allocations take precedence
over legacy age pools, which are a fallback only. Generating does not migrate saved
preferences; successful complete saves store independent draw pools. Old age-only
requests must reload the setup. Missing, duplicate and foreign draw pools are rejected.

Full-event generation uses one setup followed by automatic bounded preview batches.
Each batch continues the canonical global pending-match order, rather than finishing
one division independently of programme barriers. It pauses after 64 placements or
10 seconds of search, then returns the genuine allocation count and last division.
The search deadline is checked between completed placements: preparation, replay and
an in-progress candidate iteration are outside that check, so it is not a hard
10-second HTTP limit. Measure complete request and final-save times separately.
Preparation stays indeterminate; percentages stay below 100 until the final combined
preview arrives. Completion can include unallocated matches and never implies that
the schedule can be saved.

Checkpoints contain scalar canonical rows, options and diagnostics only, behind a
random actor/event-bound token with a 30-minute lifetime. Each step rechecks current
graphs, settings, player identities and external court bookings before replaying all
prior unsaved court/rest reservations, daily workload, dependencies and fairness.
Expected-step checks, a lease and cached retry response prevent duplicate advances.
Expired, foreign, busy or stale checkpoints fail closed. Nothing is booked or published
by generation. Final save reuses the complete server-owned preview and still performs
the canonical locked revision, court, rest, daily-limit and atomic-save checks, without
repeating the full allocation search. Manual preview edits discard the cached-save token.

Daily workload caches are request-local: immutable feasible entrants are cached per
fixture, baseline counts per graph/day, and errors by affected real-player versions.
Reservations invalidate both old and new dates, including shared profiles across draws.
Scalar match projections are shared among programme, round, node, daily-limit and
calendar preparation, and reused across batches only after a fresh bounded raw
fingerprint of graph, fixtures, results, settings, entry/replacement eligibility and
profile membership. Authorization is never cached; external graph evidence and the
shared court calendar remain fresh. Registration/profile display data is eager-loaded
because node labels otherwise cause repeated per-fixture queries.

The calendar indexes physical courts and expanded identities, then applies the same
participant-group, court and rest predicates as the original full scan. Reservations
update both indexes, including checkpoint replay; cloning keeps indexes independent.
The participant index excludes already-disjoint groups before merging candidate slots;
physical-court conflicts always remain included. Fresh daily-limit replay writes bookings
directly only when both computed-result caches are empty; subsequent reservations retain
full old/new-date and shared-identity invalidation.
Venue-history warnings skip scanning only when the eligible history-venue index
proves no other venue exists for that real identity. Any different venue, including a
future booking, keeps the original at-time filter and stable latest-booking sort.
A necessary capacity preflight groups overlapping physical-court pools per programme
day and compares pending match duration against their court-minute union minus exact
existing occupancy. It excludes fixed demand already subtracted from availability and
does not add rest/gap to demand. Insufficient capacity fails early; passing this lower
bound never proves feasibility or relaxes routes, rest or daily limits.

Never remove daily limits to improve performance. See DailyMatchLimitTest's uncached
reference comparisons and the explicit synthetic benchmark in
`tests/Performance/EventSchedulePerformanceTest.php`. Benchmark playoff pairs must
be set through draw settings `playoff_config`; draft-only flags are not authoritative.

Normal JSON previews remain available. Optional same-request NDJSON progress retains
JSON request negotiation with `X-Schedule-Progress: stream`; deployment proxy buffering
can delay frames. The full-event button uses bounded JSON batches, so it does not rely
on streaming or a long single request. Hosting HTTP failures retain safe status details,
and valid canonical JSON previews remain compatible with the stream reader.

For a full 32-player draw, use nine logical slots, three per day:

| Slot | Programme |
| --- | --- |
| Friday 1 | Main last 32 |
| Friday 2 | Main last 16 and feed-in round 1 |
| Friday 3 | Feed-in round 2 and eligible lower placing matches |
| Saturday 1 | Main quarterfinals, feed-in round 3 and lower placing matches |
| Saturday 2 | Main semifinals, feed-in round 4 and lower placing matches |
| Saturday 3 | Feed-in round 5 and lower placing matches |
| Sunday 1 | Main final, third-place match, feed-in final and remaining placings |
| Sunday 2 | Selected base position challenges (2–3, 4–5, etc.) |
| Sunday 3 | Optional current-position 3–4 follow-on |

Lower placing matches follow their actual graph dependencies, not display
match numbers. A 16-line draw keeps its opening two main rounds on Friday,
semifinals on Saturday and final on Sunday. Byes and disabled challenges do
not consume playing capacity. All configured playable fixtures must remain
included. The conditional repeat against position 2 can require ten slots
and a fourth Sunday match; the preset rejects that configuration without
silently disabling it. Organisers must explicitly review their playoff choices.

Logical slots are ordering constraints, not fixed clock-time waves. The shared
planner allocates actual court times inside each day's window, honours feeder
completion/rest and existing bookings, and checks every possible player path
against the daily limit. Insufficient capacity remains visibly unallocated;
the full programme cannot be saved partially. Existing played or fixed matches
remain fixed and must fit their assigned programme day. No publication changes
occur when generating or saving a programme.

Owning sources: `ThreeDayFeedInProgramme`, `ScheduleProgramme`,
`EventVenueScheduleService`, `DailyMatchLimit`. Regressions:
`ThreeDayFeedInProgrammeTest`, preset cases in `IndividualMonradProgrammeTest`.
