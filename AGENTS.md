# Cape Tennis application guidance

## Runtime and architecture

- The application runs on PHP 8.5 and Laravel 13. Keep new code compatible with both.
- Route financial mutations through `PaymentOrchestrator`, `TeamPaymentService`, `RefundRequestService`, `RefundExecutionService`, `FinancialLedgerService`, and `EntryService`. Do not update wallet, payment, refund, or withdrawal state directly in controllers.
- Wallet balances are derived from `wallet_transactions`; never introduce or mutate a cached balance column.
- Keep tournament income, operational expenses and director payments separate from clothing receipts, refunds and settlements in default finance screens and exports. Matching recipients do not authorize automatic netting. Combined settlements require an explicit reviewed split through the canonical services; historical payment allocations require verified evidence and must preserve original records.
- Clothing supplier costs paid by convenors from remitted clothing funds are a separate reporting ledger. Recording these invoices or payments must not debit central clothing funds again, reserve central payouts, change tournament profit or manufacture historical expenses. Missing remittance evidence is an unreconciled funding gap, not proof of a new transfer or personal funding.
- Tournament profit shares use saved director percentages, including explicit zero. Only exactly two financial directors with both percentages unset receive the automatic 50/50 default; other incomplete splits require configuration. Score-keeper assignments do not receive this default, and an expired access window does not erase financial entitlement. Profit-share saves must be explicit, event-scoped, stale-safe and audited independently of access autosave.
- PayFast ITNs must verify signatures, require `COMPLETE`, validate server-calculated amounts, lock orders, and remain idempotent.
- Applying wallet funds reserves them but does not debit the wallet. Debit only during verified finalization. Cancellation releases or resets reservations through a payment service.
- Registration and team checkouts share a 30-minute expiry window, measured from the PayFast handoff when present and otherwise from checkout creation. Expire only otherwise unpaid, consistent attempts without settlement evidence or pending/verified EFT proof. Close through canonical services, release reservations, and retain immutable original handoff evidence; delayed verified payments for expired attempts belong to the original payer for reconciliation and must not activate entries or debit released wallet reservations. Existing expired attempts retain their recorded historical window and are never reopened by a policy change.

## Registration and withdrawal invariants

- Open event registration is payer-sponsored: any otherwise eligible authenticated user may register an eligible player without owning or linking to that player. Preserve event-specific nomination, invitation, agreement, profile, publication and eligibility gates; sponsorship does not grant player ownership or access to another payer's checkout.
- Supported flows include individual, team-player, admin/free, PayFast-only, wallet-only, and hybrid wallet/PayFast registrations.
- Verify ownership and team/player/event relationships server-side. Never trust submitted financial values or identifiers without resolving them against the order.
- Create paid admin entries through `EntryService::addPlayerAsAdmin()`.
- Accept refund requests only after withdrawal. Enforce ownership, withdrawal state, deadlines, payment state, and idempotency.
- A signed-in holder of a team-selection invitation link may confirm its decline without owning or linking to the player. Preserve event/team/import validation, deadlines, paid and in-flight checkout protections, and the actual actor in audit history; this does not grant player ownership or clothing-decision access. Interprovincial Trials retain their separate linked-account decline restriction.
- A confirmed team-selection decline notifies its event's regional convenor through the canonical regional-manager resolver and managed mail after commit. Do not notify on preview, rejected/repeated declines, or guess a recipient when the regional contact is missing or ambiguous.
- Preserve original paid state as an audit record after refunds; refund status records the reversal.
- Withdrawals must remove active draw, fixture, or roster participation. A late team withdrawal with no refund path must free its roster slot immediately.
- Self-service withdrawal closes at the start of the event's start date in the application timezone, independently of the refund deadline. After that boundary only an otherwise authorized `admin` or `super-user` may withdraw; convenor or regional-manager status alone does not bypass it.
- Interprovincial Trials registration is payer-sponsored: sponsorship authorization must never depend on owning or linking to the nominee. While registration is open, any otherwise eligible authenticated user, including the normal agreement and profile gates, may register an exact currently published nominee without an email invitation; that actor becomes the payer without gaining player ownership or creating a `user_players` link. Any otherwise eligible authenticated user may restart an unpaid checkout before payment handoff through the canonical cancellation and reservation-release services, becoming the new payer without gaining player ownership. Only the current payer may access or cancel their order; paid checkouts and PayFast attempts inside the shared 30-minute window cannot be taken over; declining remains restricted to an account already linked to the nominated player.

