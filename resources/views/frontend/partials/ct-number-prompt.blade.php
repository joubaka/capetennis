@auth
  @if(app(\App\Services\PlayerNumberRequirement::class)->enabled())
    @php
      $numberAccount = auth()->user();
      $numberPlayers = \App\Models\Player::query()
          ->where(fn ($players) => $players->where('userId', $numberAccount->id)
              ->orWhereIn('id', $numberAccount->players()->select('players.id')->toBase()))
          ->whereNotIn('id', \App\Models\PlayerFamilyRelationship::query()
              ->where('user_id', $numberAccount->id)->whereNull('revoked_at')->where('kind', 'staff_preview')->select('player_id'))
          ->whereNotExists(fn ($numbers) => $numbers->selectRaw('1')->from('player_numbers')
              ->whereColumn('active_player_id', 'players.id'))
          ->when(isset($numberPlayerId), fn ($players) => $players->whereKey($numberPlayerId ?? null))
          ->orderBy('name')->orderBy('id')->limit(5)->get(['id', 'name', 'surname']);
      $numberReviews = \Illuminate\Support\Facades\DB::table('player_number_reviews')
          ->whereIn('player_id', $numberPlayers->modelKeys())->pluck('player_id');
    @endphp
    @if($numberPlayers->isNotEmpty())
      <section class="alert alert-info mb-3" aria-label="Cape Tennis numbers">
        <strong>CT number required for new entries</strong>
        <p class="mb-2">Confirm the player's date of birth or request verified access.</p>
        <div class="d-flex gap-2 flex-wrap">
          @foreach($numberPlayers as $numberPlayer)
            <a class="btn btn-primary text-break" @if($numberRegistration ?? false) target="_blank" rel="noopener" @endif
               href="{{ route('my.tennis.player-number.show', ['player' => $numberPlayer, 'registration' => ($numberRegistration ?? false) ? 1 : null]) }}">
              {{ $numberReviews->contains($numberPlayer->id) ? 'Under review' : 'Get CT number' }} · {{ $numberPlayer->full_name }}
            </a>
          @endforeach
        </div>
      </section>
    @elseif(isset($numberPlayerId) && ($numberRegistration ?? false))
      <p class="small text-muted">New entries require a CT number. If needed, ask the player or verified guardian to confirm the date of birth in My Tennis.</p>
    @endif
  @endif
@endauth
