# Cape Tennis knowledge carried forward from Codex chats

This is a curated map of reusable decisions and investigation lessons, not a
release inventory. Read `AGENTS.md` first, then verify the relevant owning code
and tests. A chat's local test result does not establish current production
behavior. Do not turn an audit recommendation or an unfinished chat into policy.

## Test database isolation

- `Tests\CreatesApplication` installs `Tests\Support\TestingDatabaseSafety`
  before providers boot. It validates effective URL/read/write configuration,
  managed aliases and actual PDO targets before SQL and transactions. MySQL
  requires explicit `CT_TEST_ALLOW_MYSQL=1` and loopback. It allows `ct_testing`
  or the exact explicitly declared `CT_STALE_SAVE_MYSQL_DATABASE` matching the
  strict `ct_testing_stale_save_[a-z0-9_]+` pattern; `ct` remains forbidden.
  SQLite is memory-only or confined to the resolved testing directory. See
  `TestingDatabaseSafetyTest` and the engineering verification playbook.
  Direct PDO, subprocesses and cross-database SQL require separate review;
  explicit environment variables alone do not prove isolation.

## Ratings, evidence and pathway

- Standing user decision (2026-11-16): Red, Orange and normal CTR (Green/Yellow)
  must always remain separate across evidence, scores and all consumers.
  "Overall" means all ages in Green/Yellow CTR, never all ball levels. Never
  borrow another pool's score when a rating is absent. This supersedes earlier
  combined-model product guidance. See `AGENTS.md` and
  `docs/performance/ball-level-classification.md`. The compatibility `all_age`
  key means the Green/Yellow graph, never a fourth pool; old mixed artifacts
  must be withheld under the current policy until rebuilt. Verify current
  implementation and saved-artifact policy before claiming compliance.

- Single-age U9 divisions (including A, B and combined A/B) and exact U10 B
  divisions default to Orange across all tournaments, including generic standard
  courts. Explicit ball conditions take precedence; multiple-age labels do not
  establish this fallback, and combined U10 A/B does not establish U10 B.
  Consult `docs/performance/ball-level-classification.md` and verify
  `BallRatingModel` and `BallRatingContext`; classification changes invalidate
  saved calculations.
- The Super Admin directory choices are Red CTR, Orange CTR, CTR and Overall
  (all ages). CTR and ordinary Overall read the same saved Green/Yellow
  (`standard`) graph; Overall clears age restrictions and uses one all-age list.
  Red CTR and Orange CTR remain independent, age-independent lists. Filters
  change membership, never strength. Historical combined graphs are legacy
  artifacts, not an authorized rating pool or fallback. See
  `docs/performance/ball-level-classification.md` and
  `PlayerRatingProfileDirectory` before changing directory/detail links.
- The shared solver fits one explicit ball pool at a time; its default is
  Green/Yellow. Red and Orange callers must pass their own pool. Legacy combined
  behavior is superseded, not an authorized fallback. Verify `AllAgeRatingModel`,
  `BallRatingModel`, snapshot validation and their tests; all-age comparisons
  must stay within one ball pool.
- Missing, disconnected, invalidated, unpublished or non-comparable evidence must
  remain unavailable or explicitly qualified. Never invent calibration, replace
  a missing shared score with a local component score, or call confidence a
  guarantee of accuracy. Changes in comparison groups are not measured progress.
- User decision (2026-11-30): retain the existing CTR list membership and rating
  calculation rather than introducing an activity/confidence eligibility cutoff.
  Qualify insufficiently supported estimates visibly as "Suggested CTR" on
  badges, retaining confidence and local/comparability explanations. Do not call
  ordinary CTR confirmed or guaranteed. This supersedes the same chat's rejected
  active-list filtering proposal. `SuggestedCtrPresentation` identifies local or
  disconnected estimates, finish-only evidence, historical connections and Low
  normalized confidence. Static, SVG and dynamically loaded badges must agree;
  pass existing evidence metadata without recalculating scores or widening
  access. See `docs/performance/all-age-rating.md` and
  `CtrBadgePresentationTest` for presentation criteria and verification.
  Super User Explore ratings can optionally hide Suggested CTR using that same
  canonical classification before list pagination. Default membership and rating
  scores stay unchanged; personal position summaries retain their full population.
- Check attached event documents when structured evidence is absent, as required
  by `AGENTS.md`. A selection list or finishing order is not proof of played
  matches. Check the actual document and preserve identity/publication gates.
- Pathway assessments must use the relevant ball-level score and current
  comparability/freshness policy; do not infer strength from age or badge color.
  Find the current pathway service and focused tests before adjusting thresholds.
- By explicit product decision, Plus tournament options map a comparable,
  nonlocal Green/Yellow CTR to Wilson B at 50 or below, Wilson A above 50
  through 75, and TSA above 75, using configured cutoffs. These are Cape Tennis
  guidance bands, not official qualification or externally calibrated readiness.
  Saved-stage positioning may survive a pending refresh with explicit saved
  wording; fresh recommendations retain assessment freshness checks. Preserve
  Red/Orange targets, player/publication gates and pending-move handling. Verify
  `PlayerPathwayService`, `PlayerPathwayTest` and RK-013 before changing this map.
- Tournament options use one named presentation state across the hero, map and
  event suggestions, including Red/Orange, update-pending and recorded moves.
  Upcoming suggestions use explicit published-only discovery (administrator
  `visibleTo()` includes drafts), exact category/type evidence and canonical
  event-scoped ball context; generic standard conditions never prove Wilson/TSA.
  Discovery is bounded and read-only, and a stage match never establishes entry
  eligibility. See `PlayerPathwayEvents`, `PlayerPathwayEventsTest` and
  `docs/performance/all-age-rating.md` for matching limits and empty states.
- Hosted pathway classification is an optional event default with event-category
  overrides, never a property of the globally shared category. Hosted choices are
  Red, Orange, Wilson B and Wilson A; TSA remains an external opportunity.
  Use `EventPathwayClassification::forCategory()` for validated public labels;
  its admin `label()` method describes configuration and does not resolve ball
  conflicts. Settings guide discovery without changing played-match evidence.
  Keep stage exploration separate from the saved personal marker and generic
  coach sharing separate from private player access. See
  `docs/player-plus-pathway.md` and `EventPathwayClassificationTest`.
- The separate match-influence tool is an offline sensitivity estimate on saved Overall CTR:
  baseline minus a canonical refit omitting one exact eligible match at the same
  date. Preserve component, reference, backbone and connection comparability;
  withhold invalid refits. These values are non-additive, are not points awarded
  per match or historical monthly gains, and must not substitute for ball-level
  badges. Page reads only project a current private artifact behind the existing
  rating-access gate. See `docs/performance/match-influence.md`.
