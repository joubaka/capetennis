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

## Explaining a director balance

The director-card breakdown is read-only. Show the tournament expenses,
reimbursements, signed payment records, earned profit share and final tournament
balance from the same canonical reconciliation used by the summary. General
payments do not establish an expense/profit split. Keep original payments,
corrections and verified clothing-allocation adjustments visible so their signed
amounts explain the net payment total without inventing another cash transfer.

Use `EventDirectorReconciliation::paymentsForDirector()` for summaries and detail.
Legacy recipient-only payments require an exact, unique account match; never
match names. Conflicting or unresolved recipient evidence must be labelled for
review, not silently reassigned or presented as verified receipt by the director.

Attributing a clothing region to a particular director requires the existing
explicit recipient mapping. The independent event-wide **Clothing breakdown**
below the tournament director cards can show every authorized event region,
including unmatched and supplier-only regions, without assigning its balance
to a director. Keep receipts, refunds, settlements and supplier-cost reporting
out of the expanded tournament-card details. Supplier costs do not debit
central cash again, and a
combined historical transfer must retain its recorded tournament/clothing legs.

Card previews are bounded and identify their record count. Full histories are
event/director-authorized and paginated; pagination must not alter totals.
Use the Bootstrap-compatible paginator view in the shared Bootstrap layout;
Tailwind pagination is not styled there and can render oversized navigation.
On the Breakdown tab, place tournament director balances first and the separate
Clothing breakdown directly below them, before entry statistics and supporting
summary cards. Keep a single instance of each section and its anchor IDs.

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

The read-only director breakdown is covered by
`tests/Feature/EventDirectorBreakdownTest.php`. Its affected local bundle passed
65 tests and 603 assertions, followed by the final supplier-only/clothing-history
case (one test, 11 assertions). Independent final breakdown, projection and
profit-share checks passed 26 tests and 257 assertions with `--fail-on-skipped`.
These checks cover source/totals parity, signed history, event/director access,
bounded previews and pagination, no financial writes on detail GET, independent
clothing reporting and section placement within the Breakdown tab.
