# Flexible Monrad absence and previous results

## Competition absence

A walkover or retirement has two distinct scopes: **This match only** and
**Rest of this event**. The unavailable player is the walkover loser or the
retiring player, never the recipient of the walkover. Event scope is a separate
event-administrator operation, not an extension of venue scoring authority.

Event competition absence must not withdraw a paid registration, create a
refund or change a payer. Its assigned-match notices use the canonical mail
pipeline described below. Preserve completed results, including a
historical walkover received by somebody who had earlier conceded another
match. Exclude absent players from future winner and loser routes. When both
future participants are unavailable, do not invent an available winner.

The persisted event marker and its original fixture/actor audit distinguish
this operation from registration withdrawal and round-robin group voiding.
Unsupported participation must be rejected rather than silently left active.
The historical batch preview/apply supports events whose draws all use Flexible
Monrad; mixed-format events require separate format-specific review. A single
absence reconciles only affected Flexible Monrad graphs and does not lock
unrelated ordinary draws.
Changing a scoring dialog back to match-only must not silently restore an
event-absent player.

Withdrawal labels on match participants are match-specific. Completed played
and carried played results retain their normal names, scores and outcome
styles even when a participant later becomes unavailable. Show W/O on the
conceding participant in an actual walkover and on affected future walkover
slots; retain RET for retirement and Bye for structural vacancies. The
roster's withdrawal state and unresolved administrative decision warnings
remain separate from these historical match labels.
An actual walkover's winner shows W/O in the normal score position, without
a duplicate walkover line beneath the match; keep the conceding player's W/O
badge beside their name. Played scores, RET and Bye retain their presentation.