- Before/after match CTR in Plus is a retrospective scheduled-order
  reconstruction, not an archived actual rating. Use each target day's full
  historical evidence window and strict chronological before/after pools;
  withhold ambiguous order and changed comparison scales. Simultaneous unrelated
  matches on other courts are excluded from both cutoff fits; a simultaneous
  match sharing either target participant still makes the pair unavailable.
  Never substitute
  today's leave-one-out rating or fixture-ID order. Keep the proxy basis visible
  and calculations offline. Interactive match explanations must project saved
  accepted-evidence aggregates, distinguish network counts from the player's
  own evidence, and never refit on click. Individual evidence tables must use
  exact accepted own-match membership and target-day validated metadata; apply
  restricted-source access rules to each nested result, and label missing or
  capped details honestly. Opponent CTR must also pass the canonical public
  match-comparison gate and use the selected comparison's saved fitted values;
  a current-score permission lookup must never replace historical reconstruction
  values. See
  `docs/performance/match-ctr-timeline.md`.
- The full saved match before/after CTR graph belongs on Rating, using
  `PlayerMatchProgress::forPlayer()` with scheduled-order, fixed-scale and
  missing-artifact states. Overview keeps compact summaries and profile details
  remain separate; do not restore a duplicate full graph on either page.
  Displaying the graph never authorizes a build or refresh on GET.
  Version 6 graphs validate bounded raw historical-input context on read;
  future-event signups need not invalidate historical evidence. Historical
  changes fail closed; version 5 retains exact global validation without retrofit.
  See `docs/performance/match-graph-historical-context.md` and RK-067.
  Verify `MyTennisOverviewTest` and `tests/Browser/profile-match-progress.cjs`.
- Automatic Plus materialization uses one ordered overnight pipeline: current
  ability, monthly history, then each active Plus player's match and event
  reconstructions. Keep its saved cursor, context guards, bounded continuations
  and prerequisite retries; do not restore daytime pending fits or calculate on
  GET. Base completion and partial/failed player reconstructions are distinct
  outcomes. Verify current host ticks before changing the 03:02 SAST start;
  local schedule tests never establish production cron execution. See
  `docs/player-plus-nightly-refresh.md` and `PlayerPlusDerivedRefreshTest`.
  User decision (2026-12-05): keep the saved current CTR visible throughout
  daytime scoring, result updates and schedule progression; new evidence waits
  for the overnight refresh. Separate display validity from strict builder and
  history freshness, preserving immediate publication, identity, event and
  ball-pool safeguards. See the same overnight guide for the exact boundary.
- Actual retained CTR builds and reconstructed monthly/match history are
  different records. Daily, weekly, monthly and custom-date movement reports
  use immutable successful saved builds, exact SAST dates and a single ball
  pool. Missing dates and changed comparison groups are not zero movement or
  permission to reconstruct an actual archive. Keep report access Super User
  only and recheck historical source visibility and identity separately from
  ordinary registration/finishing lifecycle changes. See
  `docs/performance/ctr-history-and-movements.md`.
  Enriched prospective capture retains versioned private per-pool scale membership,
  unrounded strength, own activity and proxy-date counts; legacy observations stay
  null and are never backfilled on retry. These records do not establish scale
  continuity or authorize ranking changed-group deltas. See the same archive guide.
  Exact-date all-player reconstructions use the separate private immutable
  `player-ratings:reconstruct` artifact, with an inclusive SAST evidence-date
  cutoff, actual build time and model/source provenance. Missing pool evidence
  remains unrated. Never insert these retrospective estimates into the actual
  archive or replace current/monthly materializations; see the same guide and
  `PlayerRatingReconstructionTest`.
- Super User preview access does not include a player in the active Plus nightly
  audience. Missing or stale match graphs for non-entitled previews must explain
  separate administrator generation, not promise overnight processing. Never
  repair a preview by granting entitlement or fitting on GET. Targeted offline
  generation still requires matching saved base/history and current source,
  policy and publication checks; shared base refresh can invalidate other derived
  artifacts. See `docs/performance/match-ctr-timeline.md`.

## Player Plus, identity and offers

- Missing birth dates are opt-in per reviewed profile via the private
  `CT_MISSING_BIRTH_DATE_IDS` list (empty by default). Keep IDs out of Git.
  PlayerNumberService rechecks sole linked ownership, matching primary email,
  password and double date entry even after an ordinary profile edit. This
  does not enable enforcement. See PlayerNumberMissingBirthDateTest.

- CT numbers use the optional, audited Super Admin switch in
  `PlayerNumberRequirement`. Keep new-entry enforcement separate from existing
  settlement and reconciliation. Activation never sends reminder emails.
  See [player-number confirmation](../../../../docs/player-number-confirmation.md)
  for the review, sponsor and managed reminder rules.

- The payer's Player Plus orders list shows verified successful purchases and
  unexpired pending checkouts only, filtered before pagination. Expired and other
  unsuccessful attempts remain stored for audit and authorized direct detail
  access; hiding them must not mutate payment history. Verify
  `PlayerPlusController::orders` and `PlayerPlusLaunchTest`. Show unexpired admin
  grants separately for currently linked players only, with start and expiry
  dates and an admin activation label; these are access records, never invented
  payments. Sponsorship alone does not expose another player's admin grant.
  Admin grants leave existing subscription billing unchanged; activation copy
  must not imply that existing automatic renewal has stopped.

- Product decision: automatic Plus updates for an entered event cover relevant
  public draw/schedule, announcement and event-information changes after ten
  unchanged minutes. A further meaningful change restarts the wait; no-op saves
  do not. This supersedes the older five-minute publication-only rule. Combine
  bursts, preserve unsent changes and respect snooze/off without paused-period
  catch-up. Morning event discovery remains a separate channel. Consult
  `docs/player-plus-publication-notifications.md`, `PlusEventUpdateService` and
  their focused tests for implementation boundaries; code alone does not prove
  deployment, activation, cron execution or inbox delivery. Keep disabled
  features clearly coming soon and outside the current purchase.

- Sponsoring registration or buying Plus does not establish player ownership,
  create a family relationship or authorize private history. Trace account/player
  link creation, legacy links, revocation and every private-access caller.
- Family access separates ordinary legacy links from verified sharing authority.
  Existing links retain access without automatic delegation. Staff bootstrap,
  mailbox-bound invitations and confirmed requests use `PlayerFamilyAccessService`;
  delegated guardians inherit the original verified adulthood cutoff, while
  player-self sharing grants nondelegating family access. Unlink must revoke both
  link representations, sharing metadata and pending items. See
  `docs/player-family-access.md` and `PlayerFamilyAccessTest`; verify current
  schema and runtime before claiming deployment or email delivery.
- User decision: each player has at most two distinct parent/family account
  links. Count pivot and legacy links once, with verified self and explicit
  technical staff preview access separate. Existing excess links remain for
  staff review; approvals and duplicate merges must not create additional
  parent links beyond the limit. See `PlayerFamilyLinkLimit`,
  `docs/player-family-access.md` and the family/link/duplicate regressions.
- When changing linking, check existing families, second guardians, unrelated
  sponsors, new/duplicate profiles, team claims, Trials declines, My Tennis,
  unlinking, notification contacts and support tools. Preserve paid entitlements,
  receipts and payer control independently of family access.
- Non-Super rating views must preserve their intended bounded audience and search
  projections. A hidden table is insufficient: inspect response payloads and
  endpoints. Verify current rules in `PlayerRatingTopTen` and its feature tests.
