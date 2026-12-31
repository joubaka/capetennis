@extends('layouts/layoutMaster')

@section('title', $series->name . ' Rankings')

@section('page-style')
<link rel="stylesheet" href="{{ asset('css/public-rankings.css') }}?v={{ filemtime(public_path('css/public-rankings.css')) }}">
@endsection

@section('content')
@php
  $seriesYear = $series->year ? (string) $series->year : null;
  $seriesLabel = $series->name;
  if ($seriesYear && !str_contains($seriesLabel, $seriesYear)) {
    $seriesLabel .= ' · ' . $seriesYear;
  }
@endphp
<div class="public-ranking-shell">
  <div class="card public-ranking-card mb-4">
    <header class="public-ranking-hero">
      <div>
        <span class="public-ranking-hero__eyebrow">Cape Tennis leaderboard</span>
        <h1 class="mb-1">{{ $seriesLabel }}</h1>
        <p class="mb-0 text-white-50">Official published positions and event scores.</p>
      </div>
      <span class="public-ranking-hero__icon" aria-hidden="true"><i class="ti ti-trophy"></i></span>
    </header>

    @php
      $totalPlayers = $rankings->pluck('player_id')->filter()->unique()->count();
      $totalScores = $displayLegsByRanking->flatten(1)->count();
    @endphp
    <div class="public-ranking-summary" aria-label="Ranking summary">
      <div class="public-ranking-stat"><span class="public-ranking-stat__value">{{ $categories->count() }}</span><span class="public-ranking-stat__label">Divisions</span></div>
      <div class="public-ranking-stat"><span class="public-ranking-stat__value">{{ $totalPlayers }}</span><span class="public-ranking-stat__label">Players ranked</span></div>
      <div class="public-ranking-stat"><span class="public-ranking-stat__value">{{ $totalScores }}</span><span class="public-ranking-stat__label">Event scores shown</span></div>
    </div>

    <div class="public-ranking-tools">
      <div class="public-ranking-division-picker">
        <label for="ranking-division-select">View division</label>
        <select id="ranking-division-select" class="form-select form-select-sm">
          <option value="all" selected>All divisions</option>
          @foreach($categories as $category)
            <option value="category-{{ $category->id }}">{{ $category->name }}</option>
          @endforeach
        </select>
        <div id="ranking-view-status" class="small text-muted mt-1" aria-live="polite"></div>
      </div>
      <div class="small text-muted"><i class="ti ti-info-circle me-1" aria-hidden="true"></i>Click a player’s name to review their scores per event.</div>
      <label class="public-ranking-filter input-group input-group-sm" for="ranking-player-search">
        <span class="input-group-text"><i class="ti ti-search" aria-hidden="true"></i></span>
        <input id="ranking-player-search" class="form-control" type="search" placeholder="Search players" autocomplete="off">
      </label>
      <div class="public-ranking-print">
        <button type="button" class="btn btn-outline-primary btn-sm" id="ranking-print"><i class="ti ti-printer me-1" aria-hidden="true"></i>Print rankings</button>
        <div class="small text-muted mt-1">Prints the current division and search.</div>
      </div>
    </div>
    <p class="public-ranking-print-context" id="ranking-print-context"></p>
    @forelse($categories as $category)
      @php
        $rows = $rankings->where('category_id', $category->id)->sortBy('rank_position')->values();
      @endphp

      @if($rows->isNotEmpty())
        <section class="public-ranking-category" data-ranking-category="category-{{ $category->id }}" aria-labelledby="ranking-category-{{ $category->id }}">
          <h5 class="public-ranking-category__heading" id="ranking-category-{{ $category->id }}">{{ $category->name }}</h5>

          <div class="public-ranking-table-wrap">
            <table class="table public-ranking-table">
              <thead>
                <tr>
                  <th scope="col">Rank</th>
                  <th scope="col">Player</th>
                  <th scope="col">Total points</th>
                  <th scope="col">Scores per event</th>
                </tr>
              </thead>
              <tbody>
                @foreach($rows as $row)
                  @php
                    $displayLegs = $displayLegsByRanking->get($row->id, collect());
                    $tieBreakDetail = $tieBreakDetailsByRanking->get($row->id);
                  @endphp
                  <tr class="public-ranking-row" data-player-name="{{ strtolower($row->player?->full_name ?? $row->player?->name ?? 'Unknown Player') }}">
                    <td class="public-ranking-rank">#{{ $loop->iteration }}</td>
                    <td class="public-ranking-player">
                      @if($row->player)
                        <a href="{{ route('frontend.ranking.player-detail', [$series, $row->player]) }}" class="text-body text-decoration-none" title="Review {{ $row->player->full_name ?? ($row->player->name ?? 'player') }}'s event scores">
                          {{ $row->player->full_name ?? ($row->player->name ?? 'Unknown Player') }}
                          @if(isset($ctr['ratings'][$row->player->id]))<x-ctr-badge size="inline" :score="$ctr['ratings'][$row->player->id]['score']" data-ctr-rating />@endif
                          <span class="public-ranking-player__action">View scores <i class="ti ti-arrow-up-right" aria-hidden="true"></i></span>
                        </a>
                        @if($tieBreakDetail)
                          <button type="button"
                                  class="btn public-ranking-tiebreak"
                                  data-bs-toggle="modal"
                                  data-bs-target="#tie-break-{{ $row->id }}"
                                  aria-label="See how {{ $row->player->full_name ?? ($row->player->name ?? 'this player') }}'s tie was broken">
                            <i class="ti ti-scale" aria-hidden="true"></i> Tie-break
                          </button>
                        @endif
                      @else
                        Unknown Player
                      @endif
                    </td>
                    <td class="public-ranking-total">{{ rtrim(rtrim(number_format((float) $row->total_points, 2, '.', ''), '0'), '.') }}</td>
                    <td class="public-ranking-scores-cell">
                      <div class="public-ranking-scores">
                        @forelse($displayLegs as $leg)
                          @php
                            $scoreClass = !empty($leg['synthetic'])
                              ? 'public-ranking-score--synthetic'
                              : (($leg['status'] ?? 'counted') === 'dropped' ? 'public-ranking-score--dropped' : 'public-ranking-score--counted');
                            $points = rtrim(rtrim(number_format((float) ($leg['points'] ?? 0), 2, '.', ''), '0'), '.');
                          @endphp
                          <span class="public-ranking-score {{ $scoreClass }}"
                                title="{{ ($leg['status'] ?? 'counted') === 'dropped' ? 'Not counted' : (!empty($leg['synthetic']) ? 'Automatic award' : 'Counted') }}{{ isset($leg['event_id']) ? ' · Event ' . $leg['event_id'] : '' }}">
                            {{ $points }}
                            <span class="public-ranking-print-label">{{ !empty($leg['synthetic']) ? (($leg['status'] ?? 'counted') === 'dropped' ? 'Automatic · not counted' : 'Automatic award') : (($leg['status'] ?? 'counted') === 'dropped' ? 'Not counted' : 'Counted') }}</span>
                          </span>
                        @empty
                          <span class="text-muted small">No event scores available</span>
                        @endforelse
                      </div>
                    </td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>

        </section>
      @endif
    @empty
      <div class="card-body text-muted">No published ranking results are available yet.</div>
    @endforelse

    <div class="public-ranking-legend" aria-label="Score colour key">
      <span class="legend-counted">Counted score</span>
      <span class="legend-dropped">Not counted</span>
      <span class="legend-synthetic">Automatic award</span>
    </div>
  </div>
