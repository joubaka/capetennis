# Public draws, schedules and fixture navigation

## Personal Matches today

The shared signed-in header places a blue **Matches today** button immediately
to the right of the profile picture when the account
has actual linked-player matches on today's published schedule. The shared
popup groups matches by player; it is independent of the selected My Tennis
player and of the current page. Relationship access is free, excludes technical
staff previews, and never grants CTR or scoring access. Team notifications
require an actual public lineup assignment, not roster membership or a possible
feeder slot.

Personal match links open the canonical public draw directly: Flexible Monrad
uses `public.flexible-monrad.show`, configured round-robin/playoff draws use
`public.roundrobin.show`, and team fixtures use `frontend.fixtures.draw` so a
convenor still lands on the front-end team page. Preserve the fixture fragment
only where family focus supports it. The legacy `frontend.showDraw` print view
is a fallback for legacy individual formats, not modern draw links; never send
these buttons to a scorer workspace.

Cards use explicit text and decorative icons alongside status colours: green
for On court, teal for Ready to play, blue for a live waiting queue position,
amber for a fallback estimate, and muted grey for completed matches. Waiting,
estimated and scheduled cards show Coming up.
Within each player, display active/ready matches first and completed matches
last, retaining time order within each priority. This is presentation sorting
only; it never changes the convenor's queue or the server's match counts.

Completed cards include a read-only result in the same participant order as the
names above it. Use the canonical individual score accessor and verified team
rubber outcome: retain set order, W/O, and RET with any recorded retirement score.
Mark voided history explicitly rather than presenting it as an active result.
Only a validated terminal outcome can supply a completed score; partial/in-progress
sets must not be labelled Completed or receive a completed-result line.
Completed results show **Won** in green or **Lost** in red for that card's linked
player, derived from the canonical winner rather than parsing the score text.
Retirements use the recorded winner even when that player was behind in games;
team/doubles results use the player's actual assigned side. Drawn and voided
results remain neutral. Keep the score in the displayed participants' order.

`MatchesTodayService` reads published times and venues, while its queue estimate
uses the convenor's working venue/day order through `VenueMatchOrder` and the
shared `VenueQueueState` eligibility rule. Count waiting matches ahead across
the event's draws sharing that venue; exact live counts do not divide by court
capacity. Exclude active, resolved, automatic and unready matches from the waiting
count. A current
explicit convenor on-court marker is required for exact live queue counts. Partial
score rows alone do not establish that marker.
With live tracking, zero waiting matches ahead is labelled **Ready to play**.
Today's date scopes the list; the scheduled clock time does not gate readiness, even if that time
is still in the afternoon. Readiness never marks a match on court automatically.

Without current on-court tracking, an aligned queue can show a clearly labelled
fallback estimate. Count distinct nonblank courts in today's canonical published
schedule for the same event and venue across draws, not the venue's physical
capacity or unused configured courts. At six scheduled courts, positions 1–6
show **Estimated: among the next 6 matches to go on**; positions 7–12 show an
estimate within the next 12 matches. Base later bounds on whole court-sized
groups. No known scheduled courts means no fallback estimate. These estimates
never produce Ready to play, On court, or the large court-call alert. Private
schedule divergence and hidden queue contributors still suppress estimates.

Public and working schedules must align before a numerical estimate or personal
on-court call is shown. Hidden queue contributors or private slot changes must
not produce a stale count or disclose private schedule details. Keep the public
match entry with its published time/venue when a reliable queue count is
unavailable. No schedule is published or changed by this read-only feature.

A public snapshot can legitimately outlive a released working booking after a
walkover or another verified terminal/no-play outcome. Classify missing rows
against the current exact event/draw fixture before checking venue alignment;
those closed fixtures must not disable unrelated live counts or on-court calls.
An unresolved, reopened or partially scored fixture with a missing/private move
still makes the estimate unavailable. A score row alone is not sufficient proof
of completion for this exception. Retain a linked player's completed public match
entry without requiring its released booking to be recreated.

The client polls a private, no-store endpoint independently of draw rendering.
It pauses in background/offline states and clears stale estimates after failures.
An on-court alert is shown once per account/player/match/day on that device and
must wait for other overlays to close. Popup closing must use the normal modal
lifecycle without globally removing backdrops or resetting unrelated scroll
locks. Mount the popup outside replaceable scoring/navigation fragments.
Only the top-level page starts personal polling and alerts; a scorer's embedded
draw iframe must not make duplicate requests or call the same player again.
The existing weekly match reminder also defers opening while another overlay is
active and re-reads its data before opening, so a delayed reminder response cannot
stack over a personal on-court call. Narrow installed-app headers retain Back,
Refresh, announcements and the profile beside the new button.

