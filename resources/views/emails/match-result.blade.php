<!doctype html><html lang="en"><body>
<h1>{{ $notification->revision > 1 ? 'Corrected match result' : 'A new match result has been entered' }}</h1>
<p>Event: {{ $notification->snapshot['event'] }}<br>Draw: {{ $notification->snapshot['draw'] }}</p>
<p>{{ implode(' / ', $notification->snapshot['home_names']) }} versus {{ implode(' / ', $notification->snapshot['away_names']) }}</p>
@if(($notification->snapshot['result_type'] ?? null) === 'walkover')
<p>Result: {{ implode(' / ', $notification->snapshot['winner_names']) }} won by walkover (W/O).</p>
<p>This match does not need to be played.</p>
@if($resultRole === 'winner')
<p>{{ implode(' / ', $notification->snapshot['winner_names']) }} received a walkover because {{ implode(' / ', $notification->snapshot['unavailable_names'] ?? []) }} could not play this match.</p>
@elseif($resultRole === 'unavailable')
<p>A walkover was given by {{ implode(' / ', $notification->snapshot['unavailable_names'] ?? []) }} to {{ implode(' / ', $notification->snapshot['winner_names']) }}.</p>
@else
<p>This address receives updates for both players. {{ implode(' / ', $notification->snapshot['unavailable_names'] ?? []) }} gave the walkover to {{ implode(' / ', $notification->snapshot['winner_names']) }}.</p>
@endif
@elseif(($notification->snapshot['result_type'] ?? null) === 'retired')
<p>Result: {{ collect($notification->snapshot['sets'])->map(fn ($set) => implode('–', $set))->implode(', ') }} RET. {{ implode(' / ', $notification->snapshot['winner_names']) }} won by retirement.</p>
<p>{{ implode(' / ', $notification->snapshot['unavailable_names'] ?? []) }} retired from this match; {{ implode(' / ', $notification->snapshot['winner_names']) }} wins by retirement.</p>
@else
<p>Result: {{ collect($notification->snapshot['sets'])->map(fn ($set) => implode('–', $set))->implode(', ') }}</p>
@endif
<p><a href="{{ route('frontend.fixtures.index', $notification->snapshot['draw_id']) }}{{ $notification->fixture_type === 'individual' ? '#fixture-'.$notification->fixture_id : '' }}">View the match result</a></p>
<p>Please check that this result is correct. If anything is wrong, contact the convener at the court.</p>
@if($replyTo)
<p>You can also reply to this email to contact the event administrators. The reply addresses are {{ implode(', ', $replyTo) }}; please check that your email app includes all of them before sending.</p>
@endif
@if($linkedParentNames)
<p>You received this email because you are linked to {{ implode(' / ', $linkedParentNames) }} as a parent.
To remove yourself, <a href="{{ route('backend.dashboard', ['manage_players' => 1]) }}#dashboard-account">click here</a> and remove the player from your linked players.</p>
@endif
</body></html>