- Camp registration methods (open, invitation-only, or open with invitations) are independent of optional regional, manual and coach nomination sources. Invitation-only admission requires an approved nominee in the exact camp division and remains payer-sponsored. Coach submissions require organiser approval before invitations; a previous team decline is never a camp decline. Saving camp settings must not publish the event or open registration automatically.

## Mail, secrets, and dashboards

- Family linking is free and limited to two distinct parent/family accounts per player. Verified player-self access and explicitly classified technical staff previews are separate. Enforce the limit across invitations, approvals, staff linking and duplicate merges; historical over-limit links require staff review and must not be removed automatically. Sharing a player's active Plus access never transfers payer-owned billing.

- Cape Tennis uses the standard light appearance on every device. Keep the shared layout light-only; do not restore device-driven dark mode, stored theme selection, or appearance switches.

- On frontend nomination lists, region names, abbreviations and provenance badges appended to player names are visible only to `admin` and `super-user`. Omit them server-side for guests and other roles. This rule does not change fixture or scoring views.
- Player `email_2` and `email_3` are optional notification contacts. Resolve operational player updates and announcements through `TeamSelectionContactService::emails()` so valid addresses are normalized and deduplicated. These fields must never participate in identity matching, account linking, authorization, or payer receipt routing. Preserve the existing actionable invitation recipient; additional contacts receive notification-only copies without invitation, decision, clothing, or checkout links, included in recipient review and stale-contact checks.
- Use the configured AMS/managed mail service; do not add batch-send transport logic.
- SMTP dispatch is limited by `outbound-mail` to 14 messages per second (`MAIL_RATE_PER_SECOND=14` by default).
- Restrict super-admin settings and financial tools to `super-user`.
- On pages shared with other roles, mark interactive controls exclusive to Super Admin (`super-user`) with the shared orange control border. Omit these orange markers throughout pages already guarded exclusively for Super Users, including their navigation. Keep shared controls unmarked; this visual cue never grants access or replaces server-side authorization.
- Never expose PayFast merchant keys, passphrases, SMTP credentials, or other secrets. Production diagnostic endpoints must be unavailable.
- Bound or paginate dashboard datasets. Do not load all historical events, completed refunds, wallets, or wallet transactions in one request.

## Verification

- Only published, effectively CTR Approved events may contribute to player ratings, including historical matches, finishing positions and trial baselines. Use `CtrCertificationStatus` for both the badge and evidence. Explicit exclusion overrides automatic approval and planner certification. Keep ordinary result visibility independent.

- Rating pools must always remain separate: Red, Orange, and normal CTR (Green/Yellow). Never combine evidence or scores across these pools, substitute another pool when a rating is missing, or display a combined-ball rating as CTR. "Overall" means all ages within the Green/Yellow CTR pool, never a combination of ball levels. Apply this rule across ratings, lists, badges, history, match comparisons and pathway guidance. Historical combined calculations do not authorize continued mixed-pool use.

- For ordinary Plus viewers, CTR badges on published individual draws are restricted server-side to their currently linked, actively entitled players and actual assigned opponents in the same draw. Never expose the whole field, possible feeder opponents, unrelated teammates, private opponent history or broader lazy-loading payloads. Team contexts require an explicit assigned-lineup scope and otherwise remain unavailable. Preserve separately authorized Super User and regional views, publication gates, ball-pool context and PDF exclusions.

