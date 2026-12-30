<h2 id="plus-heading" data-plus-total>{{ number_format($players->total()) }} {{ $players->total() === 1 ? 'player' : 'players' }} found</h2>
<ul class="pp-list">
  @forelse($players as $player)
    @php
      $suspended = $player->plusOverride?->mode === 'suspended';
      $active = !$suspended && in_array($player->id, $activeIds);
    @endphp
    <li>
      <a class="pp-player" href="{{ route('superadmin.player-plus.manage.show', $player) }}">
        <span class="pp-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr((string) $player->name, 0, 1).mb_substr((string) $player->surname, 0, 1)) }}</span>
        <span class="pp-name">
          <strong>{{ $player->full_name }}</strong>
          <small>Profile #{{ $player->id }} · {{ $player->plus_orders_count }} {{ $player->plus_orders_count === 1 ? 'order' : 'orders' }}</small>
        </span>
        <span class="pp-access">
          <span @class(['pp-state', 'pp-active' => $active, 'pp-suspended' => $suspended])>{{ $suspended ? 'Deactivated' : ($active ? 'Active' : 'No current access') }}</span>
          @if($player->plusOverride?->mode === 'grant')
            <small>Admin grant · {{ $player->plusOverride->starts_at?->format('d M Y') }} – {{ $player->plusOverride->ends_at?->format('d M Y') }}</small>
          @elseif($player->plusMembership)
            <small>Paid term ends {{ $player->plusMembership->ends_at->format('d M Y') }}</small>
          @endif
        </span>
        <span class="pp-arrow" aria-hidden="true">›</span>
      </a>
    </li>
  @empty
    <li class="pp-empty">
      <strong>No players match these filters.</strong>
      {{ $status === 'all' ? 'Try another name or profile number.' : 'Choose “All players · add access” to include players without a registration.' }}
    </li>
  @endforelse
</ul>
{{ $players->links() }}
