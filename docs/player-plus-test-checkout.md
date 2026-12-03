# Super User Player Plus payment test

`GET /superadmin/player-plus/test-checkout/players/{player}` reviews the canonical player and the currently signed-in Super User payer. It creates no order. The payer must manually accept the current purchase details before submitting the POST on that page. The resulting payer-owned order link is `/player-plus/orders/{order}`; sharing it does not transfer ownership.

The server fixes this test purchase at R20.00 for one non-renewing 12-month term. Submitted price, plan, payer, player, wallet and recurring options are rejected. This flow never changes standard annual/monthly prices or public sales settings, creates family links, or grants access before verified payment.

`PlayerPlusService::startSuperUserTest()` uses the shared player/order locking and membership, admin-access, outstanding-subscription and pending-checkout protections. Normal and test orders cannot reuse or reprice each other. The immutable `super_user_test` column and mandatory `player-plus.super-user-test-created` audit record preserve exact player, payer, price, plan and accepted terms. Audit failure rolls back creation.

Only this recognized R20 annual order with its current Super User payer may begin PayFast handoff while normal sales are paused. The ordinary payer-owned pay route and signature/merchant/COMPLETE/exact-amount ITN verification remain authoritative. A later role change blocks new handoff but does not discard an already verified provider payment. Expired/cancelled payments retain their original payer and handoff evidence for reconciliation and cannot activate membership.

The schema change is `database/migrations/2026_12_03_180000_add_super_user_test_to_player_plus_orders.php`, explicitly included in `deploy.config` `MIGRATION_PATHS`. The test review is unavailable until the required schema exists. Allowlisting does not authorize production migration execution, deployment, order creation or payment.

Focused regression: `tests/Feature/PlayerPlusSuperUserTestCheckoutTest.php`. Run the existing Plus checkout/payment suites and `tests/Unit/DeploymentConfigTest.php --fail-on-skipped` before release. No recorded test result or prior approval authorizes another production action.
