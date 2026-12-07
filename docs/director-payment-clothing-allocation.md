# Allocate a recorded director payment to clothing

The Super User action beside eligible recorded general director payments reclassifies an amount already paid. It never initiates a transfer. The original payment is immutable: a linked negative registration adjustment and an equal canonical clothing payout preserve combined paid-out cash, combined reconciliation balance and event profit.

Review the exact original payment, recipient and outstanding clothing region, preview the amount, then explicitly confirm that the original payment included that clothing amount. A negative combined balance remains money to recover; allocation does not clear it.

Only plain positive general director payments qualify. Expense reimbursements, full net settlements, reversed or ambiguous recipients and malformed linked history are excluded. Current canonical regional recipient resolution applies; a matching name alone is insufficient. Available clothing is net of pending liabilities. Historical receipt availability still applies. Undated clothing receipts cannot substantiate an earlier payment. A known original payment date is retained as date-only evidence; an unknown original date requires separately verified actual date evidence and remains unknown on the original row.

Preview tokens bind the actor, event, original payment, server-calculated amount, recipient mapping and financial evidence. Changed or expired reviews must be refreshed; an already successful request replays without another allocation. Deterministic linked request identities, cumulative source limits, transactional dependency locks and required critical audit protect both accounting legs. No wallet, provider or bank operation is involved.

## Local prerequisites and verification

The exact additive migration is `database/migrations/2026_12_07_140000_create_director_payment_clothing_allocations.php`. It creates an InnoDB table with immutable links; it does not backfill or reclassify existing records. Required recipient-link and manager schemas must already exist. Missing prerequisites hide actions without breaking existing finance pages; direct workflow requests fail closed. All participating finance, audit and mapping tables must use InnoDB. No existing table engine is converted automatically.

Regression coverage: `tests/Feature/DirectorPaymentClothingAllocationTest.php`, alongside existing expense reimbursement, clothing settlement, director net settlement and projection tests. Deployment allowlisting permits explicit review only; it never authorizes migration execution or financial recording. Local tests use fictional records in a dedicated isolated database. Actual bank evidence and production behavior remain separate verification boundaries.
