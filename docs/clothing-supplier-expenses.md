# Clothing supplier expenses

## Accounting scope

Supplier invoices and recorded payments belong to the exact event and clothing
region. The convenor pays the supplier using clothing funds already remitted to
them. These records report supplier costs and payment evidence; they do not
initiate transfers, debit central clothing funds again, reserve central payouts,
change tournament expenses/profit, or change the clothing settlement balance.

Keep net clothing receipts, supplier costs, recorded supplier payments and
outstanding invoices visibly distinct. Receipts less recorded supplier costs is
a provisional clothing margin, not proof that every cost is recorded or that
cash is available centrally. Missing remittance evidence or a funding gap is
unreconciled information, not inferred personal funding or bank verification.
Catalogue item cost prices and historical tournament expense labels must never
generate invoices automatically.

## Recording and corrections

Clothing financial mutations remain Super User only. Authorized event-finance
readers may view the report. Record the supplier, exact invoice amount, invoice
date and reference in the correct event/region. A full supplier payment needs
the actual payment date/reference and explicit confirmation that it already
happened. An invoice can start unpaid or be recorded together with its full
payment atomically. This workflow records full payments only; it must reject a
second or mismatched payment rather than count it twice.

Invoices, payment evidence and reasoned reversals remain immutable. Reversing a
paid invoice does not reverse a supplier payment or prove money was returned.
Retain its original payment in historical paid/funding figures and flag it for
reconciliation, independently of active costs and outstanding invoices.

Use canonical finance services, event/region/invoice locks, payload-bound
idempotency and critical audit evidence in the same transaction. Reject foreign
regions/invoices, changed retries and unauthorized actors. If the additive
schema is unavailable, existing finance pages must remain usable and new
recording actions must fail closed.

Implementation boundaries: `ClothingSupplierCosts`, `ClothingSupplierInvoice`,
`ClothingSupplierPayment` and `ClothingSupplierCostController`.

## Migration and authority

The exact additive migration is
`database/migrations/2026_12_07_170000_create_clothing_supplier_costs.php`.
It must be explicitly listed in `deploy.config` and covered by
`DeploymentConfigTest`. It creates no historical expenses or payments.
Allowlisting and local test execution do not authorize production migrations,
supplier payments, deployment or historical financial recording.

## Local verification

On 7 December 2026 the affected supplier, profit-share, financial and settings
run passed 168 tests and 1,179 assertions. Independent supplier/profit,
deployment-configuration and repair checks passed 87 tests and 1,201 assertions.
These used isolated synthetic databases and array mail transports; they do not
establish production migration, real invoices, bank payments or live delivery.

`tests/Feature/ClothingSupplierCostsTest.php` covers exact full payments,
invoice/payment/reversal retries, corrected references, paid-on-reversed evidence,
authorization and event/region isolation, audit rollback, complete totals beyond
the visible history limit, and unchanged tournament/central clothing balances.
`tests/Feature/EventDirectorProfitSharesTest.php` covers the related independent
profit configuration. The required `DeploymentConfigTest --fail-on-skipped`
check passed with the exact new migration allowlisted.