Regression owners: `tests/Feature/MatchesTodayTest.php`,
`tests/Browser/matches-today.cjs` and `tests/Frontend/match-reminder.test.cjs`.
The browser fixture uses fictional records rendered through the real shared
header and popup; all browser requests are intercepted. Screenshots and simulated
standalone mode are local evidence, not physical-device or production proof.

## Scorer full-draw preview

The scoring workspace's floating **View draw** button opens a full-screen modal.
Each opening requests the current canonical read-only draw with a fresh URL;
closing it preserves the scoring queue. Flexible Monrad retains its shared full
bracket and scrolling in both directions. The `scoring_embed` query changes
presentation only: `PublicTournamentVisibility`, public schedule projection and
existing rating permissions still own access. Assigned scorers can retain their
existing draft visibility; embedding never grants private working-schedule or
broader rating access. See `frontend/scoring/partials/draw-preview.blade.php`,
`scoring-draw-preview.js`, `FlexibleMonradTest::test_scorer_full_draw_preview_reuses_public_projection_and_remains_read_only`
and `tests/Browser/scoring-draw-preview.cjs`.

**Jump to challenges** uses the current embedded draw's visible challenge heading,
resets bracket horizontal scrolling and focuses that section without moving the
outer page. Hide it during loading, on close and for draws without challenges.
Keep the loading iframe measurable with `visibility:hidden`, rather than
`display:none`: shared bracket section spacing measures the introduction height
during initial render. A zero-height measurement makes the introduction overlap
the first challenge card. Reveal only the current successfully loaded document;
failure and close must hide/unload it and disconnect its render observer. The
browser regression checks heading/card visibility and modal scroll cleanup at
320, 390, 768 and 1440 pixels.

The scoring workspace must close its contained Bootstrap modals and offcanvas
panels and await `hidden` before replacing `.scoring-shell` during AJAX navigation.
An overlay still opening must reach `shown` before requesting its close; an
overlay already closing must finish. Detaching an open overlay strands the body
scroll lock (and sometimes its backdrop), including after Back navigation. If
closing does not complete, retain the existing shell and report the failure;
never remove unrelated backdrops or reset global body styles to conceal it.

## Public summary contract

`PublicDrawPresentation::summary()` derives availability, the earliest visible
match and venue names from `SchedulePublicationService::publishedRows()`. Public
labels and empty states must not infer availability from `oop_published` alone or
from working bookings. This retains event/draw publication, fixture ownership and
first-match-only visibility. The event page passes its already-loaded timing rows
to avoid a separate schedule load for every card.

Configured draw venues are shown as **Planned venue** only when no public rows
are visible. With public rows, show their venues exclusively. The earliest
currently visible match is labelled **Published matches from**, with its date and
year; it is not necessarily the historical opening time or a player's start time.

Authorised Flexible Monrad working/draft previews retain their explicit permission
checks. A preview must not change the public publication badge into a claim that
times are available to guests.

## Authorised venue scoring shortcuts

The Head Office individual-draw overview uses current saved match bookings for
its **Scheduled** venue summary (`DrawScheduledVenues`), not the separate
`draw_venues` configuration or public snapshots. Query distinct venues through
the fixture's event/draw in one batch; do not load every fixture per row. Keep
the **Planned** configuration and its editable `.draw-venues` span separate so
an AJAX configuration save cannot replace the scheduled summary. Configured
court capacities are not scheduled court counts. Regressions live in
`DrawScheduledVenuesTest` and `HeadOfficeDrawOverviewTest`.

Event pages show one direct scoring button per venue with saved, dated fixtures
across the event's scheduled days, including before the event starts. Resolve
these through `VenueScoringProgress::venues(..., todayOnly: false)` in
`EventController`; do not hardcode venues or infer them from another event.
Keep the shared `event.score` gate and any assigned scorekeeper's venue restriction.
Links use `frontend.scoring.workspace` with `schedule_source=working` and the venue
ID. These private shortcuts do not publish schedules or change scoring access.
Today's progress counts still describe today, and the progress service's default
today-only behavior remains available to other callers. If no dated fixtures
exist, retain the generic scoring-workspace link.

Cavaliers Trials includes the same `_venue-scoring` shortcuts as the other
event panels. Its published draw section shares `_draw-play-styles` and
`_published-draw-rows` with the Interprovincial Trials panel: blue boys' rows,
purple girls' rows, published day/time summaries and authorized Score links.
Keep the Cavaliers `public.roundrobin.show` destination and its separate strict
draft/placeholder section; sharing presentation must not broaden draft access.
`CavaliersVenueScoringPanelTest` covers six scheduled venues before play starts,
assigned-venue restrictions, foreign-event isolation and guest visibility.

