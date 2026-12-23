# Event payout requests

An assigned event administrator with the admin role, or a Super User, can open
**Request payment / complete event** from the shared event workspace header.
This requests review of event registration funds; it does not instruct a bank
transfer, record a payout, debit a wallet or send mail.

Interim requests accept a rand amount strictly below the current positive
registration balance, with no fixed percentage. Final requests use the entire
remaining registration balance calculated server-side and require an explicit,
audited completion attestation. Historical status text, dates or published results
alone do not qualify. Completion cannot precede the scheduled end date (start date
if no end date); changed dates or a reopened status invalidate the attestation
until completion is confirmed again. The operational status becomes completed,
without changing registration settings or publishing results.

The canonical financial ledger supplies the provisional registration balance,
after recorded payouts. Clothing is excluded. Pending registration refunds block
requests. This balance is held event funds, not an individual director's profit
share or entitlement. Super User must separately reconcile expenses,
reimbursements, recipient identity, profit shares and refunds through the existing
finance workflow before recording an actual payment.

The Super Admin financial dashboard links to the paginated review queue. Pending
and reviewed requests prevent another request for the same event. Mark reviewed
means review only. Reject or close administratively requires a note and releases
the request for a fresh submission; neither action proves payment. Record an
actual payout separately through the canonical finance service before a later
request, so the ledger reflects the reduced remaining balance. No requester is
automatically selected as the recipient.

Event locks serialize request creation and completion; actor-bound submission
tokens make retries safe, and event-bound signed balance previews reject stale
submissions. Original request details cannot be edited or deleted. Canonical
audit failure rolls back completion, creation and review. Completion and request
rows are operational records, never settlement evidence.

## Locking tournament expenses after payout

Authorized event staff can correct or delete operational expenses while payouts
are in progress. Interim director payments remain recorded at their original
amounts. An expense individually marked reimbursed is itself payment evidence,
so its amount and attribution are protected even before finalization.

After reviewing the expenses and registration reconciliation, a Super Admin
can open **Confirm payouts complete** on the **Expenses** tab. They attest that
all tournament payouts have been made and confirm the permanent expense lock.
The application records the event, actor and time in the audit log and rejects
confirmation if the reviewed expense or recorded payout rows have changed, or
if director reconciliation shows a positive balance or an unresolved payout.
The confirmation is an operator attestation. It does not initiate or verify
a bank transfer and does not freeze independently recorded receipts, refunds
or clothing transactions.

Implementation: `EventExpenseFinalizationService` and `EventExpense`.
Regression: `tests/Feature/EventExpenseReimbursementTest.php`.
Required migration: `database/migrations/2026_12_23_120000_add_expenses_finalized_at_to_events.php`.

Implementation: `EventPayoutRequestService`, `EventPayoutRequestController`,
`EventPayoutRequest`. Regression: `tests/Feature/EventPayoutRequestTest.php`.
Required migration: `database/migrations/2026_11_24_130000_create_event_payout_requests.php`.
Allowlisting this path in `deploy.config` does not authorize production execution.
