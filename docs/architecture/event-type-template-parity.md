# Event type template parity

## Purpose

Use a shared event page structure without changing each event workflow's eligibility,
authorization, registration, financial, competition or publication rules. Introduce
shared components incrementally, beginning with Interpro. This document describes
the preservation contract; it is not evidence that every journey has been tested.

Event type database IDs, base families, workflow identities and public templates
are separate concepts. In particular, legacy Interpro (ID 13) and Interprovincial
Trials (`interprovincial-trials`) must not become interchangeable. A Trials event
can have a team base family and still requires its dedicated policy.

## Preservation matrix

| Source-supported type | Preserve during template changes | Existing regression anchors |
| --- | --- | --- |
| Individual (including legacy IDs 1/6) | Category selection, sponsored registration, payer-controlled checkout/withdrawal, published individual draws and results | `RegistrationTest`, `RegistrationWithdrawTest`, `EventPagePerformanceTest` |
| Team (including legacy IDs 3/7) | Regions, roster modes, selection/reserves, clothing, team ties, results and public schedule snapshots | `SelectedTeamReserveRegistrationTest`, `TeamEventAcceptanceWorkflowTest`, `PublicEventStandingsTest` |
| Interpro (legacy ID 13) | Region/team picker, mobile/desktop draws, venue and draw scoring, clothing orders, event documents, published fixture times | `EventPagePerformanceTest`, `InterproEventScoringControlsTest`, `InterproDrawGenerationPreservationTest` |
| Interprovincial Trials | Exact published nomination scope, sponsorship without player linking, payer ownership, protected checkout restart, linked-account decline, programme, final squad participation and private EFT proof | `InterprovincialTrialInvitationWorkflowTest`, `InterprovincialTrialPaymentLifecycleTest`, `TrialParticipationPaymentsTest`, `InterprovincialTrialBackendParityTest`, `InterprovincialTrialDrawBackendSecurityTest` |
| Masters | Qualification, ranking order, invitations/reserves, deadlines, payment ownership and results publication | `MastersQualificationReviewTest`, `MastersRegistrationBoundaryTest`, `MastersPaymentReconciliationTest`, `MastersEntriesAlignmentTest` |
| Cavaliers Trials (legacy ID 5) | Published category nominations and existing registration/draw behavior. The private category roster draft holds up to 32 selected players and five ordered reserves independently of published nominations. Event 252's U/13 Girls division (2157) has an approved limit of 33; other divisions retain 32. Both draft saving and publication enforce the division limit, and the editor receives the same server-defined limit. | `PublicEventPresentationTest`, `EventTypeRenderedJourneyTest`, `CavaliersTrialRosterDraftTest` |
| Parent–Child Doubles (legacy ID 9) | Existing pairing/registration behavior, information, documents and results | `PublicEventPresentationTest`; extend paired registration coverage before migrating its specialized sections |
| Camp | Recognised Camp family or exact legacy Camp with zero/missing family uses ordinary individual entry and payment. Optional camp workflow settings add independent entry methods, coach approval and reviewed invitations; unconfigured camps retain ordinary entry admission. Unknown types retain generic presentation. | `CampWorkflowTest`, `CampCheckoutTest`, resolver matrix |
| Overberg Trials view | Existing delegation to the default public template; do not assume a persisted workflow identity from the filename | Explicit template resolution/delegation coverage |

