@if(!empty($teamDashboard) && $teamDashboard['nominations'] !== null && !($rosterOnly ?? false) && !($eventWorkspaceRegionalOnly ?? false))
  <details class="event-overview-disclosure mb-4" id="team-category-nominations" @if(request()->has('team_nominations_page')) open @endif>
    <summary>Category nominations ({{ $teamDashboard['nominations']->total() }})</summary>
    <div class="p-3">
      <p class="text-muted">Current, unarchived category nomination records. Each nomination identifies a player and category; team places and reserves are reviewed in Teams.</p>
      <div class="table-responsive">
        <table class="table" data-team-category-nominations>
          <thead><tr><th scope="col">Player</th><th scope="col">Category</th></tr></thead>
          <tbody>
            @forelse($teamDashboard['nominations'] as $nomination)
              <tr><td>{{ $nomination->display_name ?: 'Unnamed nominee' }}</td><td>{{ $nomination->categoryEvent->category?->name ?? 'Category unavailable' }}</td></tr>
            @empty
              <tr><td colspan="2">No current category nominations.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      {{ $teamDashboard['nominations']->links() }}
    </div>
  </details>
@endif
