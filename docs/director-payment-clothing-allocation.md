# Allocate a recorded director payment to clothing

## Separate tournament and clothing balances

Default finance screens and exports show tournament and regional clothing
balances independently. A shared recipient does not authorize an automatic
offset or turn the two balances into one amount to pay or recover. Tournament
director payments cover expenses, profit share or advances; clothing payments
use the separate regional clothing workflow. An explicitly agreed combined
settlement retains its reviewed registration and clothing legs.

Operational `EventExpense` records are tournament expenses. Supplier invoices
and payments belong to the separate [clothing supplier expense ledger](clothing-supplier-expenses.md).
Catalogue clothing cost prices remain metadata, not invoice or payment
evidence. Do not infer a historical payment's purpose from its
amount, recipient name, balance or a custom expense-category label. Verify its
supporting evidence before using the allocation workflow below; never silently
rewrite the original payment or manufacture a supplier expense.

## Evidence-backed allocation of an existing payment

The Super User action beside eligible recorded general director payments reclassifies an amount already paid. It never initiates a transfer. The original payment is immutable: a linked negative registration adjustment and an equal canonical clothing payout preserve combined paid-out cash, combined reconciliation balance and event profit.

Review the exact original payment, recipient and outstanding clothing region, preview the amount, then explicitly confirm that the original payment included that clothing amount. Allocation preserves the combined cash control total; it does not waive any remaining tournament or clothing balance.

Only plain positive general director payments qualify. Expense reimbursements, full net settlements, reversed or ambiguous recipients and malformed linked history are excluded. Current canonical regional recipient resolution applies; a matching name alone is insufficient. Available clothing is net of pending liabilities. Historical receipt availability still applies. Undated clothing receipts cannot substantiate an earlier payment. A known original payment date is retained as date-only evidence; an unknown original date requires separately verified actual date evidence and remains unknown on the original row.

The recipient director's operational access window does not invalidate existing
financial identity or historical payment evidence. A Super User may review and
allocate the payment after that access expires, or before a future operational
window starts. This does not extend access, change roles or allow a scorekeeper
to act as a financial director. Retain the exact current event/director/user,
unique recipient and regional mapping checks, all signed source/history checks,
dated receipt evidence and refund reserves.

Reading an already confirmed financial-recipient link likewise does not expire
with the target director's operational access window. Changed target identity,
regional assignments, missing confirmation and ambiguous mappings still fail
closed. This does not relax the separate creation/confirmation requirements for
a new recipient link.

Preview tokens bind the actor, event, original payment, server-calculated amount, recipient mapping and financial evidence. Changed or expired reviews must be refreshed; an already successful request replays without another allocation. Deterministic linked request identities, cumulative source limits, transactional dependency locks and required critical audit protect both accounting legs. No wallet, provider or bank operation is involved.

## Local prerequisites and verification

The exact additive migration is `database/migrations/2026_12_07_140000_create_director_payment_clothing_allocations.php`. It creates an InnoDB table with immutable links; it does not backfill or reclassify existing records. Required recipient-link and manager schemas must already exist. Missing prerequisites hide actions without breaking existing finance pages; direct workflow requests fail closed. All participating finance, audit and mapping tables must use InnoDB. No existing table engine is converted automatically.

Regression coverage: `tests/Feature/DirectorPaymentClothingAllocationTest.php`, alongside existing expense reimbursement, clothing settlement, director net settlement and projection tests. Deployment allowlisting permits explicit review only; it never authorizes migration execution or financial recording. Local tests use fictional records in a dedicated isolated database. Actual bank evidence and production behavior remain separate verification boundaries.

On 7 December 2026, four new expired/future recipient cases reproduced the old
reconciliation rejection before the fix. The corrected allocation, recipient
link, projection and net-settlement suites passed 50 tests and 495 assertions;
an additional actor/identity/scorer rejection case passed one test and eight
assertions. Independent final allocation/link checks passed 31 tests and 310
assertions, and repair-library validation passed three tests and 838 assertions.
The regressions cover preview, apply and replay with immutable original records,
unchanged access/roles, exact paired ledger legs and unchanged combined cash and
profit. These are local synthetic checks, not a production allocation.
