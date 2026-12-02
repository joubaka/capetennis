# Player Plus overview on published draws

## Access and purpose

The player overview is an on-demand card for a name already shown on a published
draw. It is not a player directory, another player's private profile, or permission
to browse their rating history. An ordinary account needs a currently linked
player with active Plus access. That player supplies the comparison context and
does not have to be entered in the draw being viewed.

Choose the default comparison from the account's eligible linked players who
appear in this exact draw. When several qualify, prefer the remembered My Tennis
player within that group. If none appears in the draw, use the remembered My
Tennis player only when still eligible, then the first eligible linked player.
Keep the comparison selector visible and preserve an explicit choice while the
draw page remains open, including through live context refreshes. A remembered
session ID never establishes ownership or Plus eligibility.

Super Users may additionally compare their own canonically linked players without
an active membership under their existing preview authority. Such selections are
labelled Super User preview; they do not activate Plus, alter an entitlement or
permit an ordinary member to select a non-Plus player. Automatic selection still
uses exact player identities from the draw, never names or unrelated profiles.

Resolve the event and draw's public visibility, target registration and target
player on every request. A submitted player ID is never sufficient. Private draw
previews and unrelated event registrations must not become public identities.
Keep Super User preview access explicit and distinguish it from ordinary member
eligibility.

## Projection

The card may show the target's public name, available saved rating and confidence,
and the selected linked player's comparable rating. Resolve the rating pool from
the draw through `BallRatingContext`: Red, Orange and Green/Yellow CTR remain
separate. Missing or ambiguous context must not fall back to another pool. Do not
present scores from disconnected comparison groups as directly comparable.

Recorded meetings come only from the selected authorised player's accepted saved
evidence, filtered to the exact two players and the draw's rating pool. No target
private report/history, contact details, birth date, raw snapshot, evidence graph
or unrelated player data belongs in the response. Missing or invalid saved data
is an unavailable state, not permission to calculate ratings during a page read.

The card shows at most five latest recorded singles meetings, with the total
within the available saved record and its update date. This is not a claim of a
complete lifetime head-to-head record. A team lineup name needs a canonical player
identity before it can open a card; never identify a player by name matching.
Team name bindings use the exact fixture, side and lineup slot. A live lineup
replacement must revalidate that binding before displaying a card, even if the
previous player still appears elsewhere in the draw.

The opponent's recent-results section is a separate, bounded public projection:
at most three public results in the draw's ball pool, with opponent, score,
outcome, event and an accurately labelled date. Recheck event/draw visibility and
canonical participation for each result, including in Super User preview. Do not
read the target's private saved-history projection to populate this section.
Hidden results, private team sources, void history and working/unpublished match
times must not enter the response. A result-update time must not be described as
the date the match was played.

`PublishedPlayerRecentResults` considers at most 100 individual fixtures and 100
team rubbers from recent public events, then returns at most three qualifying
singles results. Event start date orders events; result updates order matches
within an event. Dates are labelled **Event date**. Only canonical single-player
team lineups qualify, and carried round-robin copies are not additional matches.
This bounded view does not promise a complete career record. Regression coverage
is in `tests/Feature/PublishedPlayerRecentResultsTest.php`.

## Browser behaviour and evidence

The authenticated, throttled, private no-store context response supplies bounded
saved rating summaries for the exact published participants after checking the
viewer's existing linked Plus or Super User preview access. Read the saved
snapshot once per context request; never calculate ratings, read histories or
load recent results for these badges. The full card and its result/history
projections remain on demand. The public draw must remain usable for guests and non-Plus
accounts. Live draw replacement must preserve name interactions without adding
another polling loop. The dialog must support keyboard opening/closing, focus
return, phone layouts and understandable loading/error/empty states.

Keep the viewer's Plus discovery cue separate from the target's membership:
**Plus details** means this authorised viewer can open the overview, not that the
named player has a Plus subscription. Enhance only verified identity bindings;
unknown/imported names remain unchanged. Compact SVG cues must preserve the
bracket's player and score geometry, remain keyboard-operable and avoid duplicate
markers when live fragments are replaced. Omit these interaction cues in print.
Separate SVG cues retain their original name element as owner: remove a cue when
that owner is replaced, even if the old player still exists elsewhere in the
draw. Add a cue only where its bounds clear the name, scores and SVG frame.
Use a compact navy circular badge containing the saved rating rounded to a whole
number. Its native hover title and accessible label retain the full one-decimal
score out of 100, exact pool, evidence confidence, suggested/within-group and
historical qualifications, saved date and pending-update state. A missing exact
pool rating shows **—**, with an unavailable explanation; never substitute a
different ball level. A multi-player registration shows **…**, with a separate
named summary for each player rather than an averaged or first-player rating.
Clicking the name or circle still opens the existing Plus card. Hover and focus
make no requests. Use the same circle on phones and within HTML labels embedded
in SVG brackets, preserving complete player names and readable scores.

Existing event-driven context refreshes update the saved numbers, qualifications
and canonical bindings without adding polling or duplicating cues. Reused SVG
name elements must update the sibling circle's registration/player/slot binding
alongside its title, so a fresh number cannot open the former player's card.

Owning code: `PublishedDrawPlayerOverview`,
`PublishedDrawPlayerOverviewController` and
`public/js/plus-draw-player-overview.js`. Local implementation and tests do not
establish deployment, production activation or live verification.

`tests/Feature/PublishedDrawPlayerOverviewTest.php` protects ordinary member
access independently of Super User preview, publication and exact-target scope,
rating pools, meeting evidence and private response headers. Its optional
`CT_PLUS_DRAW_QA_HTML=1` export contains fictional rendered draw/context/card
fixtures under `storage/framework/testing/plus-draw-overview`; no real account or
player data is required for browser checks.

`tests/Browser/plus-draw-player-overview.cjs` uses those fictional exports and the
shipped assets to check narrow and desktop layouts, keyboard/focus behaviour,
context selection, error/late-response handling and live identity refresh. It
requires the existing Node 20+ and Playwright test runtime; it intercepts requests
rather than contacting production. Render fixtures with the feature test before
running the browser harness.
