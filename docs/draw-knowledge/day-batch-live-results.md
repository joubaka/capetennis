# Saving future slots while results are entered

The one-day planner can retain a reviewed set of new individual Flexible Monrad
slots while earlier or unrelated results advance. This is limited to new slots:
team draws, other formats, programmes and replanning existing bookings retain
their existing revision checks.

`DayBatchSlotReview` keeps the server-generated assignments for 30 minutes,
bound to the actor, event, options and reviewed structural evidence. The save
retains the exact fixture set, date, time, venue, court, duration and gap. It does
not regenerate an allocation or accept assignments supplied by the client.

Under the canonical scheduling locks, saving rechecks expiry and structural
evidence, reads current results and recomputes possible participants through the
existing graph. It then validates those exact slots against court availability,
feeder release, player rest and daily limits. A selected match that started,
completed or became automatic blocks the whole save. Changed entrants, routes,
withdrawals/absences, rules, court setup or existing bookings require a new
preview. Expired, foreign, altered and replayed reviews fail closed.

Preserve RK-032: do not run the full allocation search under the event lock.
Existing MySQL outer transactions are refused on this path so an earlier
REPEATABLE READ snapshot cannot be mistaken for current calendar evidence.
Private saving and publication remain separate, and bookings outside the
reviewed selection stay unchanged.

Owning sources: `app/Services/Scheduling/DayBatchSlotReview.php` and
`EventVenueScheduleService.php`. Regression coverage starts with
`tests/Feature/Draw/DayBatchLiveResultsTest.php` and the real lock-wait cases in
`tests/Feature/Draw/DayBatchSlotReviewMySqlTest.php`. Database contention evidence
must be reported separately from in-memory tests. Historical test results do
not authorize another production save or deployment.
