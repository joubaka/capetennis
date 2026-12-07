# Director tournament-profit shares

Saved percentages take precedence, including explicit zero. If exactly two
financial directors both have an unset percentage, their effective default is
50% each. Any saved percentage disables this automatic split; do not silently
assign the remaining percentage to an unset director. Other incomplete splits
remain unconfigured. Score-keeper assignments are excluded from the default;
historical directors retain financial entitlement after their access window
expires.

Resolve the effective configuration centrally in `EventProfitAllocation` and
reuse it for calculation, cards, reconciliation, exports and settlement
previews. Show the effective percentage, its configured/default/unconfigured
source and calculated amount even when zero. Show allocated and unallocated
profit, and warn about historical over-allocation without rewriting it. Preserve
the existing exact-cent largest-remainder allocation; tournament losses do not
create a positive profit share.

Edit percentages in **Event settings → Access & responsibilities → Event
directors**. The percentage save is explicit and separate from access autosave.
It requires `event-finance.convenor` for the exact event, the exact current
director map, a stale-state snapshot, event/director locks, exact percentage
validation and a combined maximum of 100%. Critical audit failure rolls back the
save. The finance director editor must enforce the same aggregate limit.

Ordinary access saves preserve percentages. Removing or converting an assignment
with recorded payout evidence must not delete its financial identity or null
immutable payout links. Access-window changes do not silently clear shares.
Changing financial configuration invalidates earlier settlement/allocation
previews through their canonical current-state checks. Viewing a default does
not persist 50% or rewrite historical payments.

Implementation boundaries: `EventDirectorProfitShares`,
`EventProfitAllocation`, `EventDirectorReconciliation`, event settings and
finance controllers. This documentation authorizes no production configuration
change, payment, deployment or historical reallocation.

## Local verification

`tests/Feature/EventDirectorProfitSharesTest.php` exercises default and custom
splits, explicit zero, expired access, exact cents, stale or foreign director
maps, aggregate caps, atomic audit, preserving values during real access-autosave
payloads, guarded payout identity and invalidated settlement previews. The
combined local test evidence is recorded in
[clothing supplier expenses](clothing-supplier-expenses.md#local-verification).
The final transactional-preflight regression also passed (one test, six
assertions): nontransactional scoring-role tables reject an access update before
any role, role-link or assignment writes. Existing table engines are never
converted automatically.
