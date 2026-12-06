# Plus ratings on published individual draws

For ongoing access, an authenticated viewer with an active Plus entitlement for a currently linked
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

The authorized overview card shows each compared player's current completed-years
age using the application timezone and their recorded birth year, for example
"Age 9 · Born 2016". Both come from the same validated birth date; never derive
the year by subtracting age from the current year or expose the full birth date.
Missing, invalid or future dates display "Age unavailable" without a birth year.
Birth-year metadata belongs only to the authorized two-player card, not the broad
draw context payload. Keep this label inside the
existing rating-tile heading: the shared stylesheet uses a three-row subgrid,
so an additional direct-child row overlaps the score and confidence text.
See `PublishedDrawPlayerOverviewTest` for age, timezone and privacy regressions.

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

Flexible Monrad Super User identities use a compact shared CTR cue without
repeated Plus promotional text, leaving room for names and per-player scores.
The strict server-returned `preview_allowed === true` flag selects this
presentation only; it does not authorize or expand a rating request. Retain
the existing focus/click details, Suggested/local qualifiers, confidence and
ball-pool context. Ordinary Plus and guest presentation retain their own gates.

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

## Public once-off real matchup preview

Published individual singles draws may offer one actual assigned-matchup preview
before registration. The visible prompt opens an exact matchup selector with
public player names. No score is preloaded. A CSRF-protected POST resolves that
fixture against the exact public draw, active paid entries, singles identities
and current published Monrad graph where applicable. A successful response
contains only the two names and saved rating summaries in the same ball pool,
including suggested/local/confidence/date/update-pending qualifications. It
contains no history, contacts, whole-field scores or private graph metadata.
Missing or invalid scores, unresolved fixtures and rejected requests do not
consume the preview. No cross-pool substitution is permitted.

`PublishedDrawPlusDemo` records success in the session and atomically claims a
dedicated persistent file-cache marker before returning scores. The atomic add
is authoritative even when the application's default cache is process-local or
another request saves stale session data. The marker lasts at least 30 days; the
session flag also remains used for the session lifetime. A persistent endpoint
limiter allows 60 requests per IP per minute. Enforcement requires one host or
shared file-cache storage across application hosts. Route session blocking is secondary,
not a substitute for the atomic marker. Subsequent requests across fixtures or
draws return only the registration/Plus gate. Existing fictional-demo local
storage/cookies have no authority over this actual preview.

This anonymous limit is per browser session, not per person. Clearing or replacing
the session, expiry, or cache reset can allow another preview; no device identity
is collected. Registration alone does not unlock ongoing real ratings. Paused
sales stay labelled coming soon. Existing linked entitled viewers keep their
normal scoped overview. The guest preview leaves existing player links unchanged.

Signed-in viewers without draw Plus access also receive a compact “Click here”
beside an actual assigned opponent of their verified linked player. The server
adds only that opponent's public identity binding to the eligible fixture choice;
it does not preload ratings or require Plus to establish the family link. Own,
unrelated and both-linked matchups receive no inline action. The control requires
an exact displayed match key or fixture ID, excludes winner endpoints, and opens
the same preview POST for that pair. It shares the top prompt's once-off budget
and subscription message. The top matchup chooser remains available. Native SVG
controls use spare space only and fall back to the top prompt if they cannot fit
without crowding names or scores. Personalized draw responses remain private and
uncacheable.

The preview excludes unpublished/private events and draws, cancelled or mismatched
divisions, team/doubles contexts, schedule previews and native PDFs; CSS excludes
it from printing. Bracket names, lines and schedule lanes remain unchanged.
See `PublishedDrawPlusDemoTest`, the guest-markup cases in
`PlusDrawRatingBadgeTest`, `tests/Browser/plus-draw-demo.cjs`, and
`tests/Browser/plus-draw-demo-inline.cjs`.
