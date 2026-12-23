# Draw questions and verified solutions

## Keep unrelated matches on court after scoring

Flexible Monrad reconciliation must retain `STATUS_PARTIAL` for an unresolved,
nonautomatic match only when both distinct players are known and their ordered
registration IDs are unchanged. Saving another match's result must not reset
that active court. Changed participants, unknown future pairings and automatic
closures must still clear obsolete playing state. Do not bulk-restore historical
flags from audit history without an organiser's review.

In the venue workspace, removing an on-court flag requires the explicit
**Yes, mark off court** action. **Keep on court**, Escape and closing the dialog
send no match request. Confirmation defaults to cancellation and captures only
the selected fixture; saving a completed result needs no separate off-court step.

Sources: `FlexibleMonradService::resolve()` and
`resources/views/frontend/scoring/workspace.blade.php`. Regression coverage:
`tests/Feature/Draw/FlexibleMonradTest.php` and
`tests/Browser/scoring-court-status.cjs`. To generate fictional browser input,
set `CT_COURT_STATUS_QA_HTML` to a private local HTML path while running the
on-court regression; the browser harness reads
`storage/framework/testing/court-status-workspace.html` and intercepts all
requests. Local verification does not establish deployment or live state.

## Automatic starting-position seeding

The Flexible Monrad editor can replace draft starting positions using nomination
list order, or (for Super Users) the draw's validated saved CTR pool. The mixed
choice keeps the first sixteen eligible nominees in nomination order and orders
only the remaining players by CTR. Nomination order uses the exact event and
division's unarchived roster positions, with nomination ID as the stable fallback.
For Cavaliers trials, authorized private-roster readers (Super Users or assigned
administrators with the admin role) instead use the saved selected list from
the nominations workspace, including changes not yet published. This uses the
exact event/division/player IDs and only eligible draw registrations. Preserve
the original saved-list position before filtering eligibility; the draw-relative
rank is separate. An existing empty saved list is authoritative, while absence
of a saved list retains the published-nomination fallback. Other draw readers
retain the published source; public draw data never includes private placement
suggestions. Reading the list never publishes nominations or reseeds an existing
draw. The ranking dialog identifies which source is in use. Regression:
`FlexibleMonradTest::test_cavaliers_draw_rankings_use_the_saved_selected_roster_without_publishing_or_reseeding`
and `FlexibleMonradTest::test_cavaliers_private_nomination_ranking_is_withheld_from_other_draw_readers_and_public_payloads`.
Bracket positions separate the top two seeds into opposite halves and the top
four into separate quarters; empty opening positions become byes. This changes
only the editable draft and supports Undo; saving, fixture generation and
publication retain their existing guards.

CTR reads use `BallRatingContext` and `PlayerAbilitySnapshotStore::current()`;
never fit on GET or borrow another ball pool. Missing, invalidated, non-comparable or
different-component scores use nomination/registration order with an explicit
message. Added system players remain in the field with that fallback until a
fresh projection is loaded. Public config omits the private suggestion data.

Normal draft seeding uses the latest valid saved CTR, matching canonical name
badges. `current()` validates the saved policy, model and publication context;
its date-only `snapshot_stale` means an earlier successful update, not an invalid
rating. Do not discard every available rating merely because the date changed.
Show the saved as-of date and **update pending** qualification in availability
and ranking views. Invalid source/policy/publication reasons, unavailable pools,
non-comparable ratings and differing components still fail closed. This replaces
the earlier blanket same-day freshness check for this editor only; the separate
CTR Certified planner keeps its own stricter freshness policy. No read fits or
refreshes a rating. Regression: the automatic-placement feature test checks a
previous-day valid saved rating remains numeric while an invalidated saved
snapshot is withheld.

Super User availability diagnostics map only the canonical snapshot store's
known static failure reasons to safe codes: missing snapshot, earlier
model/policy, unreadable snapshot, changed source publication/context, or read
budget reached. Unknown reasons use generic unavailable wording; never project
raw exception text or infer a missing player's rating from a global failure.
Ordinary roles receive no snapshot reason, and public projections omit placement
data. See `FlexibleMonradPlacementReasonTest` and the placement frontend tests.

The read-only **View rankings** dialog shows nomination top sixteen, the full
eligible draw nomination list, and (Super Users only) the full comparable CTR
list with numeric ratings, the exact ball pool and canonical Suggested CTR
qualification. It shares the placement sorter but never changes draft positions
or seed numbers. Its draw-relative rank is distinct from the original recorded
nomination position; missing original positions and unavailable CTR remain
explicitly unavailable, never invented. Full lists use the actual eligible
field count rather than truncating at thirty-two players. Regression:
`tests/Frontend/flexible-monrad-rankings.test.cjs`.

Private placement-method markers distinguish nomination, CTR, unavailable-CTR
fallback, registration order and subsequent manual edits. They persist with the
draft and are bound to each player's recorded starting path and seed; changing
either marks the placement manual, while Undo restores the earlier method.
Legacy drafts without recorded methods remain unknown. These are editorial
placement descriptions, not server-attested rating evidence or authorization.
The public viewer and public refresh omit the private marker map. New CTR
markers retain the existing Super User restriction. The editor reports the
current pool's comparable-rating count and withheld/saved-update/different-component
states. Applying mixed seeding reports whether CTR reordered its remaining
portion or agreed with nomination order; it never claims CTR influence when no
comparable tail scores exist or the field has no players after seed sixteen.
Regression: the placement frontend tests and
`FlexibleMonradTest::test_placement_sources_save_privately_and_manual_changes_cannot_retain_automatic_attribution`.

Sources: `app/Services/Draw/FlexibleMonradPlacement.php`, `public/js/flexible-monrad.js`.
Regression: `FlexibleMonradTest::test_automatic_placement_projection_scopes_nominations_and_ctr_to_the_draw_and_role`,
`tests/Frontend/flexible-monrad-placement.test.cjs`. These source references do
not establish production deployment or acceptance.

## Flexible Monrad seed labels and public visibility

Seed numbers are saved by registration identity in the draft JSON, separately
from bracket slots. Automatic placement records the full chosen order; moving or
swapping players preserves their seed. The starting-position picker can change
or clear a seed before generation. Seeds must be unique positive numbers within
the bracket size and belong to eligible players in that draw. Existing draws
without recorded seeds remain unseeded; never reconstruct historical seeds from
slot order or current ratings. Names use a compact `[seed]` suffix in the editor,
generated brackets and print output.

Administrators and Super Users can see recorded seeds, including in their
signed-in public viewer. Guest and other-role public responses omit the entire
seed map unless **Show seed positions publicly** is enabled. Even when visible,
the public map is restricted to participants in the generated graph. Role-specific
public pages are private/no-store. Raw placement ratings are not seed labels.

The shared Flexible Monrad **Draw options → Show seeds** dialog is available
in the management editor and to Administrators and Super Users on the public
viewer. Guests and other-role public viewers receive neither the option nor its
dialog, and ignore stored browser preferences, following the organiser’s public
seed visibility instead. The dialog filters labels for authorized viewers:
none, seeds 1–4, seeds 1–8, all available seeds, or a custom upper
limit. This preference is stored in that browser per draw and applies to browser
printing. It only filters the seed map already authorized by the server; it
does not change saved seeds, starting positions or public visibility.
The individual event draw list exposes the same preference through each
Flexible Monrad row's **Actions → Show/hide seeds**. Its modal opens the stored
choice for that draw and writes the same `ct-draw-seeds:<drawId>` browser key;
Cancel or Escape does not save. Invalid custom limits are rejected, unavailable
storage reports an error, and closing returns focus to the visible Actions
button. This local display choice is available on locked draws because it
does not call the organiser's publication endpoint. Regression:
`HeadOfficeDrawOverviewTest`, `tests/Frontend/head-office-seed-display.test.cjs`.

The visibility switch requires a saved draft and the existing draw-publication
capability, a current revision and an unlocked draw. Its dedicated service changes
only visibility and audit/revision metadata, including after publication; it does
not save unsaved placements or alter fixtures, results or publication. Ordinary
draft saves preserve the stored visibility setting, preventing a placement-only
convenor from changing it. Undo and bracket resizing must display the server's
current visibility setting. Regression: `FlexibleMonradSeedTest` and
`tests/Frontend/flexible-monrad-seeds.test.cjs`.

Paths below are relative to the repository root. Test references are executable coverage, not a claim they all passed in this review. See [verification](verification.md).

## DK-28 — Number new standalone knockout draws by progression round

**Rule:** New Playoffs only, Monrad only, Feed-in Monrad and Custom Monrad fixtures are numbered across progression stages, rather than completing one branch first. Within a stage, main-draw matches come first, then placement sections from highest finishing positions downward, retaining top-to-bottom topology order. Byes create no fixtures or number gaps. Main-round depth prevents a bye from promoting a quarterfinal ahead of remaining opening matches; placement and challenge stages follow their feeder/prerequisite dependencies.

