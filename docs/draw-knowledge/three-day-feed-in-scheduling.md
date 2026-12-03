# Three-day feed-in trials schedule

User decision, 3 December 2026: generated individual 16- and 32-line feed-in
draws can use a three-day programme with no more than three matches per player
per day. The Schedule page supplies venues, courts, daily opening/finishing
times, match duration, player rest and court gap. The preset generates a full
private preview; saving and publishing remain separate actions.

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