Step 1 of the Cavaliers roster draft previews published Inter-Districts
candidates for the configured trials event. Both source events use the prior
age group, such as U10 results for the U11 trial. Each division has separate settings
for candidate regions and regions whose matches are excluded. The preview uses
the Platteland ranking criteria and distinguishes published results from
roster-only evidence. Inter-Districts reserves follow its main players and
require management access to the Inter-Districts event. It flags any roster
position with zero wins and at least one loss in counted singles. The orange
flag applies when every counted win was against an opponent with zero counted
wins, including opponents outside the candidate pool. Step 2 uses
the authorized, active Platteland finalization, listing its ordered reserves
before unselected candidates in saved snapshot order. Inter-Districts takes
precedence when a player appears in both sources. The U13 Girls review also
offers finalized Platteland U12 Girls main players with no recorded
Inter-Districts participation as opt-in candidates for reviewers with access
to both sources. Decline status reflects the current managed invitation records.
Candidate review checks existing draft players when a draft is reopened.
Applying the bulk candidate review stages a private edit. The Reserves column
shows up to ten available candidates outside selected, reserves and declines in
the existing merit order. Its explicit Add to nominations/Add reserve buttons,
the equivalent player-search additions, and roster move/remove actions save the
full current private draft immediately through its revision-checked PUT. This
includes pending manual draft edits; new or moved players append to the chosen
list. Up/down, swap and undo-decline edits retain their explicit Save draft workflow.
Numbering and the next-ten pool update after a confirmed save, without a page
refresh. A rejected validation leaves the prior local draft and pending edits
intact. A stale revision or ambiguous network/server outcome requires reloading
the saved draft before another mutation; an error must not imply server rollback.
Removing a canonical candidate returns them to the merit pool, while removing a
manually searched player does not invent candidate eligibility or source rank.
See `CavaliersTrialRosterDraftTest` and the fictional actual-JS browser regression
`tests/Frontend/cavaliers-roster-transfer.browser.cjs` for persistence, ordering,
failure, capacity and publication-boundary coverage.
Staff marking a player declined immediately save the full draft and automatically
publish its selected list through the revision/fingerprint-checked endpoints.
New declines require the canonical participation check: active registrations or
unresolved/payment-evidenced checkouts require review without changing money or
entry state. If no selected players remain, the list is hidden instead. A failed
save prevents publication; a failed publication is reported separately from the
confirmed saved decline. Undo decline remains a private staged edit. Saving a draft
otherwise preserves the last public list. Manual publishing requires reviewing
the differences against the current nominations and applies the saved order.
Unpublishing hides the list and retains its nominations.
The public category-list wrapper is shared by ordinary individual and Cavaliers
event pages through `event.category-list`. Cavaliers nomination divisions become
native, initially collapsed disclosure lists when registration is closed
(event publication, canonical registration window and global registration switch);
open registration retains the expanded static list and existing actions. This
display predicate is independent of the admission helper's exact-event scope.
The entered-player sidebar uses the same collapsible category wrapper as the
ordinary individual page. Only wrappers change: original entry filters, counts,
ordering, publication and provenance gates remain owned by their existing flows.
See `PublicCavaliersNominationProvenanceTest` for open/closed categories,
heading-count privacy, ordering and unchanged saved records.

The registration-facing public Cavaliers nomination list displays unregistered
nominees first, followed by registered nominees highlighted in green. Within each
group, names sort by first name, then surname (case-insensitive), with nomination
ID as the final stable tie-break. Registered status uses the canonical paid active
entry lookup for that exact player and category. It is an unnumbered presentation only: retain saved
`roster_position`, private nomination/reserve order and backend publication-review
order. Keep the existing event-isolation and category-publication gates.
For configured Trials252, frontend region/source badges are visible only to
`admin` and `super-user`, and use only the exact
published Inter-Districts242 and Platteland241 source events, published owned
teams in the prior age/gender group, and exact linked player membership.
Inter-Districts requires canonical public main-roster membership. Platteland
also permits reserve membership for already published target nominees, because
its nominees include reserve and additional candidates. Project only region/source,
never a source selection role, rank or result. Private finalized candidate snapshots
never supply public provenance. When both sources contain a player, prefer the
Platteland originating region over Inter-Districts membership, which can be a
combined Platteland team. Use Inter-Districts when no qualifying Platteland
membership exists. Missing, unlinked or conflicting regions within the preferred
source produce no badge; never fall back to another source to mask a conflict.
Membership provenance is not proof of played matches or the selector's reason.