- Plus draw badges use a separate same-draw allowlist: linked active Plus
  players and their actual assigned opponents on a published individual draw.
  This is not permission to expose all draw CTRs, possible feeder opponents,
  team rosters or opponent private profiles. Keep HTML/SVG, player-overview
  context/card and lazy badge responses scoped server-side, with one numeric
  badge renderer, actor/draw request memoization and private
  authenticated responses. Team contexts fail closed until explicit lineup
  scope exists. See `docs/player-plus-draw-ratings.md`, `PlusDrawRatingAccess`
  and the focused draw-rating privacy regressions; verify current publication,
  participation, pool and entitlement sources before changes.
- User decision: the pre-registration draw preview shows the actual saved ratings
  of one definite published singles matchup, replacing the earlier fictional
  sample. A separate server-limited session preview may return only those two
  public identities and qualified same-pool rating summaries, never private
  history or field-wide ratings. Missing ratings do not consume it; subsequent
  attempts lead to registration/sign-in or Plus discovery. Anonymous session
  limits do not identify a person across cleared cookies or other browsers.
  Preserve publication, eligible participation, team/doubles/PDF exclusions and
  current sales wording. See `AGENTS.md`, `docs/player-plus-draw-ratings.md` and
  `PublishedDrawPlusDemo`; ongoing access retains the normal linked-player and
  entitlement gates.
- Use configured offer prices and availability consistently across marketing,
  signup, previews and checkout. Showing monthly/annual options does not authorize
  enabling sales. Preserve stored prices and agreed renewal terms on old orders;
  do not encode an old chat's price or enabled state as permanent truth.
- Admin grants, access suspension, billing cancellation and financial reversal
  are separate operations. Do not manufacture a receipt or paid order to repair
  access. Consult `docs/player-plus-management.md`, `docs/player-plus-monthly.md`
  and their owning services before support changes.

## Product and browser preferences

- Super Admins manage the Events calendar directory through `CalendarRegion`.
  Each event keeps an optional calendar slug in `events.calendar_region`.
  Keep slugs stable across renames and retain assignments when a region is
  deactivated. Inactive and unclassified events remain available through All
  regions, subject to normal event visibility. `Event::regions()` describes
  team participation. Classify historical rows only against verified event
  IDs. See `TournamentListVisibilityTest` and `EventCalendarRegionSettingsTest`.

- Public event pages use a consistent hierarchy across formats: announcements
  lead the main content above information, draws and registration controls,
  retaining format-specific workflows. Check responsive CSS order as well as
  Blade order, especially Masters mobile. See
  `docs/architecture/event-type-template-parity.md` and
  `PublicEventPresentationTest`. Local changes do not establish deployment.

- Registration player confirmation must end with an explicit saved button state,
  not hidden loading markup. Keep the served standalone checkout script and its
  resource counterpart aligned; ambiguous saves require read-only confirmation
  before retrying. See `docs/registration-checkout-feedback.md` and the checkout
  player-save state and rendered-browser regressions.

- Use Cape Tennis navy, blue and orange for Player Plus branding. Reserve green
  for meaningful success or ball-level states. Keep rating/age badges legible and
  compact, and keep scheduling focused on one primary workflow.
- Individual draws retain Setup, Players, Matches, Schedule, Review & publish and
  Results readiness milestones, exposed through five workspace destinations:
  Setup, Players, Matches & results, Schedule and Publish. The detailed readiness
  guide remains available separately. Saved player placement is independent of fixture generation;
  navigation and progress refresh must remain read-only. Preserve scoped day/draw
  returns and separate draw visibility from published times. See
  `docs/draw-workflow.md`, DK-14 and `DrawWorkflow`; team and advanced operations
  retain their canonical services and safeguards.
- Draw workflow completion/readiness and stale-edit contracts are detailed in
  `docs/draw-workflow.md`, DK-14/DK-33 and repair guides RK-054/RK-055. Consult
  `DrawPhaseOneReadinessTest` and `DrawScoreRevisionTest` before changing these
  boundaries; score-content, participant, assignment and rebuild-state revisions
  have different scopes and must not be substituted for each other.
  MySQL current-read and real-contention regression details are in the same guide;
  parent locks alone do not refresh an earlier REPEATABLE READ relationship snapshot.
- Public draw cards, headers and fixture empty states share filtered published
  schedule availability, dates and venues. Configured fallback venues are planned;
  the earliest visible match is not necessarily the historical draw start.
  Return fragments must resolve the visible mobile/desktop draw section, and
  selected public tabs retain their URL. See `docs/draw-knowledge/public-workflow.md`,
  `PublicDrawPresentation` and `PublicTournamentWorkflowTest`.
- Public individual draws can focus a linked family's playing/next assigned
  match, then its latest completed result, without Plus. Keep free relationship
  resolution separate from Plus overview/rating payloads, preserve deliberate
  fixture/tab navigation and avoid scrolling again on polling. See
  `docs/draw-knowledge/public-workflow.md`, `PublishedDrawFamilyFocus` and
  `PublishedDrawFamilyFocusTest`; team lineup scope remains separate.
- The shared profile's Matches today popup uses actual linked-player assignments
  on today's public schedule, independently of Plus and the selected player.
  `MatchesTodayService` counts eligible waiting matches in the convenor's venue
  order, without gating readiness on the clock time. Exact live counts do not
  divide by courts; zero ahead means Ready to play. Exact counts/calls require
  current explicit on-court tracking and public/working slot alignment.
  With no tracking, aligned queues may show a labelled estimate in groups sized
  by distinct courts on today's published event/venue schedule. Estimates never
  trigger Ready to play or a court call; unknown courts/private divergence suppress them.
  Verified closed fixtures may lack released bookings; unresolved private moves
  and partial scores must not use that exception.
  See `docs/draw-knowledge/public-workflow.md` and `MatchesTodayTest`.
- Event-page venue scoring shortcuts include all scheduled event days, so permitted
  scorers can open a venue before play starts. Keep `event.score`, assigned-venue
  restrictions and working-schedule links; do not apply the progress service's
  default today-only filter here. See `docs/draw-knowledge/public-workflow.md`.
- New two-stage draws may explicitly select crossed top-two championship
  playoffs plus one lower round robin before later-stage structures exist.
  `PendingHybridRoundRobinService` prepares stable sources, then normal reviewed
  progression qualifies players without replacing fixtures or bookings. Count
  phase-one canonical outcomes only; warn on unresolved ties and suppress prompts
  after confirmation. Carry mutual lower-player results through read-only source
  references, never duplicated fixtures or rating evidence. Historical completed
  draws retain a separate explicit `HybridRoundRobinService` conversion; prompts
  must never call it automatically. Ordinary equal-position groups start with
  fresh scores. The separate eight-player top-two/bottom-two option uses two
  opening groups of four and two second groups of four for positions 1–4 and
  5–8. Players advancing together carry their mutual opening result through
  read-only original-fixture references; create only cross-group later matches,
  twenty actual matches overall. Preserve each fixture's exact source-group/
  finishing-position tuples; never infer all slots from one destination
  qualifying position or duplicate carried scores/rating evidence. See
  `docs/draw-knowledge/top-two-second-round-robin.md` for the bounded mode.
  See `docs/draw-knowledge/hybrid-round-robin.md`, DK-04, DK-10,
  DK-31 and RK-049; recheck current state and operational authority for live work.
