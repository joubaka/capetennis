# Player Plus overview on published draws

## Access and purpose

The player overview is an on-demand card for a name already shown on a published
draw. It is not a player directory, another player's private profile, or permission
to browse their rating history. An ordinary account needs a currently linked
player with active Plus access. That player supplies the comparison context and
does not have to be entered in the draw being viewed.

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

## Browser behaviour and evidence

Load premium data only when requested, using authenticated, throttled, private
no-store endpoints. The public draw must remain usable for guests and non-Plus
accounts. Live draw replacement must preserve name interactions without adding
another polling loop. The dialog must support keyboard opening/closing, focus
return, phone layouts and understandable loading/error/empty states.

Owning code: `PublishedDrawPlayerOverview`,
`PublishedDrawPlayerOverviewController` and
`public/js/plus-draw-player-overview.js`. Local implementation and tests do not
establish deployment, production activation or live verification.
