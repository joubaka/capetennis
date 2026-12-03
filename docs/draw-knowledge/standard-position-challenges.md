# Standard playoff position challenges

Ordinary individual `round_robin_playoffs` draws with full active fields and
configured two- or four-player playoff brackets can append **2 v 3** and **4 v 5**
through **Setup → Challenge matches**. This does not convert the draw to Interpro
or Flexible Monrad. Other formats, incomplete fields, supplementary legacy
fixtures and occupied terminal routes require review rather than conversion.

`PositionChallengeService` resolves the two positions from the exact terminal
winner/loser sources and adds stable `PC2` / `PC4` fixtures. Selection is append
only, transactional, event-scoped, revision checked and idempotent. The service
explicitly checks the draw lock, including for Super Users. Existing matches,
scores and publication are retained; only unused terminal outgoing routes and
challenge metadata are added. No schema change is required.

An earlier decisive playoff meeting between the same physical players skips
the challenge and retains their base positions. A round-robin meeting does not
suppress it. Skipping records a validated source reference and audit, never
duplicate scores or played-match evidence. Release the working booking when a
pending challenge becomes skipped; retain its immutable published snapshot but
omit that obsolete booking from the public projection.

For a validated skipped challenge, the bracket endpoint names the player in
the retained upper final position from `DrawFinalPlacementService`, matching
the finishing list. Keep this endpoint identity separate from the unplayed
fixture's null winner and empty scores; blank previews and invalid skip
references must not expose a retained identity. The shared browser adapter
uses `retained_position_registration_id` only to select an existing match player.

New challenges have no booking. Schedule them after both actual feeder paths
and player rest, then review and publish their times separately. Pending bracket
slots follow the stored source order: loser of the upper-position final first,
winner of the next placement final second. Never infer that order by sorting
winner feeders before loser feeders or display pending sources as byes.

Completed challenges update only their two adjacent final positions. Pending
real challenges withhold those positions. A completed terminal base result may
be corrected through ordinary scoring only while every challenge it directly
feeds is pending, unscored, unbooked and has no published schedule assignment,
skip reference or withdrawal review. Exact metadata routes and feeder slots
must agree. Canonical rollback clears only that source's target slot, then
resolution supplies the corrected participant and rechecks earlier playoff
meetings. An unrelated completed challenge remains unchanged. Round-robin and
earlier playoff rounds remain protected, as do sources of started, booked,
completed or already-skipped challenges; these require review. Existing partial
sources can still finish. General settings cannot discard challenge metadata or routes.
Withdrawn players must not be restored from retained base-result history:
affected pending challenges stop for review, with scoring and public bookings
blocked. Reads do not hydrate participants or mutate results.

Owning code: `PositionChallengeService`, `PositionChallengeController`,
`DynamicBracketEngine`, `DrawFinalPlacementService`, `EngineRouter`,
`EventVenueScheduleService` and `SchedulePublicationService`.
Focused regression: `tests/Feature/Draw/PositionChallengeTest.php`.
Source/test evidence does not itself authorize deployment, live selection,
scheduling, publication or score changes.
