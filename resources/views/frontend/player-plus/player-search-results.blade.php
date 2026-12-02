<div class="list-group mb-3">
  @forelse($players as $player)
    <a class="list-group-item list-group-item-action py-3" href="{{ route('player-plus.player', $player) }}">{{ $player->full_name }} <small class="text-muted">· Profile #{{ $player->id }} @if($player->dateOfBirth) · Born {{ substr($player->dateOfBirth, 0, 4) }} @endif</small></a>
  @empty<p class="alert alert-info">No players found. Search for the player you would like to cover.</p>@endforelse
</div>
{{ $players->links('pagination::bootstrap-5') }}