- A visitor may preview the actual saved ratings of the two players in one definite published individual singles matchup before registering. This is a separate, server-limited once-off session preview, not Plus membership or permission to expose the draw's ratings. Resolve the exact eligible fixture and participants server-side, preserve ball-pool and rating-confidence qualifications, and return only those two public identities and rating summaries. Never include private history, broader field ratings, possible opponents, team/doubles lineups or unpublished data. Missing or unavailable ratings must not consume the preview; later attempts require registration or Plus discovery, while ongoing real-data access retains the normal linked-player and entitlement gates.

- When investigating missing player results or CTR evidence, always check the event's attached documents when structured finishing results or match records are absent. Review the actual documents before concluding that no result evidence exists; a missing local attachment file does not mean the event has no document. Record the document reference and distinguish verified finishing positions from team-selection order, reserves, or registration lists. Preserve publication, identity, event-isolation, and rating-confidence checks; an attachment alone must not manufacture played matches or final placings.

- For draw and scheduling work, consult `docs/draw-knowledge/README.md` for reviewed problem/solution history and focused regressions. Verify its rules against current owning code; historical repairs and release approvals do not authorize new live actions.

- Use the canonical Flexible Monrad bracket design wherever the format allows: compact player identity labels on thin black bracket lines, per-player scores beside the names, small match and published schedule details, and clear stage headings. Reuse the shared layout, rendering components and stylesheet rather than approximating them with a separate custom SVG. Preserve each format's exact winner/loser routes, publication gates and readable screen/print layout. See `docs/draw-knowledge/interpro-round-robin-feed-in.md` for the Interpro arrangement.

- Individual round-robin scheduling rotates through group rounds by default, visiting larger groups before smaller groups within each round and breaking equal-size ties by group name, rather than finishing one group's programme first. Use the full group membership even when planning selected fixtures only. Preserve played and fixed assignments, court availability, player rest and playoff dependencies; this rule does not change team-tie ordering.

- Add regression coverage for authorization, cross-event isolation, idempotency, exact amounts, and record counts when changing financial flows.
- Run focused tests first and the complete feature suite for cross-cutting registration or payment changes.
- Verify `git diff --check`, route registration, and Blade compilation before committing.
- Do not run all pending production migrations blindly; inspect and run only those required for deployment.
- When adding a migration, review and include its exact path in `deploy.config` `MIGRATION_PATHS` (or document an explicitly reviewed manual-only exception in `DeploymentConfigTest`). Run `php vendor/bin/phpunit tests/Unit/DeploymentConfigTest.php --fail-on-skipped` before handoff; allowlisting does not authorize production execution.

## Default local implementation authority

- A direct request to implement, fix, change, build, refactor, or continue authorizes the bounded local development loop needed to complete that request. This includes inspecting the relevant code, editing application code and tests, running focused tests, formatters, builds, route and Blade checks, local browser QA, and fixing failures caused by the change.
- Do not pause for repeated approval between normal local steps within the requested scope. Make reasonable implementation decisions, preserve unrelated worktree changes, and report material assumptions in the handoff.
- Requests to audit, investigate, diagnose, review, explain, or plan remain read-only unless the user also asks for implementation.
- Local implementation authority does not include unrelated cleanup, broad refactors, dependency changes, commits, pushes, pull requests, release preparation, deployment, production access or mutation, publication, outbound communication, or payment, credential, security, role, or production feature configuration.
- Ask before a broad or unusually expensive local check only when it is likely to disrupt the user's normal local work; otherwise run proportionate verification without another gate.

## Cape Tennis caretaker authority

- For recurring repository care, use the project skill at `.codex/skills/cape-tennis-engineering/SKILL.md` and the specification in `docs/caretaker/AGENT_SPEC.md`.
- A caretaker run may inspect the repository and run read-only diagnostics automatically. It does not make repairs unless the user separately asks to implement or fix them; that request authorizes bounded local edits and verification under the default local implementation authority above.
- Committing, pushing, opening pull requests, changing dependencies, and preparing a release require explicit approval.
- Deployment, production migrations or data changes, publication, outbound communication, and payment or security configuration always require a fresh explicit authorization.
- A daily check reports evidence and risks; it does not repair findings, mutate data, send mail, or deploy.