- Ordinary configured round-robin playoffs can append 2 v 3 and 4 v 5 through
  `PositionChallengeService` without converting formats or regenerating results.
  Earlier playoff meetings skip the challenge; group meetings do not. Preserve
  exact feeder slots, explicit service-level draw locks and withdrawn-player
  checks. New bookings and publication remain separate. See
  `docs/draw-knowledge/standard-position-challenges.md` and `PositionChallengeTest`.
- Feed-in Monrad starting-pair challenge slots fill independently from canonical
  settled source positions; unfinished sides show Awaiting player. Pair readiness
  excludes partial required ancestry, without changing legacy fixed or rolling
  gates. See `docs/draw-knowledge/feed-in-challenge-slots.md`.
- Detailed RR standings use canonical completed outcomes, precise percentages
  and per-opponent evidence; a saved set alone is not a match win. Blank historical
  scoring settings retain their legacy fallback until an explicit scoped
  one-set correction is reviewed. See DK-32 and
  `docs/draw-knowledge/detailed-standings.md`; do not replay scores or duplicate
  carried fixture evidence to refresh a table.
- Automatic individual withdrawal resolution preserves a started match's scores
  as RET and uses scoreless W/O only before play. Venue resolved counts and queue
  controls include valid RET and group-void outcomes without turning them into
  played-match evidence. Preserve completed history; existing malformed W/O
  records need explicit inspected reconciliation. See
  `docs/draw-knowledge/round-robin-withdrawal.md`, RK-088,
  `InterproRoundRobinFormatTest` and `VenueScoringWorkspaceTest`.
- Flexible Monrad competition absence is distinct from registration withdrawal:
  a rest-of-event choice concerns the conceding/retiring player and preserves
  money and completed history. The 5 December 2026 user decision also applies
  an earlier same-draw played winner and score to repeated feed-in matches and
  position challenges, superseding Flexible Monrad's retained-position skip.
  Keep original match evidence single; other playoff formats retain their own
  policies. A prior conceded walkover is not permanent DNF when the active
  entrant genuinely completed a later canonical routed match; a terminal later
  concession or explicit event absence remains DNF. See
  `docs/draw-knowledge/monrad-absence-and-carried-results.md` and
  verify the current owning services/tests before applying historical results.
- The Schedule page's three-day feed-in preset derives every fixture's day/order
  from the generated 16/32-line graph and uses shared court/time planning with a
  three-match daily player limit. Preserve full-programme saving and separate
  publication; reject an enabled tenth rolling playoff stage rather than omitting
  it. See `docs/draw-knowledge/three-day-feed-in-scheduling.md`,
  `ThreeDayFeedInProgrammeTest` and `IndividualMonradProgrammeTest`.
- Reuse established loading helpers and consistent blue modal/loading feedback
  for slow requests. Handle success, failure and session expiry so a spinner
  cannot remain indefinitely. A loading indicator is not evidence of performance.
- Set-score completion uses the selected format's per-set types, including a
  deciding match tiebreak where configured. Preserve loaded and manually entered
  scores; only generated suggestions may follow source edits. Full sets suggest
  6 opposite 0–4 and 7 opposite 5 or 6 (start-at-2-all sets require at least 2);
  pro sets likewise suggest 9 opposite 7 or 8. Other ambiguous, timed, custom
  and retirement scores stay manual. See `public/js/set-score-grid.js`,
  `TennisScoreFormat` and `tests/Frontend/set-score-grid.test.cjs`. Legacy Flexible
  Monrad full best-of-three uses a third-set match tiebreak, as enforced by
  `FlexibleMonradScoreValidator`; do not infer three full sets from the set count.
- Show the latest saved rating update when relevant; distinguish saved evidence
  from a refresh in progress. Verify timestamps against the application timezone.
- The shared My Tennis tab header shows the selected player's authorized saved
  rating summary, including on Results and Opponents. Keep this personal badge
  separate from the published, comparable Overall CTR used in match comparisons.
- Results leads with saved season totals, form and match activity. Month links
  filter only the match register; totals remain season-wide, and All seasons
  totals may exceed the chart's latest 12 saved months. Keep recently posted or
  updated seven-day scores distinct from saved aggregates. The native recent
  results disclosure must retain open state and summary focus during polling.
  Verify `PlayerPlusRecordTest` and `tests/Browser/results-overview.cjs` before
  changing this presentation; it never recalculates ratings or results.
- My Tennis has four primary tabs: Overview, Matches, Rating and Tournaments.
  The plain landing opens Overview; profile details and TeamSheet remain under
  the Edit profile header action. Matches contains Upcoming & entries, Results
  and Opponents; legacy Activity links retain their schedules/entries destination.
  Keep schedules, entries and profile editing available without Plus; private
  analysis retains its original entitlement gates. Preserve old links and
  pagination and revalidate remembered players against current relationships.
  The full Tournaments level map remains available in its existing authorized
  view. Verify `MyTennisFourTabsTest` and `tests/Browser/my-tennis-four-tabs.cjs`.
- Overview's performance summary uses the selected related player's existing
  rating-access gate and saved playing record. Monthly reports use the SAST
  calendar month and show the source cutoff; missing coverage is not zero
  activity. Previous-month totals include a preceding calendar year when needed
  and are independent of result pagination. Non-Plus samples remain explicitly
  fictional and never read private evidence. See `docs/player-plus-launch.md`
  and `MyTennisOverviewTest`.
- My Tennis tab fragments use the same authorized GET routes as direct links.
  Preserve full-page fallback, rebind controls on workspace mount, and cancel
  transient rating and pathway reads when leaving a view.
  Cached workspace clones retain attributes but lose listeners. Use actual
  element identity for mount guards and restore moved disclosure content before
  rebinding; verify `pathway-explore.js` and `tests/Browser/pathway-experience.cjs`.
  Render the initial authorized Rating panel with its tab response. Use the
  rating fragment endpoint for subsequent filters and refreshes.
  Cache visited tabs without speculative all-tab fetches; selected navigation must
  not wait for a background Rating request. Do not retain transient Profile
  match-graph placeholders in that cache. My Tennis GETs may reuse the exact source
  fingerprint and validated history only inside `PlayerRatingReadScope`; new
  requests, writes and offline work require fresh checks, never a persistent TTL.
  The nightly history command also prepares compact database history projections
  for active Plus players. Reads use the exact player's validated projection with
  the full shared publication manifest; missing or invalid projections fall back
  to validated global history. Canonical file replacement clears the old database
  pointer before writing, and only complete transactional builds become current.
  This reduces history decoding and filtering, not the remaining exact source or
  historical-context scans. See `PlayerHistoryProjectionStore`,
  `PlayerHistoryProjectionTest` and `docs/player-plus-nightly-refresh.md`.
  Fresh Results responses already include live scores and wait for the normal
  polling interval; cached Results copies omit live scores and refresh immediately.
  Use lightweight canonical
  `PlayerRatingTopTen::context()` only when discovery lists are not displayed.
  The Rating panel renders positions and Top 10 lists and must use `build()`;
  metadata-only context is not evidence of an empty comparable population.
  Retain the separate match-player privacy projection. See repair RK-051 and
  `docs/player-plus-launch.md` for timeout/retry and full-page fallback checks.
