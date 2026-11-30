# Administrative entry wallet correction

Use `payments:correct-admin-entry-wallet` for an explicitly authorized payment
from a named payer's wallet against an existing ordinary individual administrative
entry. A generic wallet adjustment does not allocate registration income to an
event. This workflow preserves the entry and registration, creates the canonical
paid order/item and wallet debit, and archives the original zero-money admin
receipt so its Cape Tennis fee is not counted twice. Original receipt amounts
and before/after audit evidence remain available. No email is sent.

## Review and apply

The operator must be a Super User. Independently verify the exact event, entry,
player, payer and original admin receipt, and establish that no private funds
were collected. The payer is explicitly selected; this does not create a player
account link or confer player ownership.

```text
php artisan payments:correct-admin-entry-wallet EVENT ENTRY PLAYER PAYER RECEIPT --actor=ACTOR --reason="Reviewed correction reason" --confirm-no-private-funds
```

This first call is read-only. Review the server-calculated division fee, wallet
before/after amounts, new Cape Tennis fee and old fee liability to archive.
To apply, repeat the exact arguments with `--apply --confirmation=TOKEN`, using
the preview's opaque confirmation. Treat that token as an action credential;
do not publish it. It is bound to the actor, exact IDs, reason and reviewed
state, and expires after 15 minutes. Changed state requires a new preview.
An unchanged repeated apply verifies the original correction without another
debit; altered corrected records require separate review.

## Supported boundary

Only an active, unlocked ordinary individual division with one exact unused
zero-money administrative receipt is supported. The service rejects other
checkouts, conflicting entries, unresolved wallet reservations, insufficient
funds, refund evidence, and dependent competition, invitation or payout history.
It does not reopen registration, bypass admission for a new player, withdraw an
entry, or reconcile a privately collected payment.

Order creation, canonical reservation/finalization, wallet debit, entry update,
receipt archival and audit commit atomically. Failure rolls the whole correction
back. The wallet remains derived from its transaction ledger.

## Verification and authority

`tests/Feature/AdminEntryWalletCorrectionTest.php` covers preview immutability,
exact amounts and counts, event accounting and one fee, retained entry/receipt
history, payer sponsorship without linking, authorization and event/player
isolation, stale preview, reservations, insufficient funds, retries, rollback
and no mail even with notifications enabled.

Local implementation and tests do not prove deployment or a live payment.
Commit, push and deployment require their own explicit authority. Applying the
command requires authorization for that exact payer, entry and payment; this
guide grants no production authority.