## Agent delegation

Capester is the user's single Cape Tennis engineering front door. Capester owns scope, coordination, verification, and the final user-facing result. For substantial work, Capester may coordinate bounded specialists from `.agents/skills/capester/references/agent-roster.md`; every specialist inherits the original task's authority limits.

Reuse live specialists within the same task. Across tasks, recreate roles from the repository skills rather than relying on hidden chat state. Only one agent may own edits to a file or feature boundary at a time; parallel work should normally be read-only, and stateful test or browser runs must use isolated databases and runtime paths or run serially.

- The primary agent remains accountable for scope, coordination, final verification, and the user-facing result.
- Use `ct_caretaker` for recurring read-only repository health checks and `ct_lead` for bounded investigation and work planning.
- Use `ct_developer` for one user-requested implementation scope at a time. The implementation request itself is sufficient approval for bounded local edits and verification. Do not run parallel write-heavy agents against overlapping files.
- After implementation, use `ct_quality` for independent verification. Add `ct_financial_security` whenever payment, wallet, refund, withdrawal, identity, authorization, secrets, or other sensitive state is involved.
- Use `ct_release_guardian` only after the user explicitly requests release preparation, commit, push, pull request, or deployment work.
- Parallel delegation is preferred for independent read-heavy exploration, test analysis, and review. Keep code ownership non-overlapping and preserve all unrelated worktree changes.

## Durable agent learning

Capester and its specialists should improve as work establishes new project knowledge. Record a learning only when it is verified, reusable beyond the current task, precisely scoped, and safe for a future agent to apply.

- This is a standing responsibility in future Cape Tennis chats. At task start, read relevant sections of `.agents/skills/capester/references/project-knowledge.md` and verify their owning sources. Before handoff, check whether the work established a reusable lesson, changed an earlier decision, or invalidated existing guidance.
- Every specialist returns knowledge candidates with scope, source/test evidence and any superseded guidance, or states that none were found. Capester owns reconciliation and the final knowledge update; specialists must not concurrently edit shared guidance.
- During authorized implementation, maintain the narrowest relevant guidance as part of the local development loop without asking again. Correct or replace outdated rules instead of appending conflicting advice; keep the shared knowledge map linked to detailed domain documentation. Explicit user decisions may be recorded as decisions, while proposals and unverified behavior remain clearly labelled.
- Read-only audits, caretaker runs and release-only assignments remain within their existing authority: report proposed knowledge changes to Capester without editing files unless documentation maintenance is authorized. Knowledge upkeep never authorizes application changes, broader access, production operations or external actions.
- Before completing implementation, Capester checks that applicable guidance and repair records agree with the verified outcome, and the independent reviewer checks material knowledge changes. Mention substantive updates in the handoff; when no reusable knowledge changed, do not manufacture a learning or add routine diary entries.

- For reusable repairs, consult `docs/assistant/repairs/README.md` and the repair catalogue before investigating. Verify each guide against current owning code before applying it.
- After verifying a reusable fix, update or add its catalogue record with symptoms, cause, scoped procedure, validation, source/test references, and assistant support status. A recorded procedure is not an executable assistant action; promote it only through reviewed application code and focused regression coverage. Previous repair or deployment approval never authorizes a new live action.

- Put broad product, authorization, and safety rules in `AGENTS.md`.
- Put agent workflow in the relevant skill and conditional technical procedures in skill references.
- Put executable product invariants in regression tests.
- Prefer updating an existing rule over duplicating it in another file.
- Never retain secrets, personal data, transient production values, guesses, incident-only workarounds, or exceptions that weaken a safeguard.
