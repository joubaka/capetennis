# PayFast Onsite Payments

Onsite checkout is opt-in through `PAYFAST_ONSITE_ENABLED=true` in environment configuration. The default remains hosted checkout. This implementation does not change any environment file or enable the production feature.

Apply only the reviewed migration `database/migrations/2026_12_07_120000_create_payfast_onsite_attempts_table.php` before enabling onsite. It is listed in `deploy.config`; listing it does not authorize production execution. No credentials belong in this document or in frontend HTML.

## Checkout lifecycle

Existing registration, team, trial-participation, clothing, category-adjustment and Player Plus entry points retain their owning authorization and handoff services. The shared Payfast renderer replaces provider fields with an opaque token stored in the authenticated payer's session. Rendering performs no provider request.

The authenticated, CSRF-protected onsite POST requires HTTPS. It rechecks the typed order, current payer, amount, participant/event context and payable state under an order lock. Ordinary/team checkout windows use `CheckoutExpiryPolicy`; Plus and category adjustments retain their recorded expiry. Clothing onsite launches are limited to 30 minutes from creation. Existing hosted behavior remains unchanged when the flag is off.

Before contacting PayFast, a durable unique attempt record is committed for the typed order, original handoff clock and sandbox/live mode. The provider identifier and navigation URLs are encrypted at rest. Repeated launches reuse the saved identifier after checking current order state. A pending record without a result is uncertain and blocks another provider request, including after cache loss. Do not delete such a row to retry: reconcile the original attempt and payment evidence first. There is no automatic hosted fallback or automatic network retry.

The provider modal callback only navigates to the existing return flow. It never marks an order paid, activates an entry/membership, debits a wallet or releases a reservation. Existing verified ITNs remain the only PayFast settlement authority. Closing the modal keeps the same identifier available and does not cancel the order.

## Local verification

Use an isolated `ct_testing` database, `APP_ENV=testing`, `DB_CONNECTION=mysql`, `DB_DATABASE=ct_testing`, `LOG_CHANNEL=null` and `CT_TEST_ARRAY_TRANSPORTS=1`. Run:

```text
php vendor/bin/phpunit tests/Feature/PayfastOnsiteTest.php
php vendor/bin/phpunit tests/Unit/DeploymentConfigTest.php --fail-on-skipped
php vendor/bin/phpunit --testsuite Feature
```

Feature tests enable the flag in process, fake the identifier endpoint and verify pricing, payer/session scope, event isolation, stale state rejection, durable retries and unchanged financial records. Browser QA can render the actual Blade with a synthetic UUID and intercept the provider engine; it must not use real credentials or make a charge.

An actual PayFast sandbox end-to-end test additionally requires HTTPS, sandbox merchant configuration and a publicly reachable isolated ITN callback. HTTP loopback alone cannot establish provider compatibility. Mocked tests do not prove a real provider transaction or live account enablement.

PayFast's sources currently conflict: the developer documentation lists a sandbox onsite endpoint, while the [official PHP SDK README](https://github.com/Payfast/payfast-php-sdk#onsite-payments) says onsite is unavailable in sandbox mode. Treat actual sandbox support and the sandbox engine host as unverified until PayFast confirms them. Do not substitute live credentials to work around a failed sandbox test.

Official contract: [PayFast developer documentation](https://developers.payfast.co.za/docs#onsite-payments). Identifier requests use `/onsite/process`; the modal uses `/onsite/engine.js` on the matching sandbox/live host. Onsite signatures use checkout field order, independently of the existing hosted signature implementation and alphabetically signed refund/subscription API headers.