## Match-time visibility by day

The individual draw-management page exposes the shared event-wide day controls
to event managers. Today/Tomorrow labels use the application timezone. Every
publish or hide action retains the exact selected date and current schedule
revision through the canonical calendar endpoints; it never changes bookings,
results or draw publication. Per-draw controls retain their separate draw scope.

Internal publication `pending` counts include saved times on deliberately hidden
days. Describe an unpublished day as hidden/private rather than implying that
its results are missing or its schedule is broken. Check each date's saved,
published and matched counts before diagnosing a changed public time. Never
publish a private day simply to clear a warning. `HeadOfficePublicationControlsTest`
and `head-office-day-publication.test.cjs` protect the day controls and refresh.

## Navigation

On the Cavaliers public event page, unpublished draws use readable neutral rows,
not red badges. Guests and other readers may see the saved draw title and
**Not published** status only, through a separate sanitized placeholder
projection; no draw ID, URL, participants, seeds, fixtures or schedule is added
to that projection. Admins and Super Users see Preview draw and Manage only
when the existing per-draw view policy also permits them in the exact event.
Those shared controls have no Super User-only marker. Preview and published
links select `public.flexible-monrad.show` for Flexible Monrad and
`public.roundrobin.show` otherwise, retaining the saved draw name. Generated
draft previews stay read-only; the separate existing ungenerated Monrad
workspace fallback remains. Managing uses the canonical authorized workspace;
no link publishes or mutates the draw. The same card markup responds across
desktop and mobile. This title-only public announcement is specific to
Cavaliers, not a broader unpublished-draw disclosure rule. Covered by
`EventTypeRenderedJourneyTest::test_cavaliers_draw_cards_show_public_titles_and_scope_draft_previews_to_authorized_staff`.

Individual event draws precede event information and documents. Team and Trials
mobile draw lists precede event information too. Existing responsive draw IDs stay
unique. Incoming `#event-draws-match-times` or `#event-draws-mobile` is resolved to
the visible draw section, so returning from a draw or fixture does not focus a
hidden desktop panel on a phone.

Public RR and Flexible Monrad links support `#draw` and `#schedule`. Selecting a
tab updates the URL, including RR keyboard tab changes; changing the fragment
opens the corresponding panel. Return links go to the tournament's draw section.

For public round-robin draws, bare links and generic **View draw** (`#draw`)
open round-robin standings until a playoff fixture in that draw has an actual
assigned registration, then open the playoff bracket, even before playoff scores
exist. Empty deferred group-position sources and fixtures in another draw do not
activate playoffs; round-robin-only workflows retain standings. Explicit
`#standings`, `#matrix`, `#fixtures`, `#schedule`, `#playoffs` and `#main-bracket`
links keep their requested panel. `PublicDrawDefaultTabTest` and
`public-roundrobin-default-tab.test.cjs` cover this read-only navigation rule.

The public round-robin fixtures list orders published dates and start times
chronologically across all stages. Hidden, absent and invalid times come last.
For tied or unscheduled rows, completion uses canonical outcomes, including drawn
and terminal results, rather than requiring a winner or merely a recorded score.
Within each section retain the existing phase, group-round and full-group-size
ordering. This is presentation only: never reorder saved schedules or renumber
fixtures. `PublicDrawPresentationTest` and `public-roundrobin-order.test.cjs`
cover the outcome metadata and shipped renderer.

## Linked-player match focus

Public individual draws and fixtures may initially focus a signed-in account's
currently linked player without requiring Plus. Use the existing family/self
relationship, including retained legacy owner links, and intersect it with the
exact published draw's entrants. Registration sponsorship, notification contact
addresses and staff privileges do not establish a personal player link.

Prefer the player's actual playing match, then their next unresolved assigned
match. An already assigned player may be waiting for their opponent; a possible
future feeder winner is not an assignment. If no upcoming match exists, use
the latest completed match. Partial set rows alone are not completion. Rank
using canonical match order and publicly visible timing only, never private
working bookings. Focus the actual player row/name inside the main or feed-in
match, preserving its existing scores, badges and publication restrictions.

When several linked players participate, offer a compact choice and validate
any remembered selection against the current account and draw. Guest and
unrelated accounts retain the ordinary public view. This convenience grants
no rating/history access and must not call the Plus overview for identity.