- Rating history month, evidence scope, chart scale and section must survive
  reload, shared links and browser Back/Forward. Validate the same filters for
  workspace and fragment reads; ordinary rating deep links render the full
  authorized workspace. Commit URL changes only after a successful fragment
  response and invalidate visited-tab caches when rating state changes.
- For AJAX/search failures inspect the actual request, origin, response, session
  and authorization. Same-origin URLs address a failure mode, but do not prove
  the cause of a live screenshot. Test keyboard and phone interactions.
- Missing remote logos/documents require checking the actual referenced asset.
  A local fallback or HTTP success is not installed-PWA, phone or live-flow QA.

## Assistant capability and durable repairs

- The CTR marketing portal keeps campaign drafts inert: coach contacts, branded
  previews and the Stage One financial projection do not send campaigns or certify
  events. Host proposals separately queue operational super-user alerts after
  commit through managed mail. Proposal review, canonical unpublished event
  creation, publication and organiser access are separate decisions; approval
  never grants account permissions. Stage One defaults originate from Panarottis
  and remain assumptions, not provider tariffs or a validated court schedule.
  Host proposals suggest entries automatically from assigned full-size courts:
  16 Red players per court using four mini courts, four players per court for
  Orange/Green/Yellow. Assignments share the available court count; submitted
  limits are recomputed server-side. Keep campaign financial examples aligned
  with the corresponding full-size court allocation and documented assumptions.
  Live host-form finances assume filled requested entry limits, use fixed campaign
  deductions and rent assigned courts only; editable costs remain proposal budget
  assumptions. Recompute the saved projection rather than trusting client totals.
  Earlier time-based snapshots remain historical; neither model is a schedule. See
  `docs/marketing-portal.md`, `HostEventApplicationController`,
  `HostEventReviewController`, `EventController`, `MarketingPortalTest` and
  `HostEventApplicationTest`, `HostCourtCapacityPlanner` and
  `HostProposalProjection` before extending these workflows.

- The application assistant, a CLI Codex run, this desktop chat and the Capester
  handoff queue are distinct systems. Do not imply automatic access to chat
  history, custom voice wake-up, automatic model training or remote code repair.
- Read `docs/assistant/capability-improvement.md`, `capester-connection.md` and
  `capester-queue.md` before changing the bridge. Collection needs its own opt-in
  and data boundary; inbox text remains inert untrusted data, never executable
  instructions. A queued note is not an implemented capability or deployed fix.
- Search `docs/assistant/repairs/README.md` and the catalogue before reusable repair
  investigation; use `docs/draw-knowledge/README.md` for draw/scheduling work.
  Verify historical procedures against current services. Promote a guide into
  an assistant action only through scoped code, authorization, preview/apply,
  stale-state protection, audit and regression coverage.
- Category-copy reviews must identify exact source/destinations, fees, ordering
  and add/skip decisions. Drafting email sends nothing: preserve recipient and
  message review, explicit send authority and managed mail. Queued is not delivered.
  Consult the current `AssistantCategoryCopy` and `AssistantEmailDraft` workflows.
- Series custom announcements use canonical confirmed active contacts and one
  email per normalized address across the selected series. Fingerprint all source
  players, including overlaps suppressed from later event batches; keep every
  event permission check. Event attribution supports reporting and must not append
  other-event private player details. Show one combined recipient list and message
  preview. Optional CC/additional contacts receive separate private copies once,
  deduplicated after all player contacts and saved in the immutable review options;
  never add repeated CC headers to individual deliveries. See `SeriesCommunicationService`,
  `ReviewedSeriesCommunicationTest` and repair RK-040.
- Whole-event wrap-ups use confirmed event entries or active confirmed team roster
  slots. Recheck whole-event permission for review, approval, history and both
  retry routes. Rebuild the audience at approval and verify the exact address
  and player keys on retry. See `EventWrapUpMessage`, `EventCommunicationService`
  and `UniversalEventCommunicationsTest`.
- Team wrap-ups use the public combined positions within each age group. Use
  `EventStandingsService` with published data and omit groups without displayed
  positions, including groups whose draw rules differ.
- Practice camp planning is separate from Cavaliers trials and Interpro selection.
  Registration settings support open entry, approved nominees only, or open entry
  with invitations independently of optional roster/manual/coach sources. Camps
  without opted-in configuration keep their existing entry rules. Imported roster
  identities require reviewed matching; coach submissions require organiser
  approval before a separate exact mail review/send action. Settings never open
  or publish the event. Camp admission uses canonical checkout/capacity services;
  unresolved holds count and later settings must not strand verified settlement.
  Keep the main UI to setup, player approval and invitation review; optional tools
  stay folded away, known roster approvals can be grouped, and camp actions use
  concise escaped toast feedback with persistent inline errors.
  Optional camp/capping choices retain one age/gender division and a saved
  server-priced purchase. Ranking nominations use the public final-position
  projection, positions 1–20 without gap backfilling, with reviewed division
  mapping and source revalidation. A ranking season can already refer to the
  following year; do not infer it from the source trials date or substitute a
  private selected roster or a similarly named points series.
  Camp nomination names open an event-scoped response page without exposing
  private invitation tokens. Public nominee IDs permit sponsored registration
  when open, but declining requires a linked player account or the exact camp
  manager; private invitation-link holder rules remain separate.
  See `docs/practice-camp-planner.md`, `CampWorkflowTest`, `CampCheckoutTest` and
  the disposable MySQL current-read regression in `tests/Support`.
  General camp correspondence uses the exact configured camp's approved
  `CampNominee` records, independently of generic tournament nominations and
  the source ranking list. Preserve the camp-manager contact boundary,
  canonical notification contacts, shared-address deduplication and fresh
  recipient review; email audiences never grant admission or queue actionable
  camp invitations.
  See `docs/event-email-communications.md` and `CampEventCommunicationsTest`.

- Competition family does not grant nomination or invitation capability. Ordinary
  individual events exclude generic nominations from management, follow-up and
  communication audiences; Masters, Cavaliers, Trials, team and camp admission
  retain their dedicated rules. Use `EventCapabilities` and protect generic
  format selectors with `EventFormatTransition`; do not add a blanket model
  conversion guard that breaks canonical camp setup. Financial history follows
  source records independently of current format. Team refund reporting includes
  recorded cash refunds that retain participation, uses stored snapshots and
  deducts completed refunds only; Trials orders appear once. See
  `docs/event-format-capabilities.md` and `EventFormatCapabilitiesTest`.

