# Player Plus management

Open **Super Admin → Player Plus → Manage Player Plus**, or `/superadmin/player-plus/manage`. Only `super-user` accounts can use these routes. The dashboard searches player names/profile numbers, original payer names/emails and order references such as `P123`. All lists are paginated. The payment review history filter includes already reviewed cases; open the review to inspect its receipt-specific resolution status.

## Welcome and first steps

The pathway page shows a dismissible introduction for linked accounts with Plus access. The browser remembers the first visit separately for each account and player. A different browser or cleared site storage can show it again. The introduction contains no payer details.

Automatic onboarding is off by default. With `PLUS_ONBOARDING_ENABLED=true`, an eligible linked payer's first verified purchase for a player includes the welcome in the payment confirmation. Sponsors without private access and subsequent payments retain the ordinary receipt. Payment never links an account.

For a customer who already received an ordinary confirmation, run `php artisan player-plus:welcome <numeric-order-id>` without options. This previews the recipient, subject and HTML without reserving mail. Review the rendered message and recipient privately. After explicit approval for that exact message, use the same command with `--approve=<reviewed-fingerprint>`. This reserves one managed welcome independently of automatic onboarding. A changed preview requires fresh review. Never replay the payment or reset the original receipt.

With automatic onboarding enabled, the daily 08:32 Johannesburg notification run checks for a welcome accepted by the mail server at least 72 hours earlier. The follow-up requires continuing eligibility and the same recipient. A queued message is not proof of acceptance, and acceptance does not establish inbox delivery or opening.

## Access support

- Select **All players · add access** to find a player with no purchase.
- **Activate or edit dated admin access** records a separate, explicit grant. Enter start/end dates, a reason and confirmation. It creates no payment, membership receipt or account link. It adds access alongside any verified paid term; shortening a grant does not shorten a paid term.
- **Deactivate all Player Plus access** blocks the player's linked-account access even when a subsequent verified payment renews their paid term. This does not cancel billing or refund money.
- **Restore underlying paid / admin access** lifts deactivation and uses the existing dated grant or paid entitlement. It does not extend expired terms.
- **Remove admin grant · use paid access only** clears the grant and deactivation. Verified paid access then determines eligibility.

The player detail separates access support from future billing and links directly to the order controls. There is no billing pause/resume or paid-time freeze. Restoring access retains the original expiry. Cancelled subscriptions do not display an obsolete next-billing date; pending cancellations explicitly warn that charges may continue.

Dates use the configured application timezone and the end time is exclusive. A reason and confirmation are required. Changes lock the player, reject stale versions and retain append-only before/after audit evidence. Retried identical submissions do not duplicate a change. Grants and suspension do not make sponsors player owners; existing account/player links remain required for private access. Players with Plus history or admin overrides remain blocked from automatic duplicate merging.

## Checkout and subscription support

Player Plus uses its own recorded five-minute checkout window, separate from event registration checkout expiry. `player-plus:expire-checkouts` runs every minute in bounded batches. The payer's orders list is read-only and does not close or delete hidden attempts. Closure uses the canonical payment cancellation service under player/order locks. Payment, wallet ledger, provider receipt, membership, subscription or inconsistent amount evidence prevents automatic closure and remains available for review. Original handoff evidence and expired order history are retained; a late verified payment follows the existing original-payer reconciliation flow rather than activating membership.

My Player Plus orders includes verified successful purchases and unexpired pending checkouts, filtered before pagination, with separate admin activations for currently linked players. Expired, unsuccessful or unverified completed attempts remain stored for audit and authorized direct detail access. The detail view displays **Payment verified** only with canonical verified settlement and a complete, increasing purchased term. Inconsistent paid or activation flags and missing or invalid term dates display **Payment needs review** without modifying payment history, access or billing. Subscription rows show renewal or cancellation confirmation status and link to the existing order cancellation controls; once-off purchases state that they do not renew. Stopping renewal still requires the payer's explicit confirmation and PayFast acknowledgement. `PlayerPlusLaunchTest` covers list filtering, missing-schema empty states and these detail display guards.

### Checkout diagnostics

After deployment, file-only daily `storage/logs/player-plus-checkouts-YYYY-MM-DD.log`
records the last observed checkout stage, retained for 30 days. Search the exact
`order_id` (or `unverified_order_id` for transport observations). Before an order
exists, `unverified_player_id` and the per-request `correlation_id` join request
ingress to its outcome. These identifiers are support correlations, not access
authorization. No public diagnostics endpoint or new database table is added.

