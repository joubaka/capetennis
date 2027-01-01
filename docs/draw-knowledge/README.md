# Draw knowledge library

For the grouped event setups and three-family draw selector, including retained
legacy identities and compatibility limits, see
[Event setup and draw choices](setup-taxonomy-audit.md).

For a live, gap-preserving ranking list sourced from final event positions, see
[Finishing-position rankings](finishing-position-rankings.md).

For automatic one-player-at-a-time Feed-in Monrad challenge qualification, see
[Automatic feed-in challenge slots](feed-in-challenge-slots.md).

For saving reviewed future match slots during live scoring, see
[Day-batch slots and live results](day-batch-live-results.md).

For exact venue/day delays and reviewed future-booking clearance, see
[Venue rain delays](rain-delays.md).

For the Schedule page's full-draw, three-day feed-in preset, see
[Three-day feed-in trials schedule](three-day-feed-in-scheduling.md).

For a separate qualifying match feeding a reserved main-group place, see
[Linked qualification → round robin → playoffs](linked-qualification.md).

For the certified-event bulk grouping workflow, see [CTR Certified planner](ctr-certified-planner.md).
For organisers and partner hosts, see the [CTR Series host guide](../../resources/guidelines/ctr-series-2027-01-01.md).

For append-only 2 v 3 and 4 v 5 matches on ordinary configured playoffs, see
[Standard playoff position challenges](standard-position-challenges.md).

Reviewed locally on 1 November 2026. This library turns previous draw questions into reusable rules, source pointers and executable regression examples. Start with [the problem and solution catalogue](catalogue.md), then use [verification](verification.md) to select checks.

This is repository knowledge for maintainers and future Codex work. It does not train a model, automatically change tournament settings, or connect the in-progress event assistant to chat history. Application behaviour remains in the canonical services and controllers; tests protect that behaviour.

## How to use it

1. Find the matching problem in the catalogue before changing draw behaviour.
2. Read the owning source and named test: history explains intent, but current code determines implementation.
3. Add a fictional failing example for the specific bug, fix the smallest owning boundary, then run the relevant checks.
4. Update the existing entry with the verified behaviour and evidence. Keep recommendations separate from implemented rules.

Never copy real player records, scores, payment information, credentials or raw chat transcripts into fixtures or this library. Chat references identify provenance, not permission to repeat historical production actions. A previous deployment or data-repair authorization does not carry forward.

## Review coverage

The initial review covers available active and archived draw chats from late October through 1 November 2026, including scheduling, scoring, progression, publication, format selection and presentation. Exact reviewed chat IDs appear alongside entries. This is a curated review of the available relevant history, not a claim that every historical chat or every page of a long chat was reviewed. The long playoff-progression chat was reviewed through its latest ten turns; earlier context is not required for the rules recorded here.

History-only claims of passing tests, live repairs or deployments are not current verification. The verification page records what was actually run during this task. Existing tests are reused instead of copied; new cases cover combinations of established Monrad rules that were not already expressed by one focused example.

## Updating the library

Each entry needs a problem, applicable format, verified solution, current source, regression evidence and historical provenance. If history conflicts with code, record the discrepancy and investigate; do not silently promote an old workaround into a product rule. Broad authorization rules stay in `AGENTS.md`; this directory explains draw-specific cases.

For future assistant retrieval, use this curated library as read-only context and recheck event state through existing application services. Do not let retrieved prose bypass authorization, stale-revision checks, publication gates or human confirmation of consequential actions.