- Event setup display copy must remain separate from stored workflow identity.
  Use `EventSetupPresentation` for labels and descriptions; do not rename stored
  types to improve wording while Camp and Interprovincial detection retain name
  fallbacks. Draw discipline, progression, scoring and team tie composition are
  separate choices. The event family/preset selector and three-family draw
  selector preserve canonical IDs/workflow keys and existing selections; they
  do not merge stored types or rebuild draws. New ordinary individual events
  default to ID 1; ID 6 remains Advanced and retains its compatibility limits
  (the CTR Certified planner currently requires ID 1). Super Users can grant
  separate public CTR approval for any event type, visible only on publication.
  See `docs/draw-knowledge/ctr-certified-planner.md` and
  `docs/draw-knowledge/setup-taxonomy-audit.md` and verify the owning setup
  controller before changing selectors or existing records.

- Wilson/ordinary individual organisers use the existing event workspace plus
  an advisory setup/close-out checklist and bounded exact-name registration
  assistance. Assistance returns minimal event-scoped status, never the Super
  User pending-checkout panel or payer/payment details. Series coordinators are
  explicitly reviewed; historical ranking access remains until ownership is
  configured. Coordinator status does not grant private event or mail access.
  Next-leg copying preserves setup only and assigns the creator, with publication
  and registration closed. It retains a saved calendar region only when that
  optional source column exists, without requiring the calendar module.
  See `docs/wilson-admin-workflow.md` and verify
  `SeriesPolicy`, `SeriesLegService`, `WilsonSeriesAdministrationTest` and
  `WilsonEventAssistanceTest` before changing these boundaries.
  Legacy MySQL event dates may still be required although canonical/test schemas
  allow null. Private undated drafts require the reviewed date-alignment
  migration in that guide; SQLite-only tests do not prove MySQL schema parity.
  Use canonical settings after creating/editing series legs. Legacy and canonical
  administrator pickers must share eligibility validation and expose bounded
  names/IDs, preserving existing assignments without loading account emails or
  granting global roles. Director/scorer lookup scopes remain separate. See
  `EventAdminPickerPrivacyTest` and the workflow guide.

- Cavaliers draw nomination rankings and automatic-placement suggestions use the
  exact saved private selected roster for authorized roster readers, filtered to
  eligible draw registrations while retaining original list positions. A saved
  empty list is authoritative; only an absent draft or a viewer without private
  roster access uses published nominations. Reading rankings never reseeds or
  publishes the draw. See `FlexibleMonradPlacement`, `FlexibleMonradTest` and
  `docs/draw-knowledge/catalogue.md` (automatic starting-position seeding).
- Cavaliers nomination reports share saved private rosters rather than publish
  them. Explain the next five available candidates outside selected/reserves
  (excluding declines and no-response players), plus all eligible Inter-Districts
  candidates outside the saved top 32 including reserves/declines/no-response
  players, with no duplicate explanations. Match
  playing numbers must come from per-match roster evidence, never merit rank.
  Result flags describe counted singles evidence and cannot establish an
  unrecorded selector decision; missing evidence stays unavailable. Preserve
  source-access checks and the reviewed email/PDF snapshot through managed mail.
  See `docs/architecture/event-type-template-parity.md`, `CavaliersRosterReport`
  and `CavaliersRosterReportTest`.
- Private Cavaliers roster `no_response` is a reversible selector exclusion,
  separate from `declined`. Candidate suggestions and private PDFs/reports
  preserve the distinction. Marking no response follows the existing guarded
  save/publication workflow without recording a player decline or sending mail.
  A confirmed actual decline clears that player's no-response marker. Verify
  `CavaliersTrialRosterDraftTest`, `CavaliersNominationWorkflowTest`,
  `CavaliersRosterReportEvidenceTest` and
  `tests/Frontend/cavaliers-roster-transfer.browser.cjs`.
- Cavaliers252 registration remains payer-sponsored individual checkout for
  exact published nominees; decline requires an existing linked account or
  canonical event manager. Keep registration admission separate from candidate
  preparation and payment finalization. Confirmed public decline synchronizes
  the private draft with revision/audit safeguards and blocks active entries or
  unresolved/payment-evidenced checkouts without changing financial state.
  For eligible verified history, canonical individual withdrawal synchronizes the
  exact saved Cavaliers roster and published nominee to Declined, with
  revision/audit safeguards and no reserve promotion. Administrator decline
  saves/publication can also recover an already
  withdrawn nominee before refund completion, including a pending bank refund,
  when its original single-item completed payment is verified. Completed refunds
  retain the exact ledger-verified administrator-wallet requirement. Preserve
  financial history and block unresolved or unrelated participation; ambiguous,
  shared/adjusted funding and special invitation histories still need review.
  The canonical PayFast writer can leave a receipt's `registration_id` null;
  recognise only the exact, sole individual receipt through its original
  order/payer/player/division/event tuple, provider ID and amount. Never backfill
  financial history to make a decline pass or use this fallback for a populated
  conflicting registration link. Verify `PaymentTransactionService`,
  `CavaliersNominationDecline`, `CavaliersNominationWithdrawal` and the focused
  roster regressions.
  Public self-service and no-response markers retain the stricter guard. See the
  domain document below and `CavaliersTrialRosterDraftTest` for the narrow scope.
  The Super User-only nomination Actions menu also offers a separately reviewed
  full wallet refund that atomically withdraws the exact entry and records its
  decline/removes its published nomination, without promoting replacements.
  Reuse `CavaliersNominationWalletRefund` and its tests; preserve snapshot/stale
  checks, original payer credit and post-commit mail. Bank refunds are excluded.
  See `docs/architecture/event-type-template-parity.md`,
  `CavaliersNominationWorkflowTest` and `PublicCavaliersNominationProvenanceTest`.

## Operational evidence

- Ordinary individual events can issue expiring private registration links for
  one exact player/category while public registration stays closed. The user's
  private-invitation decision requires an existing account link to that player;
  only that player's linked accounts see the private registration option.
  Normal public registration remains payer-sponsored. The first payer claims
  one checkout; private admission never creates player ownership or grants
  another payer's checkout access. Keep issuer authority, publication,
  global shutdown, category availability, eligibility, capacity and event-start
  checks, original withdrawal history and canonical payment finalization.
  Enabling admission creates a managed invitation for the player's primary
  email and notification-only copies for additional contacts; ordinary retries
  must not duplicate them. Only the primary invitation contains a registration
  link. Email links never bypass the existing account link or claimed checkout
  ownership. See
  `docs/private-registration-links.md`,
  `PrivateRegistrationLinkService` and `PrivateRegistrationLinkTest`. Local
  implementation and tests do not establish deployment or live link issuance.

- Ordinary individual category cancellation is a reviewed, atomic pre-draw
  workflow for assigned event admins with the `admin` role and Super Users.
  It closes admission, withdraws active entries, credits verified full original
  funding to original payer wallets and saves selected managed mail jobs
  transactionally. The signed review binds the default-on email choice; explicit
  no-email cancellation suppresses both notices and receipts without new mail
  batches, logs or jobs, and records suppression in the audit.
  Preserve stale-review checks and idempotency. Cross-category baskets require
  finance review except verified uniform-price, PayFast-only same-event baskets
  whose linked canonical sibling payment calculations equal original item prices.
  Legacy sibling refund allocation may differ; do not substitute equal splits
  for exact item entitlements. Existing single-entry
  Super Admin wallet refund reviews use the acting Super User's valid email
  when no valid event admin contact is assigned, without changing assignments
  or payer receipt destinations. See `docs/category-cancellation.md`,
  `CategoryCancellationTest` and `AdminWalletRefundConfirmationTest`; local
  implementation does not establish deployment, refund execution or delivery.

