# Player Plus read-only readiness report

Run `php artisan player-plus:readiness` from an authorized Cape Tennis server CLI. The command prints aggregate JSON. It has no apply, refresh or repair mode and exposes no web endpoint. It does not change settings, relationships, memberships, orders, cancellations or saved ratings, and does not contact a payment provider or send notifications.

The report describes the database and saved files of the runtime in which it runs. A local result does not verify production. No player/account identifiers, email addresses, provider tokens, credentials or reconciliation messages are included.

## Reading the report

`nightly_refresh` reads the private pipeline's saved status, stage, cycle date,
processed/failure counts, bounded prerequisite attempts, update time and generic
reason. It never exposes the private cursor, player, reference or context hashes.
This is a saved operational observation, not proof of a working host cron or a
complete audience refresh. Missing state remains unavailable; reading it starts
no calculation.

- `schema`: whether the relevant tables exist. Missing or unreadable schema makes dependent sections unavailable; it does not trigger migrations.
- `offers`: service/schema readiness, configured and effective sales switches, recurring-provider configuration presence, and annual/monthly prices in cents. A configured switch is separate from effective availability. Invalid or absent prices are reported with the same safe fallback amounts used by checkout; raw invalid setting values are omitted. Provider configuration presence does not verify provider connectivity or settlement.
- `addons`: each registered channel's normalized saved preference, server permission, schema prerequisites, supersession and eligibility for scheduled checks. Arbitrary saved values are reported as `invalid`, never echoed. Legacy draw notifications remain suppressed when the entered-event tables exist. These are switches and prerequisites, not delivery evidence.
- `notification_queue`: whether the database queue uses the exact application connection, shares its configured database and has the jobs table. An equivalent connection alias is insufficient because canonical dispatch requires the application connection. A mismatch does not open the other database. No connection names, credentials, URLs or database paths are printed. Worker, scheduler and transport verification remain separate.
- `saved_ratings`: availability through the canonical publication/policy-aware snapshot reader, current-policy agreement, saved date/staleness, Overall CTR coverage and confidence counts. Coverage counts describe saved ratings, not the narrower public participant list shown to a member. Confidence describes evidence support, not calibrated rating accuracy.
- `saved_history`: whether a policy-valid saved history can be read and its captured publication context remains available. An absent publication manifest is explicitly unknown. `stale` is true when its saved date precedes today in South African time or its source fingerprint differs from the canonical current source fingerprint. `source_fingerprint_current` reports only that comparison boolean; raw fingerprints are never output. Changed sources do not automatically make a readable history unavailable when its publication context remains valid. The same-group ratio counts consecutive calendar-month Overall CTR snapshots for the same player: same-group pairs divided by all adjacent pairs. Missing months do not form pairs. This is a continuity indicator, not an accuracy or performance measure. No source calculation or refresh is performed.
- `saved_history_artifact`: file presence, aggregate serialized bytes, the existing maximum and remaining capacity. It reads metadata only and prints no private path. Low headroom does not establish why a build failed. The non-saving build check in `docs/player-plus-nightly-refresh.md` can distinguish an actual size-limit failure from other causes.
- `core_data_readiness`: explicit saved-rating/history freshness and current nightly-completion blockers. Passing these checks is not launch approval: ordinary-member acceptance, operational support and provider verification remain separate. No automatic launch or remediation follows the report.
- `billing_review`: counts of orders carrying reconciliation notes, pending checkouts and subscriptions with a cancellation request that has not been confirmed cancelled. The counts are review queues, not a settlement or refund decision. Private reconciliation notes and provider tokens are never selected for output.
- `relationships`: legacy-owner and pivot relationship counts with existing accounts/players, active Plus player count, and deduplicated active account/player pairs. A matching `player.account-linked` audit requires the player subject and target account to match the pair. Missing matching evidence is **unknown**, not proof that a relationship is invalid. Historical ownership and audit records do not by themselves certify entitlement. The command never links, unlinks, grants, suspends or revokes access.

An `available: false` section is not replaced with invented zeros. The JSON contains generic failure reasons rather than exception messages that might disclose private values. Review missing schema or stale evidence separately through the established application workflows and their normal authorization requirements.

Regression coverage: `tests/Feature/PlayerPlusReadinessReportTest.php` verifies aggregated values, unavailable optional schema, unchanged row contents, absence of write queries, and omission of private sentinel values.