Configured Cavaliers252 uses the existing individual registration checkout,
not team-payment orders. Any otherwise eligible authenticated payer may sponsor
an exact currently published nominee while registration is open. The public
Register link prefills the server-resolved nominee and division; this neither
links the player to the payer nor bypasses profile/agreement gates. Registration
admission is rechecked under the division lock before creating checkout records.
Keep this registration-only gate out of candidate preparation and verified
payment finalization. A Registered marker means a paid/free active entry in that
exact division, excluding withdrawn/cancelled/deleted or unpaid records.

Logged-out visitors see a Decline link beside eligible public nominees; it
opens the authenticated decline route and preserves that destination through
sign-in. Showing the link does not authorize a decline.
Public nomination decline requires an already linked account or canonical event
manager, an open published/unlocked division and a saved private draft. Preview
is read-only; explicit confirmation is actor/session-bound and expires. Reject
active entries and every unresolved checkout, even after its clock expires, plus
wallet reservations/debits, PayFast handoff/settlement, EFT proof, receipts and
other payment evidence. Do not cancel, expire, refund or alter financial records
as part of a nomination decision. Under the same division lock, remove only the
reviewed published nominee, remove that player from draft selected/reserves, add
them once to declined, bump the draft revision and audit the actual actor. Lock
division before draft/nominees consistently with admin publication. Original-ID
replays are no-ops only for the recorded decline; stale saves or replays cannot
remove a fresh administrative republication. Never promote/publish a replacement
or send mail automatically. See `CavaliersNominationWorkflowTest` and
`PublicCavaliersNominationProvenanceTest` for admission, payer/identity, published
provenance and financial-state preservation evidence.

Administrator roster saves, publication and canonical withdrawal synchronization
have a narrow exception for a completed withdrawn entry before a refund, while a
bank refund is pending, or after a verified administrator wallet refund. Refund
completion does not establish withdrawal. The exact original
single-item completed order, player, division, payer and captured
amount must match; completed refunds additionally require matching refund amounts
and one matching `admin_full_refund` wallet credit. Original
payment receipts and wallet debits remain immutable historical evidence. Canonical
PayFast receipts may have a null `registration_id`; the payment writer records
the original order, payer, player, category and event in `custom_int1` through
`custom_int5`. The administrator-decline exception may recognise that shape only
for one unambiguous individual receipt with the exact original tuple, provider
ID and gross amount. A populated but mismatched registration link never falls
back, and no receipt is backfilled or rewritten. Active
entries, new or unresolved checkouts, inconsistent refunds, adjusted/shared funding,
unresolved EFT/manual/recovery evidence and unrelated payment evidence still
block the change. The exception applies only to recording a decline through the
authorized administrator roster workflow and canonical withdrawal synchronization,
not public self-service nomination decisions or no-response
markers. The guard and draft-save endpoint neither execute another refund nor
publish the saved draft. On the roster page, Mark declined saves the draft and
then calls the separate publication endpoint to synchronise the selected list;
that endpoint rechecks the same participation guard. See
`CavaliersTrialRosterDraftTest`.

Canonical individual self-service and administrator withdrawals synchronize this
exact Cavaliers nominee inside the withdrawal transaction through
`CavaliersNominationWithdrawal`. The division and draft are locked, the saved
selected/reserve/no-response place moves to declined, and only that player's
published nomination is removed. A fresh revision rejects stale open editors;
other pending draft edits are never published and reserves are never promoted.
The existing original single-item payment checks remain; competing checkouts,
ambiguous evidence and nominations belonging to the separate Interprovincial
invitation workflow leave the list for administrator review without undoing the
valid withdrawal. No draft means no synchronization. Completed bank/non-admin
wallet refunds, private-admin/no-order entries and adjusted/shared funding remain
outside this narrow history exception. Repeated synchronization is a no-op and
adds no refund, wallet credit or communication. Existing withdrawn nominees can
use administrator Mark declined; no bulk historical rewrite occurs on page load.