**Scope:** `FlexibleMonradCompiler::fixtureOrder()` supplies numbering order only during new generation in `FlexibleMonradService`. Graph keys, feeder relationships and layout order remain stable. Existing generated fixtures retain their stored numbers. Reopening/regenerating any existing draw is a separate, explicitly scoped operation; this default does not authorize it. Round-robin-derived playoffs use separate generators and retain their current numbering.

**Sources:** `app/Services/Draw/FlexibleMonradCompiler.php`, `app/Services/Draw/FlexibleMonradService.php`, and `app/Http/Controllers/Backend/DrawSetupController.php`.

**Regression:** `tests/Unit/KnockoutMatchNumberingTest.php` passed locally on 4 November 2026: 5 tests, 512 assertions, covering full and bye-containing draws, placement stages, direct entrants and rolling challenge prerequisites. `tests/Feature/Draw/FlexibleMonradTest.php` includes generation/state and existing-number preservation coverage. Test results do not establish deployment or live draw recreation.

## DK-01 — One group finishes before the other starts

**Question:** Can round-robin groups alternate rounds, with larger groups first?

**Rule:** For individual RR scheduling, visit round 1 of each group before round 2. Within a round visit larger groups first; equal sizes use group name. Use full membership even for a partial fixture selection. Smaller groups stop contributing after their final round. Preserve fixed/played assignments, rest, availability and feeders. This does not change team-tie ordering.

**Solution:** `app/Services/Scheduling/EventVenueScheduleService.php::configureRoundRobinGroupRotation()` adds group-turn dependencies using phase, round, full group size and name. In a one-day **Mix draws · fill available courts** batch, those turns are ordering preferences instead: another ready round/group may use a free court without waiting for unrelated matches to finish. True player/rest and playoff feeder dependencies remain mandatory. Sequential and legacy planning retain group-turn barriers. Replanning is distinct from changing an already played schedule.

CTR planner independent groups are separate draws. Applied `CtrDrawPlan` receipts group
selected draws from the same event, plan and category into one rotation programme.
These programmes retain round/group finish barriers in mixed day mode too: larger
groups start each round first, smaller groups stop after their last round, and the
longer group finishes last. Equal group names across independent draws use stable
draw/group IDs. Sequential day draw priorities collapse the programme into one
block to avoid contradictory draw-order barriers. Unrelated plans, categories,
draft previews and other events do not share these dependencies. Fixed/played
bookings remain preserved as turn prerequisites; contradictory saved turns fail
with a review message rather than moving bookings. Unsaved prerequisite matches
must fit before an already fixed later turn. Membership priority uses full groups even when planning
only selected fixtures. Changes to applied programme lineage invalidate schedule
previews. `CtrProgrammeSchedulingTest` covers 4+4+8 across three independent draws
in normal, mixed, sequential and partial-selection planning, fixed/played turn
prerequisites, conflicting saved turns and lineage isolation.

The daily match cap is a saved event policy. An unchecked edited box does not override a saved cap in preview or manual requests. Save timing settings through the canonical endpoint first; the day planner rejects an unsaved toggle change or an effective server-policy mismatch before displaying a misleading preview. Failed timing saves must not synchronize saved-policy state.

Preview callbacks compare the request generation returned by the canonical `post()` helper with the current generation. The helper increments that generation itself: capturing it before calling the helper discards every successful preview. The frontend regression executes the real helper and callback together to cover both successful rendering and rejection after a selection changes during the request.

Direct unresolved playoff pairs from the same source group or the same pair of source groups may share a time only when their exact group/position pairs are disjoint and in range, their draw/group ownership matches, the combined source groups have no duplicate registrations or real-player membership, and neither fixture has incoming feeder links. This includes A1–B1, A2–B2, A3–B3 and A4–B4 placement finals: all four may use separate available courts together after qualifying matches and player rest. `ScheduleAvailability::roundRobinPositionGroup()` supplies this proof consistently for preview, apply and saved bookings. Overlapping positions, round-robin matches, other draws and ambiguous identities retain conservative possible-player reservations; court occupancy always remains mandatory. `CrossGroupFinalsSchedulingTest` covers four-court filling, concurrent cross-group finals, saved reservation reload and rejection of invalid sources or shared identities. Existing saved bookings remain fixed until explicitly replanned; this code change does not itself alter them.

**Regression:** `tests/Feature/Draw/RoundRobinGroupRotationSchedulingTest.php` covers 5 versus 4, four unequal groups, day batches, partial selections and spare courts. `EventVenueScheduleTest` verifies same-group disjoint position pairs share separate courts after RR rest, while a shared source position forces serial play. `MixedRoundRobinCourtFillTest` covers mixed 7/6-player draws, 15-minute court use, rest, fixed bookings and playoff feeders; `ScheduleDailyLimitTest` protects the saved policy. `tests/Frontend/schedule-day-batch.test.cjs` covers unsaved-policy, failed-save and asynchronous-edit behavior.

**History:** `01a190a7-897e-7d20-abec-ca1228e55b29` (Check orange ball match duplicates); `01a1910c-30c6-7af3-97a6-0cae7efe2751` (larger-groups-first scheduling request).

## DK-02 — A valid drawn score is rejected or disappears from totals

**Question:** Can an RR match finish 3–3 or 5–5 and share points?

**Rule:** Valid individual RR draws count as completed, with win/draw/loss points 2/1/0. Do not infer incompleteness merely from a null winner. An incomplete or invalid score is not a draw. Timed playoff ties require a separately selected deciding-point winner while retaining the actual tied game score.

**Solution:** `app/Services/IndividualMatchOutcomeService.php` resolves winners and draws; `app/Domain/Draws/Services/StandingsService.php` shares canonical points. Scoring and counters must use these semantics.

The opt-in `best_of_3_full_start_2` preset is a decisive competition format:
each set starts at 2–2, totals include those starting games, and a played result
requires two completed set wins. It never accepts an unfinished tied score as
a draw. The selected Interpro feed-in likewise requires decisive preset scores;
ordinary historical RR draw formats retain their supported draw semantics.
Retirements retain the actual stopped score (including 2–2) through their
separate result type; walkovers have no invented set rows. See
`StartAtTwoScoringTest`, `ScoreValidationServiceTest` and the Interpro guide.

Two-stage draws select RR and playoff scoring separately. Fixture stage chooses
the effective validation, outcome, timing and score-entry guidance. Missing
playoff choices retain historical RR fallback while setup prompts before play;
both explicit choices are required in the two-stage settings form. This requires
the exact allowlisted `2026_11_27_140000_add_playoff_score_format_to_draw_settings.php`
migration. See the [Interpro scoring guide](interpro-round-robin-feed-in.md) and
[round-robin tie policy](round-robin-ties.md) for the separate standings decision.

**Regression:** `tests/Feature/Draw/TimedDrawScoringTest.php` covers both score routes, all RR formats, idempotency, invalid partials, deciding points and downstream protection. `tests/Feature/Draw/RoundRobinProgressTest.php::test_timed_draw_review_includes_draws_in_played_and_canonical_points()` protects review totals.

**History:** `01a190d0-4597-7241-88ec-2bf2a5b8f8b8` (drawn-score request); `01a19332-4f59-7502-a1b2-8d51dc32879d` (Check page match count); `01a1896b-2cd4-7a83-8924-9115c777af8d` (Audit draw settings). Counter fixes do not create or schedule additional playoff matches.

## DK-03 — Booking duration is confused with scoring format

**Question:** Why does a short scheduled match still reject timed scoring?

**Rule:** A timed court booking does not select a draw's scoring format. Confirm both settings. Playing time, court changeover and player rest are separate constraints.

Manual eligibility and saving must resolve `scoreFormatForStage(fixture.stage)`:
a timed playoff may be shorter than 15 minutes even when its RR is set-based;
a set-based playoff retains the 15-minute minimum even when its RR is timed.
Move-conflict explanations must pass the preview match's stage to the timing
resolver, so court occupancy and dependent release use that stage's duration.

**Solution:** `app/Services/Scheduling/MatchTimingService.php` resolves timed defaults and saved booking timing. A 15-minute game with a 5-minute court gap reserves 20 court minutes; this does not mean 20 minutes of play or automatically define rest.

**Regression:** `tests/Feature/Draw/TimedMatchSchedulingTest.php`, `tests/Feature/Draw/ScheduleAuditTest.php::test_saved_court_turnaround_is_checked_separately_from_playing_time()`.

**History:** Audit draw settings and the drawn-score request above. The later workflow audit identified timing-preservation and readiness improvements as recommendations; do not claim every recommendation was implemented.

## DK-04 — Playoff slots stay empty after group scores finish

**Question:** Can qualifiers fill already scheduled playoffs without losing their times?

**Rule:** Review every group after all required RR results exist, confirm the current standings snapshot, and resolve source slots in place. Repeated confirmation must not create duplicate fixtures. Reject stale standings, conflicting occupied slots, unauthorized actors and protected downstream results.

**Solution:** `app/Http/Controllers/Backend/RoundRobinController.php::progress()` rechecks the review under lock and resolves existing sources before progression. Preserve fixture IDs, RR scores and bookings.

