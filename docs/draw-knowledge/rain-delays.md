# Venue rain delays

Rain delay is an explicit preview/apply operation on existing working bookings.
Open it beside a draw in the individual or team hub, or from the saved calendar. Choose a draw,
venue, date, earliest affected start, delay and end of play. The optional
all-draws choice expands only the selected venue and day.

The preview shifts unplayed bookings by the exact duration, retaining their
courts. It checks canonical possible-player and dependency evidence, court
occupancy and player rest. Matches that cannot fit return to planning with a
reason. Future-day bookings for the affected draws are listed for clearing
across all venues; this is part of the reviewed operation, not a venue-only
future deletion. Started and completed matches remain protected. A dependency
outside the selected scope must not be silently moved or left invalid: reject
the operation and explain the blocker.

The apply token belongs to the event and actor and expires after thirty minutes.
Apply rebuilds the preview under scheduling locks and rejects changed evidence.
Applying removes only the listed bookings and preserves fixtures and results.
The audit records the reviewed assignments. Replaying the same operation must
not delay matches twice.

After applying, the response lists delayed matches and bookings that need
rescheduling, with a link back to planning. Editing preview choices requires a
fresh preview before applying them.

Working and published times remain separate. Applying a rain delay does not
publish or hide times; review the old public snapshots and explicitly publish
updates or hide them using the existing calendar controls.

Owning sources: `RainDelayController`, `RainDelayService`,
`EventVenueScheduleService::rainDelayNodes`, `ScheduleAvailability`, and the
rain-delay Blade view. See `RainDelayTest` and the browser rain-delay harness
for focused regression evidence. Local tests and previews do not authorize a
live schedule change, publication, communication or deployment.

Local verification on 4 December 2026: the rain-delay, publication, move-conflict,
audit and day-batch feature bundle passed on disposable SQLite in memory
(68 tests, 715 assertions). The fictional rendered browser harness passed at
320, 390, 768 and 1440 pixels, including presets, preview invalidation and the
applied report. Route registration, isolated Blade compilation and syntax checks
passed. Local MySQL was stopped and could not be started by this session;
MySQL-specific locking and contention remain unverified.
