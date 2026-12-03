# Plus ratings on published individual draws

An authenticated viewer with an active Plus entitlement for a currently linked
player can see that player's saved CTR and the CTR of definite assigned opponents
in the same published individual draw. Both approved family accounts use the
same player entitlement. Paying without a player relationship does not qualify.
This does not grant an opponent's private profile, rating history or membership
management, nor make the whole draw's ratings visible.

`PlusDrawRatingAccess` resolves the canonical published draw, published event and
exact division. Only active paid, nonwithdrawn entries attached to that draw
qualify. Its own-player anchors are selected from that bounded membership using
the current user's links and active, unsuspended player entitlements. An own
player can retain their badge during a bye or while an opponent is unresolved.
Opponents require two definite `Fixture.registration1_id` / `registration2_id`
sides in that exact draw. Winners/losers, feeder hints, group membership, future
possible opponents, other draws and voided or withdrawn participation never
expand the allowlist. Individual doubles expose the linked entitled player and
the actual opposite side, not an unlinked same-side partner or pair aggregate.
Badge titles identify the individual player.

Team events and draws carrying team-format, team-category or team-fixture
context fail closed. A separate reviewed assigned-lineup projection would be
needed for team opponents; an opposing team's roster is not a lineup. Missing
draw/division context, cancelled divisions, unknown or conflicting ball context,
and missing or invalid saved artifacts also withhold ratings. No Red, Orange or
Green/Yellow score substitutes for another pool. Suggested, disconnected and
stale saved estimates keep their qualifications. No rating is computed on GET.

`PlayerRatingBadgeService` keeps the existing Super User and regional audiences
separate. Its Plus branch returns only an explicit display projection of the
accepted ball-level estimate, never raw artifact maps, source details, contacts
or private match history. The lazy endpoint accepts mixed public bracket markers
but omits unauthorized rating keys and sends no global refresh-state metadata.
Registration and fixture markers cannot select identities from another draw.
Authorization memoization lives in the current request only.

Shared layout assets must validate their draw context before calling the typed
badge service. Scheduling pages contain array-backed draw summaries; a Blade
loop variable left in layout scope is not a Draw model or authorization evidence.
Use distinct summary variable names and withhold draw-specific assets when the
context is invalid, without coercing array IDs or weakening the service's model
types. See the scheduling-page regression in `EventVenueScheduleTest` and the
asset-context cases in `PlusDrawRatingBadgeTest`.

The existing player-overview context endpoint uses that same allowlist, including
its owned-player choices and registration/slot maps. Direct card requests require
the selected linked Plus player to be an actual anchor in this draw and the target
to be that player or their definite opponent. An opponent of a different linked
child is not a valid comparison for the currently selected child. The dialog
chooses a compatible owned anchor when opening a target and selects a valid self
target if the user changes to an incompatible anchor. Public recent results and
the selected player's guarded published meeting history remain available for an
authorized opponent. A Plus child outside the draw does not unlock its field.

Shared player-name/SVG components and `TennisBracketLayout` use the same gate.
Standalone Flexible Monrad pages load the shared badge assets, including lazy
public-registration markers. Public individual draw routes and lazy responses
are private/no-store and vary by Cookie and Authorization. The new Plus audience
is restricted to the exact public draw, badge and player-overview routes; unrelated
pages that happen to pass a Draw do not gain access. Native PDFs and public
schedule previews remain excluded. Private-profile authorization is unchanged.
The overview script owns the dialog, keyboard controls and explanatory tooltip,
but delegates every numeric stamp to the shared rating renderer. It recognizes
pending enclosing registration markers and adjacent server markers, including
nested profile links, and adds a missing canonical marker for dynamic standings.
It never appends a second independent CTR circle or SVG cue.

Owning sources:

- `app/Services/Performance/PlusDrawRatingAccess.php`
- `app/Services/Performance/PlayerRatingBadgeService.php`
- `app/Http/Controllers/Backend/PlayerRatingBadgeController.php`
- `app/Services/Performance/PublishedDrawPlayerOverview.php`
- `resources/views/components/player-rating.blade.php`
- `resources/views/draw/partials/player-rating-assets.blade.php`
- `public/js/tennis-bracket-layout.js`
- `public/js/plus-draw-player-overview.js`
- `tests/Feature/PlusDrawRatingBadgeTest.php`

The membership and fixture reads fail closed above 512 registrations or 4096
matching fixtures, and registration identities are limited to two players.
Local tests and fictional rendered fixtures do not establish deployment or live
draw behavior. Publication, linkage and entitlement are rechecked on each new
request; no grants or publication decisions are persisted by this feature.

## Public once-off matchup demo

Published individual draws may show a visible **Try one free matchup demo**
prompt before registration. This is a fixed fictional Green/Yellow example,
explicitly unrelated to the clicked player or the viewer's child. It requests no
real ratings, card context, player history or private data and creates no Plus
entitlement. Existing linked, entitled viewers continue to use the real scoped
overview instead. Profile links keep their normal destination.

The first demo opening consumes a browser-local marker; the next opening shows
registration/sign-in and Plus discovery links. Local storage and a same-site
cookie preserve this across reloads; if both are blocked, an in-memory marker
still applies on the current page. Anonymous visitors cannot be reliably counted
per person: another browser, cleared storage or blocked persistence can reset the
fictional demo. This is a marketing interaction limit, never a data-access gate.
No device identifier is collected. Account creation alone does not unlock real
ratings, and paused sales remain labelled coming soon.

`PublishedDrawPlusDemo` restricts the prompt to public, published individual
draws with a matching uncancelled division, excluding team, schedule-preview and
PDF contexts. CSS also excludes it from printing. The separate
`plus-draw-demo.js` handles the fictional sample; authorization of the actual
overview and badge endpoints remains unchanged. See the guest-demo cases in
`PlusDrawRatingBadgeTest` and `tests/Browser/plus-draw-demo.cjs`.