Automatic focus happens once on initial opening, without overriding an explicit
fixture anchor or deliberate tab choice. Manual player selection may move the
view again; polling must not move a reader who has started browsing. Bring the
target into view in both the page and any nested bracket scroller, preserve
keyboard usability, and respect reduced-motion preferences. Admin/scoring and
PDF views retain their existing behavior. Personalized responses remain
private/no-store and vary by Cookie and Authorization.

Center the linked registration's identity row, not its entire match wrapper:
later-round wrappers can span a long vertical bracket connector with no name
near the centre. Keep synthetic bye nodes free of real fixture anchors. Public
round-robin focus waits for the canonical tab initializer, and explicit fixture
anchors survive Bootstrap's completed tab transition. A result-email link to a
particular fixture takes precedence over the family's next-match default.

Owning sources: `PublishedDrawFamilyFocus`, the shared `family-focus` partial,
`draw-family-focus.js`, and fixture/identity markers in the established public
renderers. Regressions: `PublishedDrawFamilyFocusTest`,
`tests/Browser/linked-player-draw-focus.cjs`, and the existing public round-robin
navigation tests. Browser fixtures are fictional; they do not verify deployment.

## Player Plus player overview

Published draw names can provide an on-demand Plus player overview without
opening another player's private profile. The target must resolve to that exact
public draw; comparison and recorded meetings use a currently linked, active
Plus player chosen by the account. See
[the overview contract](../player-plus-draw-overview.md) for rating-pool,
publication, private-response and browser boundaries. This does not grant player
ownership or access to the target's private history.

## Verification

### Entering unscheduled results

Scoring queues distinguish a new match from a carried or automatic outcome.
`ScoringMatchPresentation` uses validated Interpro earlier-result references,
canonical skipped-challenge metadata and automatic advances without copying
scores or changing fixtures on GET. These outcomes appear under Completed with
their original-result/no-match label and have no score or on-court actions.
Invalid references remain unresolved with review guidance and cannot be scored.
Ready and next-on-court counts exclude resolved and blocked matches; unknown
participants remain waiting. The carried-result regression in
`VenueScoringWorkspaceTest` checks orientation, controls and unchanged records.

Authorized event-wide scorers can open **Unscheduled matches** from Events → Draws
or the scoring queue. This working-schedule view lists existing individual,
Flexible Monrad and team fixtures without a start time and reuses their canonical
score handlers. It creates no booking and does not invent a played date. Resolved
results remain accessible under Completed matches in the all-venues workspace.
The shortcut clears venue/day filters and bypasses a remembered venue; draw
selection retains the unscheduled context. Venue-restricted scorers cannot use
the global queue, and published-schedule views do not expose this private list.
Timed matches with incomplete duration/gap settings show guidance instead of
breaking the queue or enabling score entry. `VenueScoringWorkspaceTest` and
`tests/Frontend/scoring-upcoming-filter.test.cjs` cover these boundaries.

`PublicTournamentWorkflowTest` covers empty publication, published-vs-working
venues, dated summaries, unique targets/order, foreign fixture assignment and
first-match-only venue privacy alongside the existing publication tests.
`Draw/PublicDrawPresentationTest` covers public draft navigation and empty-state
rendering. Run on an isolated testing database and private compiled-view path.

The rendered browser fixture is generated from fictional records by:

```powershell
$env:APP_ENV='testing'
$env:DB_CONNECTION='sqlite'
$env:DB_DATABASE=':memory:'
$env:LOG_CHANNEL='null'
$env:DB_URL=''
$env:DATABASE_URL=''
$env:CT_TEST_ARRAY_TRANSPORTS='1'
$env:PUBLIC_WORKFLOW_SNAPSHOT='1'
$env:VIEW_COMPILED_PATH=(Resolve-Path storage/framework/testing/public-journey-views).Path
$env:APP_CONFIG_CACHE=Join-Path $env:VIEW_COMPILED_PATH 'config.php'
$env:APP_ROUTES_CACHE=Join-Path $env:VIEW_COMPILED_PATH 'routes.php'
php vendor/bin/phpunit tests/Feature/PublicTournamentWorkflowTest.php tests/Feature/Draw/PublicDrawPresentationTest.php
node --test tests/Browser/public-roundrobin-display.cjs
```

Create the private view directory first; keep its config/route cache paths absent
or specific to this isolated run. Use Node 20+ with Playwright available (a bundled
runtime may require its executable and `NODE_PATH`);
the browser harness uses the installed Edge channel. Regenerate the HTML fixture
before the browser run. Browser checks exercise shipped RR rendering, keyboard
and fragment navigation, and real rendered event cards at 320, 390, 768 and 1450
pixels. Screenshots are local testing artifacts, not live or physical-phone
verification. These procedures do not publish, deploy or alter live records.