</div>

@foreach($rankings as $row)
  @php
    $tieBreakDetail = $tieBreakDetailsByRanking->get($row->id);
    $playerName = $row->player?->full_name ?? $row->player?->name ?? 'Player';
  @endphp
  @if($tieBreakDetail)
    <div class="modal fade public-ranking-tiebreak-modal" id="tie-break-{{ $row->id }}" tabindex="-1" aria-labelledby="tie-break-title-{{ $row->id }}" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
          <div class="modal-header">
            <div>
              <div class="small text-muted">How the tie was broken</div>
              <h5 class="modal-title" id="tie-break-title-{{ $row->id }}">{{ $playerName }}</h5>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <span class="badge bg-label-warning text-dark mb-2">{{ $tieBreakDetail['method'] }}</span>
            <p>{{ $tieBreakDetail['summary'] }}</p>
            <dl class="public-ranking-tiebreak-facts">
              @foreach($tieBreakDetail['facts'] as $fact)
                <div class="public-ranking-tiebreak-fact">
                  <dt>{{ $fact['label'] }}</dt>
                  <dd>{{ $fact['value'] }}</dd>
                </div>
              @endforeach
            </dl>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Close</button>
          </div>
        </div>
      </div>
    </div>
  @endif
@endforeach

<x-instagram-follow placement="rankings" />
@section('page-script')
<script>
  document.addEventListener('DOMContentLoaded', function () {
    const search = document.getElementById('ranking-player-search');
    const divisionSelect = document.getElementById('ranking-division-select');
    const viewStatus = document.getElementById('ranking-view-status');
    const printContext = document.getElementById('ranking-print-context');
    const categories = document.querySelectorAll('[data-ranking-category]');
    const apply = function () {
      const query = (search?.value || '').trim().toLowerCase();
      const active = divisionSelect?.value || 'all';
      const activeLabel = divisionSelect?.options[divisionSelect.selectedIndex]?.text || 'All divisions';
      let totalVisibleRows = 0;
      categories.forEach(function (category) {
        const matchesCategory = active === 'all' || category.dataset.rankingCategory === active;
        let visibleRows = 0;
        category.querySelectorAll('.public-ranking-row').forEach(function (row) {
          const visible = matchesCategory && (!query || row.dataset.playerName.includes(query));
          row.classList.toggle('is-hidden', !visible);
          if (visible) visibleRows++;
        });
        category.classList.toggle('is-hidden', !matchesCategory || visibleRows === 0);
        totalVisibleRows += visibleRows;
      });
      if (viewStatus) {
        viewStatus.textContent = active === 'all' ? 'Showing all published divisions.' : `Showing ${activeLabel}.`;
      }
      if (printContext) {
        printContext.textContent = `${activeLabel}${query ? ' · Search: ' + search.value.trim() : ''} · ${totalVisibleRows} player${totalVisibleRows === 1 ? '' : 's'} shown.`;
      }
    };
    divisionSelect?.addEventListener('change', apply);
    search?.addEventListener('input', apply);
    window.addEventListener('beforeprint', apply);
    document.getElementById('ranking-print')?.addEventListener('click', function () {
      apply();
      window.print();
    });
    apply();
  });
</script>
@endsection
@endsection