**Completion prompts:** `RoundRobinProgressReadiness` supplies canonical completed-outcome counts to the authorized review, draw workspace and venue scoring. Ordinary playoffs count their RR matches; staged formats count only phase-one matches, ignoring prepared later fixtures. Saved partial sets do not count; valid timed draws and scoreless walkovers do. After saving a result, offer explicit review for playoffs, equal-position second groups or an explicitly selected pending hybrid, using its actual destination. Wait for the score modal to close and retain the manual review action when dismissed. If every outcome is complete but ties, eligibility or topology prevent qualification, show a warning directing the user to standings; keep progression disabled and never invent a winner. Confirmed staged draws, including historical converted hybrids, never offer progression again. No prompt automatically qualifies players or invokes historical conversion. See the shared prompt scripts, `PendingHybridRoundRobinService`, DK-10 and their focused regressions.

**Regression:** `tests/Feature/Draw/RoundRobinProgressTest.php` covers in-place Main/Plate resolution, repeated progression, stale snapshots, event authorization, rollback and scored downstream fixtures.

**History:** `01a190e5-d917-7311-87e8-9cc539a602be` (Check Arrensburg playoff progression). Its later turns supersede earlier audit gaps about missing draws/points in review.

## DK-05 — One challenge waits for an unrelated placement match

**Question:** Why does one 2–3 playoff populate while another stays blank?

**Rule:** Rolling challenges wait for the base positions and earlier challenge stages that actually feed them. A lower placement match outside those sources must not block them. Original fixed challenge compilation and rolling challenge normalization have different gates; do not remove all prerequisites globally.

Feed-in Monrad now fills each fixed starting-pair slot independently from its
canonically settled source, showing **Awaiting player** on an unfinished side.
Both sources ready the pair without waiting for unrelated placements. This
format-specific runtime behavior does not remove legacy fixed or rolling gates.
Fixed feed-in scheduling and reviewed saves use these same actual feeder paths.
Mixed daily previews prefer known pairs at equal available times, while retaining
rest, court and daily-limit checks. Regression: `FeedInReadyFirstScheduleTest`.
The convenor list also uses that ready pair for names and call eligibility;
on-court writes revalidate the displayed pair without changing bookings.
Regression: `FlexibleMonradReadyParticipantTest`.
An authorised scorer can record a challenge-only decline for a confirmed player
while the opponent is pending. The intent must not become W/O before that exact
pair qualifies, transfer to a replacement, or create event absence/DNF. See the
same guide for cancellation and prior-result protections.
See [Automatic feed-in challenge slots](feed-in-challenge-slots.md).

**Solution:** `app/Services/Draw/FlexibleMonradCompiler.php::withRollingChallenges()` derives prerequisites by following position sources. `FlexibleMonradProgression.php` resolves those dependencies independently of serialized key order. Historical live repairs are not a reusable data-update script.

**Regression:** `tests/Unit/FlexibleMonradRollingChallengesTest.php` checks relevant versus unrelated blockers and legacy gates; `tests/Feature/Draw/FlexibleMonradChallengeTest.php` covers scheduling rolling challenges without lower unplayed positions.

**History:** `01a19636-d1a7-7fa3-8881-a85d0c591379` (Check girls playoff positions); `01a17c41-558c-7d42-af02-378f44192c05` (earlier challenge/scoring work).

## DK-06 — Byes, withdrawals and pending players look alike

**Question:** Can a full bracket show bye branches without inventing results or advancing unknown players?

**Rule:** Display-only bye branches must not create canonical fixtures or scores. An unresolved feeder is not a vacancy; a withdrawal must not erase played evidence. Retrying or JSON key reordering must produce the same resolved state.

**Round-robin playoff preparation:** An absent finishing position in a saved group is a bye; an existing position awaiting results remains an unresolved group-source tuple. `RoundRobinPlayoffByePreparation` collapses vacant paths only in the newly generated placeholder graph, carrying the surviving source into the next real match and dropping impossible loser matches. Preserve explicit winner/loser target slots when a collapsed branch meets a direct qualifier. Two groups of three can retain a four-place Plate configured for positions 3 and 4: preparation creates only the final between the two third-place sources. Settings may replace eligible unbooked placeholders transactionally; existing player, score, booking and publication protections still apply. `AutomaticPlayoffPreparationTest` covers settings-save replacement, retries, uneven groups, sparse brackets and in-place qualification.

**Feed-in presentation:** For the fixed 16/32-slot feed-in templates, restore collapsed bye paths as unnumbered display cards and connect their surviving source to the next round. Keep the original feeder reference for labels; a pending loser remains pending until the feeder result is known. Only project a template when its source signatures agree with the stored graph, leaving incompatible historical graphs intact. Presentation does not renumber matches, add schedule rows or regenerate draws.

**Presentation sources and evidence:** `public/js/tennis-bracket-layout.js::withFeedInByes()` and `app/Services/Draw/FlexibleMonradFeedInDisplay.php` project the same cards for browser/print and PDF. On 4 November 2026 the focused PDF/display/repair-library unit bundle passed 10 tests, 288 assertions; the layout/print/challenge/frontend bundle passed 18 tests, including PHP/JS projection parity for 16/32-slot full, bye-containing and sparse fields. A fictional 15-player local browser preview showed the missing opening feed-in bye connected to the next round. Production and narrow-phone rendering were not verified.

**Solution:** `app/Services/Draw/FlexibleMonradCompiler.php`, `FlexibleMonradProgression.php` and the format-specific presentation layer keep topology, resolved state and display separate.

**Regression:** `tests/Unit/FlexibleMonradCompilerTest.php`; new `tests/Unit/DrawKnowledgeRegressionTest.php::test_json_reordered_graph_keeps_a_pending_qualifier_distinct_from_a_withdrawal_walkover()`.

**History:** `01a181b4-2e14-7d80-8132-399df9534928` (Fix draft draw fixture error).

## DK-07 — Optional challenges accidentally repeat a played pairing

**Question:** Can optional placement challenges avoid rematches?

**Rule:** A previously played pairing suppresses a duplicate optional challenge regardless of side order. In Flexible Monrad, carry its original score and apply its winner to the higher challenge position; this user decision supersedes retaining current positions for that format. Feed-in base repeats also carry the earlier winner through progression. A walkover or retirement is not completed played evidence for this rule. Rolling stages follow current ranks after upsets and may skip an unchanged repeat. See [absence and carried results](monrad-absence-and-carried-results.md); ordinary and Interpro playoff policies remain separate.

**Solution:** `app/Services/Draw/FlexibleMonradProgression.php` checks played-pair evidence and challenge state; compiler options define supported stages.

**Regression:** `tests/Unit/FlexibleMonradChallengesTest.php`, `tests/Unit/FlexibleMonradRollingChallengesTest.php`; new `DrawKnowledgeRegressionTest::test_a_prior_walkover_does_not_suppress_a_challenge_as_a_played_rematch()`.

**History:** `01a17c41-558c-7d42-af02-378f44192c05`.

## DK-08 — Generate a second draw without carrying over the first

**Question theme:** Repeated setup/generation must preserve each draw's participants and topology.

**Rule:** Reusing a compiler across different formats, field sizes and sparse participant IDs must produce the same second graph as a fresh compiler. Byes and optional challenges from the first draw cannot leak into the next.

**Solution:** `app/Services/Draw/FlexibleMonradCompiler.php::compile()` resets compilation state.

**Regression:** New `DrawKnowledgeRegressionTest::test_reusing_a_compiler_for_another_field_does_not_leak_entrants_or_placement_matches()` combines existing generation/bye rules. This is a new defensive example, not a claim that a historical chat diagnosed a compiler leak.

**History context:** Fix draft draw fixture error and earlier draw generation discussions.

## DK-09 — All players need playoffs, including uneven large fields

**Question:** Why is the playoff preset limited to a small field?

**Rule:** The all-players preset must give every assigned RR player exactly one opening playoff slot, including larger and uneven fields. Do not multiply a position by group count when that position is absent from a smaller group.

**Solution:** Current preset/setup code and dynamic playoff generation in `RoundRobinController.php` use saved group membership and applicable qualifying positions.

**Odd single-group position pairs:** The separate opt-in in draw Settings gives an odd field a three-player final band: last place plays next-to-last, then that winner plays the third-from-last. Enable it after the ordinary pair fixtures are prepared and before that last pair is qualified or played. `OddPlayerPlayoffService` reviews the owning event and current snapshot, retains the existing final and every booking, and adds only one unscheduled feeder. Schedule that preliminary before its final using the normal scheduler. Other formats retain their configured progression; do not replace played structure or infer this option automatically.

**Regression:** `tests/Feature/Draw/AllPlayersPlayoffGenerationTest.php::test_every_assigned_player_gets_one_opening_playoff_slot_for_large_and_uneven_fields()`.