- `request_ingress` / `request_outcome`: create, pay or close request and its HTTP
  outcome. Exceptions retain their class and inferred status, never private error
  messages or submitted form values. An inferred status precedes Laravel's final
  exception rendering; a redirect is not payment success.
- `checkout_created`, `handoff_prepared`: committed saved checkout and preparation
  of its five-minute PayFast window. `launch_response_prepared` means Cape Tennis
  rendered its launch response. None proves the browser received the page,
  submitted the form or reached PayFast. Cape Tennis cannot observe the provider's
  internal payment screens or bank authentication.
- `browser_cancel_return` / `browser_success_return`: an authorized payer visited
  the corresponding return URL. Both are explicitly unverified navigation signals;
  they prove neither cancellation at PayFast nor settlement. Manual URL visits and
  repeated refreshes can produce these observations.
- `callback_ingress` / `callback_outcome`: the shared early callback middleware
  received a form labelled `PlayerPlus` and observed its HTTP outcome. Identifiers
  remain unverified; HTTP 200 alone is not settlement. The shared
  `payfast-callbacks-YYYY-MM-DD.log` carries the same correlation ID.
- `membership_activated`, `payment_reconciliation_required`, `checkout_expired` /
  `checkout_cancelled`: committed order transitions, recorded only after commit.
  Closure stages also check the final committed status: canonical expiry's
  intermediate reservation cancellation must not appear as a separate checkout
  cancellation. A genuine final cancellation still records `checkout_cancelled`.
  Rollbacks do not produce these stage records. Financial proof remains in the
  canonical receipt, ledger, membership and audit records, not this diagnostic log.

The allowlisted context contains internal IDs, saved price/plan/status and stage
times, plus bounded transport references/outcomes. Never add contacts, complete
payloads, signatures, credentials, subscription tokens or arbitrary error/reason
text. Logging failures are ignored so they cannot change payment behavior; missing
logs are therefore not proof that a step did not happen. Existing attempts cannot
be reconstructed retrospectively by deploying the logger. Focused coverage:
`PlayerPlusCheckoutTelemetryTest` and `PayfastCallbackTransportTest`.

The player detail lists orders, payer, stored amount, verified payment reference and subscription billing/cancellation state. **Resolve this order** allows a super user to close a consistent unpaid checkout through the canonical payment cancellation service. It rejects active payment windows, receipts, settlement or activation evidence. The payer can then start a new purchase. Original checkout/handoff evidence is retained.

**Stop automatic renewal / retry cancellation** invokes the existing PayFast subscription cancellation service only on explicit confirmed submission. Every admin attempt and successful confirmation records the actual actor/reason. A failed confirmation remains pending; automatic charges may continue until PayFast confirms. Stopping billing preserves already paid access. No provider tokens are displayed.

The action is available on renewal orders as well as the original subscription order, so a long paginated history does not hide cancellation behind the first purchase. The canonical service resolves and validates the original payer/player binding. Payment labels use canonical verified settlement evidence for the current page: exact payer-wallet debits display **Verified · Wallet**, and settled PayFast purchases display **Verified · PayFast**. Flags without matching wallet evidence remain **Not verified**.

**Review receipts and record resolution** uses the existing reconciliation workflow. Resolution notes do not execute refunds, transfer purchases or change payment evidence. Refunds and other financial remedies still require the established separately authorised financial process. Do not mark an unpaid order paid or manufacture a receipt to fix access; use an audited admin grant when warranted.

## Local installation and verification

Required migration: `database/migrations/2026_11_02_120000_create_player_plus_access_overrides.php`. Its exact path is allowlisted in `deploy.config`; that does not authorise production execution. Local work does not include commit, push, deployment, live gateway verification or outbound communication.

Focused coverage: `tests/Feature/PlayerPlusManagementTest.php`, existing Player Plus Membership/Launch/Monthly/PricingDisplay suites and `tests/Unit/DeploymentConfigTest.php`. Setting `CT_PLUS_MANAGEMENT_QA_HTML=1` during the management feature tests writes HTTP-rendered browser fixtures for `tests/Browser/player-plus-management.cjs` under `storage/framework/testing/`.
