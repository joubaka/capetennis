# Linked qualification → round robin → playoffs

The initial linked individual format supports seven distinct eligible players:
two contest one qualification match, five enter the main draw directly, and the
winner fills the sixth main place. The main draw has two groups of three,
crossed semifinals, a final, and third- and fifth-place matches.

Select **Qualification → Round robin → Playoffs** from an individual category
draw's format setup. Choose both qualifying players, three direct Group A
players and two direct Group B players, names and separate scoring choices for
qualification, main round robin and main playoffs. Main group set counts follow
their own scoring preset; playoff scoring is retained separately. Review the explicit
reset acknowledgement before creating the linked pair. Creation preserves entry
and payment history and creates private draws; scheduling and publication remain
separate actions. Existing protected results cannot be reset through this setup.

Group B's third place is **Qualifier 1**. It is a display-only reserved place,
never a fabricated registration. The prepared matches retain their identities
when the winner is confirmed. Record the decisive qualifying result, open
**Review qualification**, review the winner and confirm the transfer. The winner
is added through `QualificationDrawService`, preserving the source participation
and the main matches' saved times and courts. Confirmation fixes the source
result to protect downstream identities. Navigation never confirms a winner.
All main-draw score entry remains closed until qualification is confirmed.
During confirmation, exclude the exact validated qualification source draw
before expanding registration aliases for competing-draw checks. Subtracting
only the two current qualifier registration IDs afterward leaves historical
registrations of the same players falsely classified as another assignment.
Any genuinely separate sibling draw, including one using the same registration
or a historical player alias, must still block confirmation. Preserve source
participation, player links, entries, fixture identities and saved bookings.
Browser confirmation conflicts return their safe explanation on the review
page; JSON requests retain HTTP 409. Authorization failures remain unchanged.
Use the shared event scheduler; the legacy scheduling engine rejects this
linked format rather than omitting its cross-draw dependencies.

Use the direct **Qualification** and **Main draw** links in either workspace;
the existing event-wide **Switch draw** menu remains available.

The versioned `_qualification` descriptor lives in each draw's settings. Only
the exact validated link permits a foreign source group in the two reserved
main fixtures. Ordinary independent sibling draws still require disjoint player
identities. Generic rebuild, reset and membership operations must not strip this
descriptor or reinterpret an unresolved qualifier as a bye. Scheduling reserves
both possible qualifiers and retains qualification dependencies and rest.

Owning implementation: `QualificationDrawService`, `QualificationDrawController`,
the shared workspace header, the qualification setup/review views, and the
source-aware generation, scoring and scheduling boundaries. Regression coverage
is in `tests/Feature/Draw/QualificationDrawTest.php`. A test reference is not a
claim about deployment or a particular production event's saved state.

This is a bounded initial format, not arbitrary multiround qualifying or a
general cross-event feeder system. No schema migration is needed. Deployment,
live event restructuring, publication and communication require their own
matching authority.