On the shared roster page, Super Users also have an orange-marked Full wallet
refund action for registered selected/reserve players. Its separate preview
shows the original payer, full amount, reason and confirmation email. The review
binds the actor, exact event/division/player/entry, saved draft, publication
fingerprint and canonical financial/mail snapshot. Confirmation composes the
existing administrator wallet refund with withdrawal, removal of only that
player's published nomination and movement to the saved Declined list in one
transaction. An unresolved competing participation record rolls everything back.
It never promotes a reserve or publishes other draft edits. Email is queued only
after successful completion; repeated confirmation cannot create another credit
or email. Unsaved roster edits must be saved or reloaded before using the action.
This action fixes the deduction at zero and does not offer bank refunds. See
`CavaliersNominationWalletRefundTest`.

The Cavaliers nomination report shares a private copy of saved divisions with
chosen existing accounts; it does not publish nominations or grant event access.
Its combined PDF lists selected players and up to five ordered reserves, followed
by brief explanations for the next five available candidates outside those
lists, in the existing candidate merit order, excluding declines. It also explains
all eligible Inter-Districts candidates outside the saved selected list, including
reserves and declines, without repeating players already in the next five.
This is the configured published regional-roster candidate pool, not proof of
every player's match participation; missing/excluded singles remain unavailable.
Each explanation separates counted wins and losses, recorded playing numbers,
and concise match outcomes. Saved reserve/decline status and source review order
are factual context, not an invented automatic top-32 cutoff. A candidate ahead
of saved selected players is flagged for selection review; unrecorded selector
reasons remain unrecorded. Playing numbers come only from each counted match's
`roster_rank` projected as `playing_number` (participant snapshot when available,
otherwise the ranking service's unambiguous source-roster resolution); aggregate candidate rank
or merit position must not fill missing match evidence.
An omitted player's result flags describe counted singles evidence, not proof of
the selector's individual decision. Missing evidence remains unavailable, and
starting credit must not be presented as a played win.

The PDF overview and division summaries count saved selected/reserve/declined
rows separately from unique explained candidates. The review-required count
covers explained candidates with an unrecorded selector reason or an explicit
review-order flag, excluding saved declines; it is not a count of incorrect
selections. Missing counted singles evidence remains distinct from zero wins.
Candidate match histories flow outside roster table rows so long evidence can
continue across pages without dropping matches.

`CavaliersRosterReport` preserves the preparing actor's source-access checks.
The email and PDF preview is bound to that actor's session and expires after
30 minutes. The subject, plain-text message, sender display name, configured
verified From identity and Reply-to address are editable before preview. Preserve
the existing `InvitationMailSecurity::allowedFromAddresses()` boundary; changing
a per-message sender does not change global mail configuration. Escape message
markup and preserve its line breaks. Edits invalidate the review, including edits
while a preview is being prepared. Sending compares every composition/sender
field with the exact reviewed snapshot, rechecks the saved report and recipient accounts, then uses
managed mail with an immutable signed attachment and duplicate protection.
Dispatch rechecks authorization and the report before transport. See
`CavaliersRosterReportTest` for preview, attachment, stale-state and audience
regressions. These are local implementation guarantees, not delivery evidence.

### Verified local inventory

A read-only check of the loopback MySQL `ct` database on 2026-10-25 found the
following stored identities. The effective template column reflects the current
resolver, including the approved 2026-11-20 Camp workflow change:

| ID | Stored name | Code | Base family value | Effective public template |
| --- | --- | --- | --- | --- |
| 1 | Individual | individual | 1 | individual |
| 2 | camp | null | 0 | individual |
| 3 | team event | team | 2 | team |
| 4 | High School Team | team | 2 | team |
| 5 | Cavaliers Trials | individual | 1 | cavaliers_trials |
| 6 | Individual Pdf | individual | 1 | individual |
| 7 | Platteland Primary Schools | team | 2 | team |
| 8 | Platteland High Schools | team | 2 | team |
| 9 | ParentChildDoubles | individual | 1 | parentChildDoubles |
| 12 | Interoro Trials | individual | 1 | default |
| 13 | Interpro Trials | interprovincial-trials | 1 | interprovincial-trials (legacy presentation accessor remains interpro) |
| 14 | Masters | masters | 1 | masters |

An existing event also references type 0 without a matching type record. Retain
the generic fallback. The repeated `individual` and `team` codes are existing
family labels, not unique workflow identifiers. Do not infer a Trials policy from
the name of type 12 or rewrite stored family values as part of presentation work.
The approved Camp workflow recognises the exact legacy Camp name with zero/null
family at runtime and uses ordinary individual registration; conflicting nonzero
families still win. Its new settings opt in separately. This local snapshot is
not a production inventory and does not authorise a stored type backfill.

## Shared template methodology

1. Resolve event family, workflow and presentation in one place, retaining legacy
   precedence and explicit compatibility mappings. Never infer permissions or
   payment routing from a template filename.
2. Keep the existing public page shell and dedicated workflow sections. Share
   information, announcements, document presentation, headers and navigation where
   their contracts match. Preserve section anchors, responsive ordering, form
   fields, route names and JavaScript hooks.
   Announcements are the first main-column content after the shared event header
   in every format, ahead of event information and draw shortcuts on desktop and
   mobile. Preserve the common announcement card, read tracking and empty state;
   Masters mobile CSS must retain this order when flattening its columns.
3. Match both document-route requirements (`auth` and `super-user|admin`) and the
   server-side `event.manage` ability when displaying document mutations.
   `User::is_admin()` returns a collection and is not a boolean check. A roleless
   event administrator/convenor must not receive controls that the route rejects.
   Upload/delete endpoints remain authoritative and event-scoped.
4. Retain canonical registration, payment, refund and withdrawal services. Do not
   move state mutations into templates or a presentation resolver.
5. Migrate one module at a time and verify both its enabled behavior and its hidden,
   forbidden, empty, unpublished and cross-event states.

## Verification gates

For team events, keep the public and private front-page standings routes separate.
While public standings are unpublished, the private link in Draws is available
to super users and active score keepers assigned to a named venue on that event.
The private route enforces the same access and uses the published draws and ties
across the event. Its age filter and automatic refresh stay on the private route.
Venue scoring permissions continue to govern score entry. See
`PublicEventStandingsTest` for the audience and publication regressions.

- Characterize all legacy template mappings, code-based special workflows,
  family precedence, missing type records and nonlegacy IDs before replacing
  identification branches.
- Check Interpro fixture preparation with published and draft draws, schedule
  snapshots, private venue information and scoring permissions.
- Render document controls as guest, ordinary user, assigned event manager and
  manager of another event. Preserve download URLs, upload formats and deletion
  hooks; verify rejected mutations leave records/files intact.
- Run focused tests serially in isolated test storage/database paths. For shared
  registration/payment changes, run the full feature suite after focused tests.
- Compile Blade, verify route registration, check PHP syntax and `git diff --check`.
- Keep browser evidence separate from HTTP/render tests. Check phone, tablet and
  desktop layout before claiming responsive parity.
- Preserve unrelated worktree changes. No commit, publication, mail dispatch,
  production migration or deployment is part of a local template migration.

## Subsequent bounded work

The Interpro-first implementation centralizes public view/venue-fixture resolution
in `App\Support\EventTypePresentation` while keeping registration and authorization
in their existing services. Individual, Team, Interpro, Masters, Cavaliers Trials,
Parent–Child Doubles and default views now share `event-documents`. Masters/default
stay read-only; Individual retains its upload modal. Interpro uses the existing
page-level delete handler instead of registering a second handler. Trials retains
its dedicated nominations/programme template and legacy fixture compatibility.

Continue other matching presentation modules with per-type rendered coverage.
Review established-event type conversion
rules separately: changing the type must not silently orphan nominations,
registrations, orders, rosters or draws. A shared layout does not by itself make
those workflows interchangeable.
