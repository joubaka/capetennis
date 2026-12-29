@props(['playerId' => null])
@php($context = ['player' => $playerId])
<nav class="d-flex flex-wrap gap-2" aria-label="Player Plus navigation">
  <a class="btn btn-outline-primary" href="{{ route('my.tennis', $context) }}">My Tennis</a>
  @unless(request()->routeIs('player-plus.index'))
    <a class="btn btn-outline-primary" href="{{ route('player-plus.index', $context) }}">Player memberships</a>
  @endunless
  @unless(request()->routeIs('player-plus.orders.index'))
    <a class="btn btn-outline-primary" href="{{ route('player-plus.orders.index', $context) }}">My Plus orders</a>
  @endunless
</nav>