The optional single-group odd tail is covered by `tests/Feature/Draw/OddPlayerPlayoffTest.php`, including in-place progression, preserved bookings, completed final positions and protected configuration. See [the option's scope and setup procedure](odd-player-playoffs.md).

**History:** `01a18dc4-d7a0-7903-b6c0-1cb18abeb6b4` (Option to add walkover for match; earlier turns contain the all-player request); Audit draw settings.

## DK-10 — Round robin can progress to another round robin

**Question:** Can nine players play three groups, then regroup firsts, seconds and thirds?

**Rule:** Three groups of three progress into three position-based groups: places 1–3, 4–6 and 7–9. With no withdrawals this yields 18 matches and four matches per player. Stage one freezes after progression; stage two respects phase barriers, rest, stale review and unresolved ties.

**Solution:** `app/Services/Draw/TwoStageRoundRobinService.php` manages this separate workflow.

**Top-two / bottom-two alternative:** For two opening groups of four, the
separate eight-player option sends both groups' top two to a championship round
robin for positions 1–4, and both groups' bottom two to a consolation round robin
for positions 5–8. Players advancing together carry their mutual opening result
through read-only source references; twenty actual matches, five per player.
This differs from the fresh-score equal-position default and the hybrid knockout
alternative. See [the format guide](top-two-second-round-robin.md) for source
tuples, qualification, scheduling and preservation requirements.

**Advance scheduling:** Prepare second-stage fixtures with source-group/finishing-position placeholders before results. New two-stage generation prepares these automatically; existing draws use the authorized preparation action. Preparation fixes source-group membership to protect qualification slots, but is separate from confirmed progression: first-stage scoring remains open and unresolved second-stage matches cannot be scored. Confirm complete, untied, current first-stage standings to fill the same fixtures with actual qualifiers, retaining their saved times and courts. Navigation remains read-only, and saving a schedule does not publish it. Preserve the complete first-stage scheduling barrier and conservative possible-player rest/conflict checks. Generic playoff resolution must not fill these qualifiers before confirmed two-stage progression.

**Selected hybrid alternative:** Before later-stage structures exist, Setup may select exactly two source groups for crossed top-four playoffs plus one carried lower round robin. `PendingHybridRoundRobinService` prepares the six-cross-pair/four-playoff programme for a fictional four/five-player field without replacing any existing fixture or booking. The normal authorized review confirms eligible, complete, untied first-stage standings and an unchanged snapshot including membership, settings, fixtures, results and all booking stores. Progression fills those same sources and attaches read-only carried-result references, then freezes phase one. Prepared playoff matches remain unscoreable until confirmation and both participants are known. Ordinary first-stage corrections remain possible only while the exact pending topology is unqualified and unplayed. Generic playoff editors cannot strip hybrid metadata or rebuild this programme. This new-draw path is separate from the historical conversion described in [hybrid-round-robin.md](hybrid-round-robin.md); it never converts a live draw automatically. `PendingHybridProgressionTest` covers both prompt surfaces, warnings, scope, snapshots, stable records and confirmed suppression.

**Regression:** `tests/Feature/Draw/TwoStageRoundRobinTest.php` covers the nine-player journey, idempotency, authorization, scoring, final positions, public/print data and scheduling.

**History:** `01a18c09-b52c-7273-b871-f73d58417932` (Add two-round-robin group option).

## DK-11 — Separate group winners within one category

**Question:** Can groups have their own winners without creating separate events?

**Rule:** Separate group competitions remain within the same category. Confirm a group winner only when its required matches are complete and its leading tie is resolved. Before results exist, a compatible competition choice preserves unplayed groups, fixtures and schedules. Recorded tournament results freeze format/group-rule changes; reject the change while preserving scores and bookings.

**Solution:** `app/Services/Draw/RoundRobinGroupResultService.php` annotates completion and winner state using canonical standings.

**Regression:** `tests/Unit/RoundRobinGroupResultTest.php`, `tests/Feature/Draw/RoundRobinGroupCompetitionTest.php`.

**History:** `01a18b59-ec8f-7633-9dea-a383ce06fa28` (Clarify same-category draw setup). This is different from multiple independently named draws in a category.

## DK-12 — A walkover should advance players without fake game scores

**Question:** Can an organizer record a walkover?

**Rule:** A walkover identifies an actual participant as winner, advances required winner/loser paths once and does not invent set scores. RR counts the win; cross-event fixtures and unauthorized users remain rejected. Protected downstream results block unsafe corrections.

**Solution:** Existing match outcome and canonical fixture progression services retain the result kind rather than fabricating games.

Flexible Monrad distinguishes match-only absence from explicit event-administrator
rest-of-event absence, preserving completed history and financial state. See
[absence and carried results](monrad-absence-and-carried-results.md).

**Regression:** `tests/Feature/Draw/MatchWalkoverTest.php`.

**History:** Option to add walkover for match (`01a18dc4-d7a0-7903-b6c0-1cb18abeb6b4`).

## DK-13 — Working changes must not silently replace public times

**Question:** Can the main draw hub show partial publication and publish later edits clearly?

**Rule:** Working schedules and public snapshots are distinct. Preserve existing public times until explicit publication/unpublication. Reject stale revisions and foreign draw IDs before mutation. A draw being public does not mean every time is published or current.

**Solution:** `app/Services/Scheduling/SchedulePublicationService.php` and hub projections represent partial, changed and preview-only states.

The draw workspace's **Schedule by day** panel uses the same scoped status and revision-checked actions as the team hub. Show configured days even when they are empty. Calendar day counts and actions follow the selected draw and venue. A previous snapshot can still be hidden after its working booking moves or its draw becomes private. The calendar shows whether players can currently see that snapshot.

Single public draw pages scope schedule reads to the draw before loading assignments. Keep all assignments within that draw for first-match-only ordering. Public live checks compare scores and published times, then request the draw fragment on change. Jitter and failure backoff spread the checks across open tabs. A slower reconciliation uses the same public rendering path for roster and other display details, so the revision never depends on hidden team roster data. See repair guide RK-030.

My Tennis upcoming individual fixtures open the same format-aware public draw as the tournament listing through `public.roundrobin.show`. That route checks draw visibility and redirects Flexible Monrad draws to their dedicated view. Team fixtures use their draw's fixture page. See `PlayerUpcomingMatchInsights` and `tests/Feature/PlayerUpcomingMatchInsightsTest.php`.

Team selections whose draws all have supported age groups open the age-group programme directly on the main scheduling page. Venues, age selection, per-age court assignments, days and timing belong to that primary workflow; organisers must not switch views to find essential setup. An unscoped event entry asks the organiser to select one age first, configure its venues/courts and source roster-number bands, then save that setup across all its rounds and disciplines. Bulk age selection remains available for the later combined scheduling preview; entering the page generates no times and saves nothing. Explicit draw selections retain their scope. Individual events, fixed-day entries and unsupported team formats retain the one-day match selector; selected-match planning remains an optional team tool on the same page. Dragging rounds changes the proposed day/order and invalidates old suggestions; **Generate suggested schedule** explicitly requests times and courts. Saving and publication remain separate. Fixed-day programme links open the unscoped workspace. See `tests/Frontend/schedule-day-box-view.test.cjs` and `schedule-programme-drag.test.cjs`; browser appearance is separate from these tests.

Player Plus publication notices use a five-minute quiet period after the latest meaningful public change. Compare normalized public content, not the publication timestamps rewritten on identical republishing. See [publication notifications](../player-plus-publication-notifications.md) and `tests/Feature/Draw/PlusPublicationNotificationTest.php` for audience, backlog and delivery safeguards; delivery remains disabled by default.

**Regression:** `tests/Feature/Draw/DrawHubTest.php`, `SchedulePublicationTest.php`, `TrialPublicDrawSharingTest.php`.

**History:** `01a1898e-7195-7fd2-afc8-59ce13583717` (Audit main draw workflow); `01a17cf5-865d-76d1-b315-88d70f9caa25` (Match draw publishing to team events).

## DK-14 — Format changes need a clear setup path

**Question:** Can required setup become more prominent after a format change?

**Rule:** Resume required format-specific setup without silently rebuilding saved fixtures or resetting settings. Keep the main hub as the return point; preserve separate setup, scheduling and publication steps. An unpublished, unlocked Flexible Monrad draw may reopen scheduled starting positions only after explicit confirmation bound to the current schedule footprint and revision. Clear that draw's bookings and generated fixtures transactionally, audit the booking snapshots, preserve other draws and reject recorded results. Regeneration and rescheduling remain explicit steps; see `FlexibleMonradService::reopen()` and `docs/draw-workflow.md`.

**Solution:** `DrawWorkflow` derives the individual journey from saved state: Setup → Players → Matches → Schedule → Review & publish → Results. Saved player placements and generated matches complete independently; stale group fixtures and missing flexible graph records remain incomplete. The header, AJAX setup guide and single-draw scheduling/edit pages share this journey. Scheduler returns retain the draw and date; team operations retain their existing workflow. Refresh progress by the authorized, event-scoped, read-only `workflow_only` guide response after confirmed saves; never generate or publish while navigating. Format changes identify locking, draw publication, time publication and event-wide result restrictions separately. Reopening Flexible Monrad starting positions requires a current saved-time deletion confirmation and explains result blockers before action. See `docs/draw-workflow.md` for preserved capabilities and acceptance coverage.

The workspace presents these milestones through five destinations: Setup, Players, Matches & results, Schedule and Publish. Keep the detailed guide separate from the compact workspace menu; the current destination and next incomplete milestone are different facts. Preserve old tab hashes, event/draw/day scope and explicit publication actions when reorganising controls. The contextual shell must retain general links under App menu and restrict Attention alerts to their existing audience. See `workspace-journey.blade.php`, `draw-workspace-navigation.js`, and `DrawWorkspaceShellTest` alongside the navigation/browser regressions below.

For a phone drawer whose first event link is obscured by the fixed header, measure the navbar bottom when opening/resizing and use a draw-only selector that outranks the shared navbar menu rule. Bound nested submenu width to the drawer. Verify actual first-link geometry and App menu expansion in `tests/Browser/draw-workspace.cjs`; visibility of the menu container alone does not establish usable links.

An explicitly saved independent draw may select part of a category. Use its canonical roster or a current event/category/revision-bound `groups_saved` selection; do not infer intent merely from sibling draws or an old partial draft. Keep eligibility, exact group coverage and unique-player checks. Older unchanged assignments need an explicit confirmation path, not a cosmetic Saved label with a skipped save request.

**Selected-roster regression:** `tests/Feature/Draw/IndividualDrawSelectionTest.php` covers current saved selections, incomplete/stale selections, sibling player exclusion and unchanged setup state.

**Completion and readiness:** Keep draw visibility, saved generated-match times,
current published snapshots and final results separate. Canonical outcomes include
valid RR draws; stale winner metadata or one set in a longer match cannot complete
Results. Configured playoffs and confirmed later stages must finish before a staged
competition completes. See `docs/draw-workflow.md` and
`tests/Feature/Draw/DrawPhaseOneReadinessTest.php`.

**Local setup repair verification (15 November 2026):** The affected SQLite bundle passed 117 tests / 954 assertions; one independently verified preexisting print-note assertion mismatch was excluded. Independent frontend checks passed 13 tests. Browser retests covered one overall-winner setup and two disjoint independent RR selections, saved progress, initial/refreshed player exclusion, phase descriptions and group limits. No matches were generated during the browser retest. These checks do not establish later-phase progression or production acceptance.

**Regression:** `DrawWorkspaceTest`, `DrawSetupGuideTest`, `DrawSetupTest`, `FlexibleMonradTest`, `OrganiserSetupJourneyTest`, `CanonicalDrawWorkspaceTest`, `tests/Frontend/draw-workflow.test.cjs`, and `tests/Browser/draw-workspace.cjs`. The local implementation/compatibility bundle passed 148 tests / 2,175 assertions on isolated SQLite. The focused navigation/publication scripts passed 29 tests, and the independent rendered-browser harness passed 17 checks, including AJAX guide mounting and widths from 320 to 1440 pixels. These checks and guidance do not authorize live changes or establish production acceptance.

**History:** `01a18c08-6fee-7a60-bb27-b9fa567b04fd` (Preserve setup after draw changes); `01a1823a-d4cb-7821-b456-fc1fa1c05f1b` (Test match scheduling workflow).

## DK-15 — Rebuilding unplayed groups leaves ghost court bookings

**Question theme:** Saved groups differ from generated fixtures, and obsolete reservations block replanning.

**Rule:** Use the scoped rebuild service for permitted unplayed rebuilds; remove obsolete bookings transactionally, preserve other draws, reject stale revisions and protect published/played evidence. A historical targeted repair must not become a blanket delete command.

**Solution:** `app/Services/Draw/RoundRobinRebuildService.php`; schedule audit reports orphan reservations without modifying them.

**Regression:** `tests/Feature/Draw/RoundRobinRebuildSafetyTest.php`, `ScheduleAuditTest.php`.

**History:** Earlier turns of Option to add walkover for match; scheduled playoff investigations in Check Arrensburg playoff progression.

## DK-16 — Repeated match numbers do not prove duplicate fixtures

**Question:** Why do two draws show the same match numbers and qualifier labels?

**Rule:** Match numbers and source labels may restart per draw. Diagnose duplication by fixture identity, draw, participants and court/time, rather than by label alone. Use the exact working/public/print view in question.

**Solution:** Venue projections retain draw context; public ordering and schedule audit check distinct fixtures/resources.

**Regression:** `tests/Feature/Draw/PublicDrawOrderingTest.php`, `ScheduleAuditTest.php`. These cover ordering and resource integrity; they are not a claim that every repeated-label presentation has a dedicated regression.

**History:** Check orange ball match duplicates. That investigation found distinct fixtures, so no generic deduplication rewrite is justified.

## DK-17 — Saved valid timed scores can have stale completion metadata

**Question:** Why are valid scored matches still marked in progress?

**Rule:** Explicitly submitting an identical final timed RR score can normalize proven stale completion metadata without altering score rows, playoff participants or times. This is narrowly validated, locked and idempotent; it must not become an automatic bulk finalizer.

**Solution:** `app/Services/Draw/TimedRoundRobinCompletionService.php::finalizeIdentical()`.

**Regression:** `tests/Feature/Draw/TimedDrawScoringTest.php::test_identical_explicit_timed_final_submission_repairs_only_stale_metadata_after_playoffs_exist()`.

**History:** `01a19346-e38a-7b83-a2bc-64e965b7c334` (Find why today’s matches are missing). The referenced test and API controller already had unrelated local edits when this review began; this task does not claim ownership or deployment of them. Rating-model policy is outside this draw library.

## DK-18 — An empty private draft opens a broken fixture page

**Rule and solution:** `app/Http/Controllers/Backend/FlexibleMonradController.php::publicShow()` returns an authorized draft owner to the workspace when no graph exists, without generating fixtures or publishing anything. Guests and unrelated admins do not gain draft access.

**Regression:** `tests/Feature/Draw/CanonicalDrawWorkspaceTest.php::test_saved_draft_without_fixtures_returns_its_admin_to_the_workspace()` and its empty-record companion check privacy, no-store and unchanged state. Display-only bye branches are separately tested in `tests/Unit/tennis-bracket-layout.test.cjs`.

**History:** Fix draft draw fixture error (`01a181b4-2e14-7d80-8132-399df9534928`). Earlier tests expecting a universal 404 for authorized empty-draft access may be obsolete; inspect the intended audience before changing that expectation.

## DK-19 — Moving a match must not rearrange the whole preview

**Rule and solution:** A manual move changes the selected match, leaves its previous slot vacant and preserves other suggestions and unallocated matches. `app/Services/Scheduling/EventVenueScheduleService.php` enforces court, rest, feeder and optional daily-player limits on manual as well as automatic planning. Conflict responses must not disclose private foreign match identifiers.

**Regression:** `tests/Feature/Draw/ScheduleDayBatchTest.php`, `ScheduleMoveConflictTest.php`, `ScheduleDailyLimitTest.php`.

**History:** Review draw names (`01a17cfa-5e00-7d73-87e3-c6a78e15f15f`; latest ten turns reviewed), Audit U/19 interpro draw feed (`01a17d50-faa1-7a50-867a-86aad32ed99d`). Historical duration/rest defaults are configurable, not universal constants.

## DK-20 — A delayed challenge stalls independent matches

**Rule and solution:** Feed-in scheduling uses dependency depth, not local round numbers or template labels. Independent sibling branches may overlap when players and courts are free. A fixed unresolved challenge cannot introduce an unrelated delay; other draws' court reservations remain protected.

**Regression:** `tests/Feature/Draw/FeedInSchedulingRegressionTest.php`, `ScheduleDailyLimitTest.php`. Compiler tests verify complete placements for fields with byes; a full 16-player feed-in has 36 base matches, and a full 32-player feed-in has 92, excluding optional challenges.

**Sources:** `app/Services/Scheduling/EventVenueScheduleService.php::wave()`, `app/Services/Draw/FlexibleMonradCompiler.php`.

**16/32-slot feed-in topology:** New generation follows the fixed template for either size, independent of age group: pair adjacent opening-round losers, then feed second-round losers in reverse main-draw order. In size 32, pair adjacent survivors before feeding quarterfinal losers in main-draw order. Preserve empty branch positions through each crossing; a bye advances the other source without creating a fixture or a loser. Packing only actual losses prematurely can put both direct advances in one branch. Existing saved graphs retain their structure until explicitly reopened and regenerated through the guarded service; never rebuild published or scored draws to adopt this rule. `tests/Unit/FlexibleMonradThirtyTwoTemplateTest.php` verifies a sparse 22-player field (55 matches), separated direct advances, and complete unique positions for fields of 2–32 players. `tests/Unit/FlexibleMonradSixteenTemplateTest.php` verifies sparse 16-slot branch placement, all field counts of 2–16, and semifinal-loser third-place paths.

**History:** Audit U/19 interpro draw feed; Set up U19 event test (`01a17c41-558c-7d42-af02-378f44192c05`). Compare formats by participants and feeder relationships, not spreadsheet match numbers.

## DK-21 — Multiple independent draws in one category

**Rule and solution:** Category draw creation can create multiple independent empty draws. It must not populate players, merge winners or publish those draws. Validate the category belongs to the authorized event. This differs from DK-11's separate winners for groups within one draw.

Independent round-robin draws in the same category require disjoint player identities across saved phase-one groups and canonical draw rosters. Check both registration IDs and their linked player IDs, including aliases, under the common selection locks. Apply the same rule to initial available-player data, refreshes, group saves and canonical roster attachment; a UI filter alone is insufficient. Saving a subset completes that draw's Players step when its current selection is valid; it does not claim every category entrant or mirror groups into the separate canonical roster.

**Sources:** `app/Http/Controllers/Backend/EventAdminController.php`, `resources/views/backend/headOffice/individual-event-show.blade.php`.

**Regression:** `tests/Feature/HeadOffice/HeadOfficeDrawAuthorizationTest.php` covers two-draw creation, names, counts and foreign category rejection.

`tests/Feature/Draw/IndividualDrawSelectionTest.php` additionally covers disjoint saved rosters, alias player identities, canonical roster attachment and atomic rejection of overlap. `GroupAssignmentService` owns the shared assignment exclusion used by the RR roster projections and canonical attachment guard.

**History:** Add multiple draws per category (`01a18965-eaa1-7241-8c14-70dc51bf8908`).

## DK-22 — Choosing a format must not silently destroy setup

**Rule and solution:** Initial format choice is read-only until saved; RR asks for groups before placing players and suggests matching playoffs. Resets need explicit confirmation and preserve other draws and roster data; played results and published schedules remain protected.

Both setup and group-edit endpoints reject fewer than two first-stage groups for round robin → round robin; the hybrid top-four/lower-group format requires exactly two. Ordinary one-group round robin remains supported. Setup hints and the selected Players competition label must describe the actual equal-position or hybrid phase structure, without borrowing the custom-Monrad seeded-entry hint.

**Setup regression:** `tests/Feature/Draw/IndividualDrawSelectionTest.php` exercises staged group-count guards and the corrected phase labels alongside the existing `DrawSetupTest` coverage.

**Sources:** Current draw setup controller/service flow; `tests/Feature/Draw/DrawSetupTest.php` first four tests specify read-only selection, groups-first setup, suggestions and safe confirmed resets.

**History:** Fix format setup workflow (`01a18c74-9112-7dd2-9b6a-f6d07c986272`). Its remaining mobile badge/wrapping problems and unreproduced PWA freeze are not verified solutions.

## DK-23 — Editing timeline targets should retain bookings

**Rule and solution:** `public/js/schedule-timeline.js` validates time windows, merges duplicate target timestamps, preserves original bookings, supports cancellation and rejects stale editing contexts.

**Regression:** `tests/Frontend/schedule-timeline.test.cjs` covers these five cases.

**History:** Add timeline editing option (`01a182cf-0cf2-7400-a4dc-fa47393dad03`).

## DK-24 — Printed placeholders and scores must reflect actual state

**Rule and solution:** Unplayed result fields remain blank for handwriting. Resolved participant names override feeder placeholders; unresolved sources retain their real winner/loser match references. Reject foreign-draw label mappings and collapse bye sources safely.

**Sources:** `app/Services/Draw/FlexibleMonradPdfLayout.php`, `app/Services/Scoring/FixtureParticipantLabels.php`.

**Regression:** `tests/Unit/FlexibleMonradPrintResultsTest.php`, `FixtureParticipantLabelsTest.php`.

**History:** Compare U19 interprovincial draws (`01a1892e-a6dd-7272-9e7c-a96833101fa8`). Emailing an order of play remains a separate explicitly confirmed managed-mail workflow; a print preview does not authorize a send.

## DK-25 — Venue scoring should open the fixture queue

**Rule and solution:** The venue scoring workspace presents the fixture queue instead of a round-robin matrix while retaining venue and draw restrictions.

Team and Interprovincial Trials event pages list venues with scheduled matches across the event for authorized scorers above the published draws. Each link opens the working fixture queue for that venue. Venue assignments still restrict the list and queue. The public draw list shows published start times without a separate venue directory.

**Sources:** `app/Http/Controllers/Frontend/VenueScoringController.php` and scoring workspace Blade.

**Regression:** `tests/Feature/TeamDraw/TeamRoundRobinMatrixTest.php::test_workspace_always_shows_fixture_queue_without_round_robin_matrix()` and venue-restricted scorer coverage.

**History:** Untitled matrix-removal chat (`01a167ec-1348-76f1-9e6b-5a7ae3afa533`). Tests were deliberately skipped for that historical push; this is not fresh test evidence.

## DK-26 — Prepare team draws while registration remains open

**Rule and solution:** Creating team draws does not close registration; the organiser switch and closing date remain authoritative. New roster claims reconcile upcoming source-aware fixtures through `TeamDrawAdaptationService`. During open registration for non-Trials team events, authorised playing-order saves run automatically through `RosterOrderProtectionService`, including the ordinary team roster controls. They retain the same rollback checks for results, started participants, bookings, publication and unrelated teams. Closed registration keeps the existing preview/confirmation workflow. For ordinary non-Trials rosters without managed-selection or substitution-history restrictions, authorised add, fill, remove, replacement and reserve controls remain available after generation while registration is open. Structural roster saves adapt upcoming source-aware fixtures atomically through the dedicated roster protection entry point; unlike an order-only change, this may add or remove eligible upcoming rubbers or return conflicting bookings to planning. Started/scored fixtures, their participants, results, publication evidence and unrelated teams remain protected. Imported source identities already used by protected matches cannot be deleted or remapped; use the reviewed substitution workflow instead. Paid replacement retains canonical withdrawal/refund policy, original payer ownership and stale-request protection.

Replacing an unpaid main player with an eligible reserve from the same ordinary team promotes the existing reserve identity into the vacated rank. Removal and promotion share one transaction before fixture adaptation, so a rejected promotion leaves the previous lineup in place. Managed selection retains its invitation workflow. The focused cases in `TeamRosterPlaceTest` and `AutomaticUpcomingFixtureUpdatesTest` passed on isolated SQLite, covering the linked reserve identity, rejection and retry, and the upcoming fixture assignment.

Moving a reserve from another team uses the existing add or replacement action and requires authority over both rosters in the same event. The destination must be an unpaid numbered place in an ordinary roster. Verify the source reserve status and the destination category before making either change. The move records the source team and rank and uses one transaction for both rosters. Source match assignments and source checkout or selection history block this flow. For the outgoing player, use the normal roster removal checks to close only an unpaid checkout that can safely be reset. A blocked checkout rolls back both roster changes. Upcoming destination fixtures still use the protected roster update. Focused cases in `TeamRosterPlaceTest` and `AutomaticUpcomingFixtureUpdatesTest` passed on isolated SQLite, including rollback after a destination conflict, denial for an unauthorized source team, and snapshot-only fixture protection.

Name corrections refresh the display name in eligible upcoming participant snapshots under the event lock, retaining source identity and profile-link attestations. Imported names remain canonical until a roster claim resolves the fixture to a profile. The latest corrected snapshot then stays frozen when play starts or results exist; stale scoring revisions are rejected. Locked draws, placement drafts and fixtures without verifiable source teams are not silently repaired. New ties and structural changes retain their separate scheduling/review/publication requirements.

**Sources:** `app/Services/TeamParticipantHistoryService.php`, `TeamDrawAdaptationService.php`, `TeamRosterService.php`, `TeamSelection/RosterOrderProtectionService.php`, `TeamSelection/ImportedTeamRosterService.php`, and `app/Models/Player.php`.

**Regression:** The roster, automatic-update, draw-adaptation and admin-withdrawal bundle (`RegionalRosterTest`, `AutomaticUpcomingFixtureUpdatesTest`, `TeamDrawAdaptationTest`, `AdminTeamWithdrawalTest`) passed locally on 4 November 2026: 83 tests, 758 assertions on each of isolated SQLite and MySQL. Coverage includes restored controls, derived growth/removal, same-draw unrelated bookings, started/scored immutable history, imported source mapping, closed registration, payment/refund boundaries and retry handling. This does not establish deployment or live event configuration.

## DK-27 — Choose opening regional encounters and player counts during team draw creation

The event Draws page creates team ties and their fixtures immediately through the canonical selection service, then refreshes the current event Draws page to show the saved draws, retaining its grouping and query parameters. Do not automatically open the setup chooser; setup remains available from each saved draw. `tests/Frontend/team-draw-automatic-name.test.cjs` covers single/bulk success and failure handling. Creation remains unpublished and unscheduled, and retries must not duplicate fixtures. Explicit draft-only guided callers remain supported; existing drafts are not regenerated by this change. Individual-draw creation retains its existing setup flow.

**Rule and solution:** In category-selected team draws, preview the ties in Match setup, then choose an opening round by its actual regional encounters. Rotate complete rounds, preserving all pairings, byes and home/away assignments. Save the chosen opening round and source-team order so immediate generation and any explicit draft-only guided generation match the preview. Bulk draws retain independent opening choices by default. The optional apply-to-all checkbox copies subsequent opening-pairing and tie-order changes (dragging or move buttons) across the selected creation batch by region identity, including byes. Destination draws retain their own team-pair keys and source-round numbers; incompatible or ambiguous regional pairings are skipped with feedback. Existing saved draws are unchanged.

Open a round to move its ties earlier or later for scheduling. Save each edited original round as an exact permutation of its server-resolved team-pair keys; duplicates, missing ties, foreign pairs and pairs from another round are rejected atomically. Opening-round rotation retains these choices, and generation assigns the chosen `tie_nr` to ties and rubbers. Scheduling uses the preference only as its final fallback after availability, rest, existing priorities and rubber sequence. Reassign the opted-in cohort's existing fallback-key slots rather than combining tie numbers into `play_order` or comparing ties conditionally across draws; this preserves stable ordering with competing draws and fixture IDs of different lengths. Pair-key lookup retains original preferences when roster adaptation appends new rounds. Existing played or fixed schedules are not changed by creation controls.

An optional players-per-team count uses the first 1–12 roster positions per source team, without changing team roster settings. Singles create that many rubbers; doubles create half as many and reverse singles require an even count. Mixed doubles use the count separately for boys and girls (six means six boys plus six girls), retaining the existing alternating source positions. Explicit counts use roster positions instead of the event default format; combining a count with an explicitly selected tie format is rejected. Later roster refreshes retain the explicit rubber count. Blank counts preserve automatic behaviour.

**Sources:** `app/Services/TeamDrawSelectionService.php`, `TeamDrawGenerationService.php`, `TeamDrawReadinessService.php`, `TeamDrawAdaptationService.php`, `app/Services/Scheduling/UnifiedTeamScheduleService.php`, `EventVenueScheduleService.php`, `public/js/team-draw-mode.js`, and the head-office team-event view.

**Regression:** The focused selection/readiness/adaptation/scheduling/generation/ordering bundle passed locally on 3 November 2026: 88 tests, 808 assertions, isolated MySQL with transactional rollback. This includes the corrected appended-round fixture, competing-draw scheduling with fixture IDs across a lexical boundary, and `tests/Unit/Services/TeamOpeningRoundScheduleTest.php` (4 tests, 205 assertions) covering even/odd fields, exact permutations, default priority and stable fallback ordering. The three `tests/Frontend/team-draw-*.test.cjs` files passed 35 tests, including repeat preview, independent batch tie choices and count payloads. These checks do not establish browser acceptance, deployment or live event changes.

## DK-28 — Delete an exact reviewed selection of draft draws

The team-event Draws page has separate deletion checkboxes, Select all draws, Clear selection and Delete selected draws. Select all covers the event's loaded draw groups, including collapsed groups. A server preview lists the exact names and fixture counts before permanent deletion; teams, roster players, registrations and payments are retained.

The bulk endpoint authorizes every selected draw, binds the confirmation revision to the actor, event, exact IDs and full removed graph, then rechecks under locks and deletes the whole selection atomically. Reject locked/published draws, published schedules or ties, played/scored fixtures, substitution history, placement dependencies and foreign/shared graph references. Super-user access does not bypass these state checks. A stale graph or a validation/transaction failure leaves the entire selected batch unchanged. Deletion audit records remain available.

Saved schedule preferences are pruned by draw identity and kind-qualified fixture keys. A team fixture and an individual fixture with the same numeric ID are distinct; retain unrelated keys and list-shaped round preferences. An uncertain browser response must not trigger an automatic deletion retry. The older single-draw deletion endpoint has its existing lifecycle policy; sharing cleanup does not make it equivalent to the guarded bulk endpoint.

When the tie or fixture lifecycle check blocks deletion, the preview identifies each affected draw and separates internal scoring publication, started play, and saved score rows. A draw can be hidden publicly while its team ties are enabled for scoring. Protected statuses and recorded outcomes without score rows are reported separately so automatic advancements are not described as played matches.

For a hidden, unlocked team draw with scoring enabled, expand the draw and choose **Disable scoring**. The action returns enabled ties to validated under the event lock, retains the draw and fixtures, and records the transition. Started matches, recorded scores or outcomes, play/score audit history, linked placement programmes and inconsistent fixture relationships block the action. Bulk deletion is a separate preview and confirmation.

**Sources:** `app/Services/Draw/BulkDrawDeletionService.php`, `app/Http/Controllers/Backend/BulkDrawDeletionController.php`, `public/js/bulk-draw-deletion.js`, and the head-office team-event view.

**Regression:** `tests/Feature/Draw/BulkDrawDeletionTest.php` and `DrawLifecycleHardeningTest.php` passed locally on 4 November 2026: 15 tests, 123 assertions on each of isolated SQLite and MySQL. The six `tests/Frontend/bulk-draw-deletion.test.cjs` cases passed, including exact selection, cancellation, malformed responses, duplicate requests and no automatic mutation retry. These results do not establish deployment of later changes.

## DK-29 — Bulk team scheduling preserves age venues and discipline completion

**Age setup:** Use the main page stepper: select one age, choose its event venues and permitted physical courts, add source-team playing-order number bands, then review and save. Back/Next retain the editor values; court and band validation run before progressing, with no intermediate server save. Save the shared age setup once across all its generated rounds and disciplines, including boys, girls, reverse singles, doubles and mixed. This replaces that age's round-specific venue exceptions, retains other ages and does not move saved bookings or change published snapshots. Setup saves require a current age revision. Bulk selection is the later combined preview, not the age setup editor.

Bands always refer to each participant's original roster position, not CTR, rubber sequence or doubles pair number. Mixed boy 3 plus girl 3 uses playing-order number 3; reverse singles and doubles can span multiple bands. Retain the event's highest-ranked/manual cross-band policy. Bands select a venue within the age's permitted court pool, rather than fixing a particular player to one court. Missing rank evidence may fall back only within that pool. Manual bands retain their existing advisory policy, while permitted courts remain enforced. Advanced round exceptions must be visible when they differ from the shared age setup.

**Rule:** In the event venue planner, choose **Bulk schedule age groups**, select the ages, review their round cards and preview before saving privately. Each draw retains its assigned venues, courts and roster-position bands. The bulk programme shares daily windows and timing controls; age groups progress independently. Saving does not publish.

The team planner asks for one date or the whole event before age selection. An unfiltered team calendar opens the planner with that date selected. Filtered calendar links and the specific-match batch keep their own scope. A selected-day save remembers that date's match duration, player rest, court gap and gender release rule. Copying timing from an earlier saved date is explicit and leaves court availability, round assignments and permission to replan alone. Changing scope clears replan consent. A fully booked team round can supply its actual date when a saved placement is missing. Split or partially booked rounds need review.

For a one-day team batch, select the fixtures for that date. A saved round setup takes precedence over the shared age setup. If the round setup is missing, use the saved age bands and courts. The scheduler intersects the permitted courts with the selected day courts. In mixed draw order, girls-first court release lets boys start when the first girls' slot frees a court at that venue for the same age, discipline and round, subject to court availability and player rest. Sequential draw order retains its own ordering rule. `RankVenuePreferencesTest::test_friday_batch_keeps_saved_round_bands_and_releases_boys_on_the_first_free_court` covers venue and court limits, early release, and preservation of another day's booking.

By default, within each event, age group and qualification stage, all singles finish before reverse singles, then doubles, then mixed. A single team age programme can opt into applying that order within each playing day, so doubles can follow Friday's reverse singles while later reverse singles remain on Saturday. The choice is saved for that age. A selected-day preview and save scopes bookings to that date, keeps other dates fixed, and cannot use unsaved fixtures on another date to satisfy round prerequisites. Saving times remains separate from publication. Missing phases are skipped. Use stored rubber codes before draw labels; display order and rubber sequence do not enforce this rule. Player rest and court availability remain separate constraints. Partial selections must honour qualifying prerequisites and retained saved successors. See `tests/Feature/Draw/ScheduleProgrammeTest.php` for selected-day saves and the existing Saturday booking regression.

Composite ties may play later-round singles before earlier-round doubles. Same-day discipline completion overrides composite round-card order. A composite cross-day arrangement that requires later-day singles before earlier-day reverse singles is rejected; move the composite rounds onto a compatible day or use discipline-specific draws. Placement competition singles still wait for their source competition, including its mixed rubbers. Unknown ages remain isolated by draw rather than becoming one shared age group.

**Sources:** `app/Services/Scheduling/TeamAgeVenueSetup.php`, `TeamDisciplineOrder.php`, `UnifiedTeamScheduleService.php`, `ScheduleProgramme.php`, `EventVenueScheduleService.php`, `app/Services/TeamScheduleService.php`, `public/js/team-age-venue-setup.js`, and `resources/views/backend/schedule/event-venue-schedule.blade.php`.

**Regression:** `tests/Feature/Draw/TeamAgeVenueSetupTest.php` and `tests/Frontend/team-age-venue-setup.test.cjs` cover shared age setup, venue pools, stale/invalid saves, other-age and publication preservation, unsaved drafts and asynchronous save guards. `tests/Feature/Draw/TeamBulkSchedulingTest.php` covers independent ages and venues, spare courts, phase completion, partial selections, manual moves, failed reset, composite programmes, foreign/incomplete selections and placement dependencies. `tests/Frontend/schedule-programme-bulk.test.cjs` and the programme apply tests cover bulk selection and concurrent draft edits. Test execution and browser evidence must be reported separately from these coverage references; no deployment or live scheduling is authorized by this guide.

## DK-30 — Restoring the Playoffs tab leaves an empty or stalled preview

An individual round-robin workspace can restore the Playoffs tab before its JavaScript attaches. Initialize the visible tab once on startup, preserve lazy loading for other tabs, and refresh when the user returns. A failed preview read should replace the spinner with a Retry button that repeats the GET. Preparation and generation remain separate actions.

The owning script is `resources/js/admin/roundrobin/brackets.js`, which Mix copies to `public/assets/js/admin/roundrobin/brackets.js`. Verify that both copies match. The focused regression is `tests/Frontend/playoff-preview-load.test.cjs`; `tests/Browser/draw-workspace.cjs` exercises restoration, a failed read, and successful retry against a local fixture.

## DK-31 — Top-two championship with a carried lower round robin

Two completed source groups can progress into crossed semifinals, a final and a
third-place match for the top two from each group, while all remaining players
form one lower round robin. Carry only mutual source results and create only
missing pairings. Preserve original fixture and result records; project carried
comparisons read-only so ratings do not receive duplicated evidence. Ordinary
equal-position two-stage progression remains a fresh-score format.

Use the scoped preview/apply command through `HybridRoundRobinService`, rather
than the generic format reset. See [the conversion guide](hybrid-round-robin.md)
for scope, stop conditions and operational steps. New matches are unscheduled.
Current publication is preserved; new scheduling and publication need their own
authority. Historical approval never authorizes a later live conversion.

**Sources:** `app/Services/Draw/HybridRoundRobinService.php`,
`app/Console/Commands/ConvertHybridRoundRobin.php`, canonical and timed standings,
and `DrawFinalPlacementService`.

**Regression:** `tests/Feature/Draw/HybridRoundRobinTest.php`. Test execution,
independent review and live evidence must be reported separately.

New hybrid preparation uses the normal RR generation action and creates all
later source placeholders before qualification. Preflight required fixture
columns before any competition mutation, including through engine fallback;
legacy nontransactional group tables cannot be protected by rollback alone.
`tests/Feature/Draw/HybridGenerationPrerequisiteTest.php` verifies missing-schema
zero-write rejection and the 16 + 6 + 4 programme through the HTTP route. See the
same guide for all-phase placeholder and separate one-stage draw expectations.

## DK-32 — Detailed standings and blank-format one-set results

Show canonical played/won/drawn/lost/remaining counts and points, set and game
totals, percentages to two decimal places, and each player's opponent results.
Retain server ordering and escape all dynamic labels. A saved set is not proof
of a completed match: show incomplete evidence separately and do not promote
legacy blank-format draws globally to one-set competitions. Hybrid carried
results remain source references and count once per destination group.

When an administrator confirms one full set was intended for an otherwise
unconfigured ordinary round robin, use the dedicated event/draw/actor preview
and unchanged-snapshot correction. Validate scores and dependencies, preserve
score rows and bookings, audit the change and avoid score-entry notification
replay. See [detailed standings](detailed-standings.md) for scope and procedure.

The explicit `--preserve-playoffs` path may retain the exact configured unplayed
independent two-player placement finals. Every concrete occupant must match a
completed and resolved corrected source position. Snapshot and audit retain all
playoff rows and bookings unchanged; no reseeding or progression occurs. Other
playoff structures and played or conflicting fixtures remain rejected.

**Sources:** `RoundRobinStandingsDetailService`,
`OneSetRoundRobinCorrectionService`, `CorrectOneSetRoundRobin`, canonical
standings and the shared `resources/js/roundrobin-standings.js` renderer.

**Regression:** `tests/Feature/Draw/DetailedRoundRobinStandingsTest.php` and
the renderer's focused frontend regressions. Browser checks, test execution and
production application remain separately reportable.

## DK-33 — Rapid score entry loses a draft or closes the wrong match

The individual round-robin workspace reuses one score modal. Each opening must
own a fixture and session; a save or delete response may update that fixture's
state but may close the form only when the same session and submitted values
remain current. Duplicate activation of the current fixture must not prefill
over typed values. Serialize mutations, retain drafts on failure, and wait for
the Bootstrap hidden event before opening a queued match. Recovery previews
must retain their originating fixture and reject stale form sessions.
Enable score inputs and mutation controls after the modal's `shown` event,
when Bootstrap has completed focus setup; keep cancellation available. Do not
replace lifecycle events with a fixed delay or disable the modal focus trap.

The deferred-response regression reproduces the original failures and covers
both `resources/js/admin/roundrobin/scores.js` and its served counterpart under
`public/assets/js/admin/roundrobin/`. See
`tests/Frontend/roundrobin-score-session.test.cjs`. This is a client lifecycle
repair; server score validation, frozen source results, qualification and
publication rules still apply. Test scores belong only in an explicitly
authorized rehearsal environment.

**Server stale-save boundary:** Ordinary individual and team score save/clear
requests also carry the exact score revision displayed by the form. Compare the
participants, effective rules and saved outcome under tournament locks before any
mutation; missing and stale tokens must not write audit or progression records.
An open form keeps its original token even if background data refreshes. Retain
drafts on conflict rather than silently upgrading their revision and retrying.
Team participant authorization remains independent. Assignment saves require their
reviewed revision. RR rebuild requests additionally fingerprint fixture identities,
results, settings and private/public bookings. See `DrawScoreRevisionTest` and the existing
score, rebuild and browser regressions; execution evidence remains separate.

MySQL REPEATABLE READ needs current locking result/participant reads, not just
parent-row locks: a lazy relation can retain an old read view across a lock wait.
`ScoreRevisionMySqlConcurrencyTest` covers same-winner stale saves and clears via
HTTP and lazy/nested service callers using actual child-process lock waits in an
explicitly isolated local database. See `docs/draw-workflow.md` and RK-055.

## DK-34 — Four-group Interpro trials with first result stands

The explicit Interpro RR feed-in preset retains fixed A–D qualifying routes,
eliminates fourth-place group finishers and resolves positions 1–12. Repeated
playoff pairings reference their first decisive playoff result without copied sets, a second
played match or a court booking. Stable playoff identities survive scheduling
and reviewed qualification. See [the format and current correction boundary](interpro-round-robin-feed-in.md).

Before qualification is confirmed, Settings can append selected adjacent-position
challenges without resetting existing fixtures or publication. Conditional daily
limits use canonical Interpro paths before qualifiers are known, while retaining
actual RR appearances. See `InterproChallengeSelectionTest` and
`InterproDailyMatchLimitTest`; neither feature publishes new match times.

**Sources:** `InterproRoundRobinFormat`, canonical individual outcomes and the
shared scheduling/publication services. **Regression:**
`tests/Feature/Draw/InterproRoundRobinFormatTest.php`. Existing saved draws are not
automatically converted; local code does not establish deployment.

## Recommendations that remain separate from established rules

The broad workflow audit in the drawn-score chat proposed explicit scoring readiness before publication, combined public-calendar clash checks for selective publication, read-only scheduling previews after explicit playoff preparation, and stronger timing-override preservation. These are investigation candidates, not assertions that all paths already enforce them. Recheck current services and add a failing behavioural example before implementation.

## DK-35 — Injury withdrawal voids a round-robin player's group results

After a recorded retirement, explicitly confirm a group-scoped withdrawal. Preserve original scores and outcomes as void history, exclude the entrant and all their matches from standings and rating evidence, and preserve frozen progression/publication boundaries. See [round-robin withdrawal](round-robin-withdrawal.md), RoundRobinWithdrawalService, RoundRobinWithdrawalTest and VoidedRoundRobinProgressionTest. Local checks do not authorize deployment or live changes.

## DK-36 — Withdraw an unstarted playoff place and insert a lucky loser

Use a separate playoff-only alias and exact source override, preserving all
round-robin results and financial entries. Candidates are active entrants from
any division in the same event; block another active playoff place. Round-robin
meetings do not block replacement or carry into Interpro playoffs; a prior
playoff meeting of the replacement pair still requires review. Click the
player's name for the replacement menu and confirmation modal. See
[playoff lucky losers](playoff-lucky-losers.md), `PlayoffLuckyLoserService` and
`PlayoffLuckyLoserTest`. The pre-first-point alternate workflow is separate.

## DK-37 — Live ranking from one event's finishing positions

Use a distinct event-position ranking definition and canonical final draw rows,
preserving numeric gaps and medical finishing positions. Exclude inactive and
unplaced entrants; unfinished divisions show Results under review. Do not route
this through points-series calculations or gapless event-result saving. Public
source visibility must be rechecked before cached rows and 304 responses, while
private preview remains separately authorised and uncached. See
[finishing-position rankings](finishing-position-rankings.md). Source changes
update the published list automatically; creating or publishing a real list is
a separate authorised operation.

For a public `LockTimeoutException` during projection, retain normal build
coalescing and handle only that timeout: refresh sources/publication, retry the
current fingerprint's cache key and otherwise build an uncached read-only
projection. Recheck publication before returning. Do not reuse an older
fingerprint, warm a public cache from preview or release another builder's lock.
`EventPositionRankingTest` covers held-lock rendering and publication revocation.