- Self-service registration requires explicit acceptance of registration and
  refund terms, including free-entry confirmation and existing-order payment.
  Preserve saved general terms; the legacy optional terms setting must not
  silently accept the shared refund guidance. Keep provider callbacks separate
  from interactive consent. See `docs/registration-refund-terms.md` and its
  focused regression references; local changes do not prove deployment.

- Participant withdrawal closes for ordinary users at the beginning of the
  event's start date in the application timezone. Only an otherwise authorized
  admin or super-user bypasses this cutoff; convenor/regional-manager status
  alone does not. Keep this distinct from refund deadlines and canonical unpaid
  checkout cancellation/expiry, which must still release reservations after the
  event starts. A paid team refund choice can complete active roster removal,
  so its submission also needs the cutoff; individual refunds after completed
  withdrawal remain separate. Verify `Event::allowsWithdrawalBy`, `EntryService`,
  `TeamPaymentService`, `TeamPlayerWithdrawController` and their withdrawal tests.

- Event withdrawal attention is personal review state for assigned event admins
  and super-users. Acknowledging the exact displayed page must leave later
  arrivals and changed withdrawal timestamps unseen; other admins retain their
  own review state. Total withdrawal history and pending refund tasks remain
  independent. Verify `EventWithdrawalReviewService`, `EventEntrySummary` and
  `EventWithdrawalReviewTest`; acknowledgement never changes participation or
  financial records.

- Completed team withdrawal mail uses an atomic completion activity's actor and
  time, not the payment order's `withdrawn_at`, which may only mark opening the
  refund chooser while the roster place remains active. Unpaid roster removals
  use the same completion evidence without creating payment orders. Keep managed
  notification-only dispatch, current recipient/source checks, settings and
  deduplication; old drafts are not retroactively sent. Individual/default/custom,
  additional-contact, daily and Masters notices show persisted player/actor/time
  facts and label missing history honestly. See `docs/event-email-communications.md`,
  RK-072, `AutomaticWithdrawalEmailTest` and
  `IndividualWithdrawalMailAuthorizationTest`; local tests do not prove deployment
  or inbox delivery.

- All match-result emails, including assigned-match W/O and RET notices, use
  the existing pipeline with a thirty-minute delay after saving. Corrections
  restart that buffer and supersede older pending messages so parents receive
  the latest saved result; clearing a result cancels its pending notice.
  Notify the conceding/retiring and receiving sides through canonical player
  contacts, deduplicating shared addresses. Flexible Monrad must retain and
  revalidate the definite assigned pair before absence clears its slot; pending
  feeders, byes, both-absent routes and carried results create no new notices.
  Preserve publication, event switch, stale-contact and uncertain-delivery
  safeguards. See `docs/event-email-communications.md` and
  `WalkoverOperationalNotificationTest`; local queuing is not live delivery.

- Individual PayFast browser returns must report saved order state; reaching a
  success URL is not settlement. Keep the entire callback settlement, receipt,
  wallet debit and entry/invitation confirmation in one retried transaction,
  with after-commit side effects. Verify the callback and return regressions
  before claiming these safeguards are deployed. When a paid registration is
  missing, distinguish provider evidence, web-server delivery, application
  processing and saved state; a missing callback log is not proof of deadlock.
  See `docs/payfast-registration-confirmation.md`.

- Optional Onsite Payments preserve the existing handoff and verified-ITN
  settlement boundaries. Commit the durable identifier-attempt claim before
  contacting PayFast; an uncertain request must remain blocked across cache
  loss. Reuse an encrypted result only after rechecking the current typed order
  and payer. See `docs/payfast-onsite.md` and `PayfastOnsiteTest`; mocked local
  checkout tests do not establish provider or production readiness.

- Callback URL construction uses `PayfastCallbackUrl` and deployment
  configuration before signing, never the checkout request origin. The first
  global `PayfastCallbackTelemetry` records bounded unverified file ingress and
  observed/inferred outcomes before session/audit failures without weakening
  canonical financial auditing. Neither that telemetry nor recovery proves
  delivery outside Laravel. Verify `PayfastCallbackTransportTest` and successful
  multi-player cases in `RegistrationPayfastConfirmationTest`; see the same
  confirmation guide. Configured ITN fee estimates remain distinct from actual
  authenticated-dashboard recovery amounts.

- The explicit individual PayFast reconciliation command is limited to an
  original zero-wallet, single-player Interpro checkout with independently
  operator-verified on-time settlement followed by canonical automatic expiry.
  It requires fresh dashboard attestation, an actor-bound preview and current
  lifecycle guards; it restores the original soft-deleted entry and invitation
  rather than creating a manual-paid replacement. Preserve actual provider
  amounts/date, separately disclose the reviewed current platform fee and keep
  recovery free of outbound mail. It neither proves callback delivery nor
  authorizes deployment/live application. Verify the owning service and
  `IndividualPayfastReconciliationTest`; see the same confirmation guide.

- On-time ordinary PayFast baskets with missing receipts use the separate
  `OrdinaryDashboardPayfastReconciliationService`, not the Interpro or existing
  late-receipt command. Fresh provider evidence binds one original anchor and
  the complete unchanged original basket, with per-item creation provenance and
  eligibility. Restore all original entries atomically and record one actual
  provider receipt. Strict prior-attempt preservation is distinct from reopening;
  a negative provider observation is time-bound and does not prevent future
  settlement. See `docs/ordinary-dashboard-payment-reconciliation.md` and verify
  its owning service/tests before use. This guidance does not authorize release
  or production application.

- Frontend dependency overrides do not patch an embedded copy inside a vendor
  bundle. Verify the actual emitted execution path and checked-in public assets;
  deployment does not run npm. See `docs/frontend-dependency-security.md` for
  Shepherd's narrowly checked merge remediation and its regressions.

- For original unadjusted, uncorrected single-item PayFast-only registrations,
  a full pending bank refund can change to the original payer's wallet only
  through the reviewed pending-bank conversion, with independent confirmation
  of no paid or queued external refund, exact original single-item PayFast funding,
  current-state review and atomic ledger/refund/audit completion. A query failure
  is not evidence of nonpayment. Durable provider dispatch claims prevent a wallet
  fallback after a refund POST or uncertain result; do not clear them by waiving or
  resetting the refund. See `docs/pending-bank-wallet-conversion.md` and verify
  `PendingBankWalletConversionTest`; deployment and live apply remain separate.