When an absence awards a walkover in a definite assigned matchup, notify both
the unavailable and receiving sides through the canonical match-result mail
pipeline. Retain assigned-pair evidence before removing the absent slot;
unknown feeders, byes, both-unavailable routes and previous-result carries do
not establish a new notification. See [operational notice rules](../event-email-communications.md#walkover-and-retirement-notices).

## Correcting a walkover

Medical reason (user decision, 6 December 2026): a player who never started a
match still concedes W/O, not RET. An authorised scorer can explicitly classify
that W/O as medical. No medical document is required by the current workflow;
a future evidence/upload requirement is a separate proposal. Keep the medical
reason private: public draws, print/PDF and result payloads show the ordinary
W/O, not a diagnosis or medical reason.

For Cavaliers finishing positions, a sourced medical concession retains the
normal numeric position reached through the actual loss routes, including any
challenge loss. It does not freeze the player's earlier or best position and
does not excuse independent ordinary concessions. Medical event absence remains
unavailable for play; it is never restored merely to calculate a rank. Rank-only
reconstruction may use exact persisted assigned-W/O evidence, never speculative
future wins, and must not replace another player's occupied position or create
played/rating evidence. Reclassifying an existing W/O changes only private
reason metadata, revision and audit: preserve winners, scores, scope, bookings,
availability and notifications.

Medical coverage lives in `CavaliersFinalPositionsTest` and
`tests/Browser/medical-walkover.cjs`. The nullable private fields require exactly
`database/migrations/2026_12_06_120000_add_private_walkover_reasons.php`; its
deployment allowlist is covered by `DeploymentConfigTest`. Local migration
testing and allowlisting do not authorise production execution.

For Cavaliers trials, a conceded walkover must not permanently mark a player
**DNF (Did not finish)** when they returned and completed later matches. User
clarification, 5 December 2026: DNF concerns the player's last unfinished match,
not an earlier concession followed by completed play. For mapped Flexible Monrad
matches, a still-active entrant's genuine completed played descendant can clear
the earlier concession's DNF evidence. Use canonical graph routing, not fixture
IDs or scheduled clock times, to establish that continuation. Schedule-readiness
prerequisites are not player-route evidence; winner/loser source identities must
match the saved pair. An ordinary later terminal main/placement concession, event absence or
withdrawal retains DNF, with no numeric
finishing position, after the ranked players. Carried results, byes, received
walkovers and partial or retired outcomes do not establish completed return.
Retirement alone retains its separate existing policy. Unknown provenance and
other formats keep their conservative existing handling. The read-only
`CavaliersFinalPositions` projection covers Flexible
Monrad state and PDF output and shared standard final positions; it never
changes scores, routes, seeding, saved event results or later bookings. Correcting
the walkover also removes its DNF evidence. Regression:
`CavaliersFinalPositionsTest`.

Challenge-only exception (user decision, 5 December 2026): conceding a challenge
match is an ordinary W/O loss, not DNF evidence, even when it is the player's
last match. Preserve the challenge winner/loser routes and normal finishing
position. Identify challenges from their canonical graph or format metadata;
do not exempt ordinary main or placement matches without medical provenance. A separate ordinary main/placement
concession, withdrawal or event absence retains its existing treatment. This
display rule does not restore availability, edit result rows or move bookings.

Real assigned walkovers, including automatic event-absence outcomes whose
working court booking was released, remain reviewable in Completed under the
original venue and date. Recover identities from canonical graph evidence;
structural byes, void routes and carried results are not editable walkovers.

The explicit Clear result action uses `WalkoverResultCorrection`. Restoring
competition availability requires event-absence authority as well as score
deletion authority. Validate current active paid division membership, remove
only the intended competition-absence marker and retained graph absence, and
restore draw membership. A registration withdrawal must use its own authorised
workflow; this correction never changes entries, payments or refunds.

Reconcile winner/loser paths while preserving every other recorded played or
manual outcome, including an earlier source walkover when clearing a later
automatic one. Multi-draw participation requires review. Restore saved working
bookings for reopened automatic matches through the canonical scheduler; court,
rest or dependency conflicts reject the whole correction. Published schedule
snapshots remain unchanged. Capture the current working footprint for each new
automatic outcome so a later correction does not revive an older booking.
Invalidate obsolete result notices without sending new walkover mail. Retain
revision checks, an audit record and transactional rollback on conflicts.

## Previous result stands

User decision, 5 December 2026: a repeated pairing in a Flexible Monrad feed-in
draw uses the earlier decisive played result in that same draw. In position
challenges the earlier winner takes the higher position, as if that challenge
had been played. This supersedes the earlier Flexible Monrad challenge rule
that skipped a repeated meeting while retaining current positions. It does not
change the separate ordinary or Interpro round-robin playoff policies.

On the draw, show **Previous result · First result stands**, the original match reference
and its scores aligned to the destination player order. The destination is a
resolved, read-only carried result; it is not a second played match. Keep the
original fixture and set rows as the sole played/rating evidence. A walkover,
retirement, incomplete result, or another draw's meeting cannot supply a
completed played score. Recompute provenance from current canonical results
rather than trusting a browser-supplied winner or score.

The convenor's Completed cards must also use the canonical projected player
names in destination order before participant IDs are persisted. Resolve names
only from the owning draw's projected players; never fill raw fixture IDs or
copy scores merely to repair labels. Keep carried matches resolved, read-only
and excluded from the next-on-court queue. See
`FlexibleMonradCarriedParticipantLabelsTest` for all-age/gender and isolation
coverage.

Owning boundaries: `MedicalWalkover`, `EventCompetitionAbsenceService`, `FlexibleMonradService`,
`FlexibleMonradProgression`, `ScoringMatchPresentation`,
`FlexibleMonradPdfLayout`, and the shared Flexible Monrad scoring/rendering UI.

Regression evidence: the focused absence cases in `FlexibleMonradTest`
(nine tests, sixty assertions), `FlexibleMonradPreviousResultTest` (feature:
one test, thirty-eight assertions), and the previous-result/challenge unit
bundle (sixteen tests, 333 assertions) passed locally on PHP 8.5 using isolated
SQLite for application tests. Coverage includes scoped authorization and
rollback, retirement scores, repeated application, ambiguous entrants,
reversed score order, source corrections/clearing, no duplicate set rows and
closed absence routes in the scoring queue. `DeploymentConfigTest` passed
with the exact new migration allowlisted. MySQL contention and browser visual
QA remain separate.

Local implementation and tests do not establish deployment or live correction.
Inspect current event results before applying historical absences, especially
where both players have conceded matches. Keep live data correction separate
from deployment and public schedule publication.