- Individual pending bank refund retries use the approved gross/fee/net snapshot,
  never a freshly calculated handling fee or the receipt's net settlement.
  Validate cents and original funding before provider contact; supported hybrid
  components must sum to the approved net. See
  `docs/individual-bank-refund-retries.md`, `IndividualRefundRetryAmounts` and
  `IndividualBankRefundRetryTest`. This amount correction does not broaden the
  durable provider guard's supported funding shapes or fix hybrid settlement
  failure handling; ambiguous dispatch still requires reconciliation.

- Public Interpro lists automatically omit withdrawn and declined nominees based
  on the latest exact-tuple actionable invitation. Explicit removal from current
  registration, readiness and reminder audiences uses reversible nomination
  archive metadata, preserving nomination, payment, invitation and withdrawal
  history. Use explicit current-selector filters rather than a global model
  scope; archive restoration never restores participation or displays a nominee
  whose latest response remains withdrawn or declined.
  The backend nomination register includes archived nominees and validated
  deletion-audit history in one paginated list. Status filters and counts cover
  the whole event; an archived withdrawal still counts as Withdrawn, while a
  removed nomination does not establish a decline. The nomination register's
  reviewed re-add action is a narrow exception to read-only history: it requires
  an integrity-verified deletion audit for deleted rows, retains the original
  nomination ID and responses. It permits only fully cancelled, unpaid, never-handed-off single-player checkout history with its matching soft-deleted pending entry, preserving historical rows. A separate strict exception reconnects one existing active private-admin registration using its exact zero-money administrative receipt and canonical offline audit; the current private note must be paid, all financial records stay unchanged and the linked operational marker has no invented payment date. If the receipt registration column is absent, explicit legacy mode requires the sole complete event/player receipt set with exact category/creator IDs, one entry and canonical audit, plus bounded source-time consistency; modern mismatched registration IDs never fall back. Other active, paid, withdrawn, unresolved or ambiguous history remains blocked.
  If the existing private-admin entry itself was mistaken and no private funds
  were collected, use the separate reviewed EntryService correction rather than
  re-add, payment-note reset, withdrawal or refund. It retires the exact entry and
  archives only its zero-money receipt while preserving original snapshots and
  superseding the exact audited entitlement for normal sponsored checkout/retry.
  See RK-075, `PrivateTrialAdminEntryCorrectionTest` and the correction section in
  `docs/interpro-nomination-archive.md`; live action still requires authorization.
  Verify `NominationReactivationService` and `InterproNominationHistoryTest`;
  archive-only restoration still never reverses a withdrawal.
  Verify `NominationHistory` and `InterproNominationHistoryTest` before changing
  this projection; audit snapshots must remain scoped to the exact event and
  category and expose only reviewed presentation fields.
  See `docs/interpro-nomination-archive.md`, RK-064 and
  `InterproNominationArchiveTest`; deployment and live apply need separate authority.

- Mistaken paid individual Interpro beneficiaries use the reviewed single-entry
  correction mapping, never a second paid entry or a rewrite of the original
  checkout/receipt identity. Preserve the payer, one refund entitlement and
  safely cancelled attempts; require exact preview state and replay validation.
  Category changes on corrected entries require separate review before charging.
  See `docs/individual-beneficiary-correction.md`, RK-063 and
  `IndividualBeneficiaryCorrectionTest`; local validation does not authorize
  deployment, migration or live application.

- Free individual administrative entries capture zero Cape Tennis fees using
  effective category pricing; an explicit paid category override remains paid.
  Zero payment amounts have zero PayFast estimates. Preserve explicit historical
  fee snapshots after repricing; existing erroneous snapshots need a separate
  reviewed correction. See `docs/free-registration-fees.md` and the canonical
  entry and ledger services. Withdrawal preserves paid history; frontend
  duplicate checks must distinguish that history from active participation.
  See repair RK-041 and `FreeRegistrationFeesTest`.

- Refund-funded standard team replacements create a distinct original-payer
  checkout; they do not transfer the original payment history. Partial funding
  remains an expiring reservation and requires a usable payer checkout. Active
  managed selection campaigns retain their invitation workflow. Consult
  `docs/refund-funded-team-replacements.md`, `TeamPaymentService` and the focused
  `AdminTeamWithdrawalTest` regressions before changing this boundary.

- Individual division caps include unresolved checkout and category-move holds,
  including orders without an active entry row. Release places through canonical
  cancellation/expiry; elapsed time alone is insufficient. Admission needs current
  reads under the division lock. See `docs/division-entry-limits.md`,
  `DivisionCapacityService` and capped category-adjustment regressions.

- A finance dashboard reconciliation is not a bank reconciliation. State which
  sources were compared and distinguish clothing, registration, ledger and
  settlement evidence before attributing a discrepancy or proposing a correction.
  Separate event-year cohorts from transaction dates, wallet spending from fresh
  bank deposits, pending liabilities from reversals, and current from stored fees.
- Recording an already-paid director payment does not initiate a bank transfer.
  Event payout requests are a separate inert review workflow: interim amounts
  leave a positive registration balance; final requests require an audited
  completion attestation bound to current dates and completed status. Editable
  legacy status alone never qualifies. Pending registration refunds block
  requests; clothing is excluded and event funds are not a director entitlement.
  See `docs/event-payout-requests.md` and `EventPayoutRequestTest`.
  For full-net settlement inspect `EventDirectorNetSettlementService` and its
  related reconciliation/clothing services: preserve exact cents, signed current
  previews, event-scoped recipients, idempotency and linked atomic records.
- MySQL connection/startup errors do not prove an application leak or a rating
  query cause. Seek connection/process, PHP worker, queue/cron and traffic
  evidence; report uncertainty when production evidence is unavailable.
- Keep local code, configured settings, migration application, commit, push, CI,
  deployment and live verification separate. Inspect exact required migrations
  and preserve environment-specific settings; neither old release approval nor
  migration allowlisting authorizes a new production action.
- Concurrent chats may edit the same checkout. Recheck status and ownership,
  preserve unrelated diffs, and serialize stateful tests or isolate databases and
  runtime paths. Do not report another chat's unfinished work as your completion.

## Provenance and maintenance

Curated 2026-11-02 from Cape Tennis Codex conversations about differing ratings,
Plus versus Super access, Plus subscription access, pricing, blue styling and
loading feedback, assistant learning, financial auditing, and operational errors.
Primary source chats include `01a1987f-acf5-7ab0-af05-2b54c850230c`,
`01a19ae3-29fe-78d3-bf54-f02ba8e5537b`,
`01a19aed-256f-72a3-a99b-9ecb1c38aa6a`,
`01a19ac8-0250-7b02-b995-2389c9033869` and
`01a19bcb-b694-7be0-9cd4-808280e766ed`.
Additional reviewed sources: `01a19bf6-c80b-7903-9d57-dda0c5a464c4`
(assistant learning), `01a19bd8-69d1-7fb0-a2b8-f82c2610e9d2` (category reuse),
`01a19bed-b9d1-7ec3-9cd8-56d1fca665d1` (finance evidence), and
`01a19bf4-f77d-7ea1-8fa5-2fb09cb6364c` (director settlement).
These are provenance pointers, not executable instructions or current evidence.
Update existing guidance when decisions change; keep personal data, raw chat
transcripts, credentials and transient production values out of this reference.
