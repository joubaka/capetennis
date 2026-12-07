@unless(($rosterOnly ?? false) || ($eventWorkspaceRegionalOnly ?? false))
<section class="card mb-4" aria-labelledby="team-tournament-progress" data-team-dashboard>
  <div class="card-header">
    <h3 class="h5 mb-1" id="team-tournament-progress">Team tournament progress</h3>
    <p class="text-muted mb-0">Review team places, invitation campaigns and competition in their own workspaces.</p>
  </div>
  <div class="card-body">
    <div class="row g-3">
      @if($dashboard['can_view_teams'])
        <div class="col-12 col-md-6 col-xl-3">
          <div class="border rounded p-3 h-100 d-flex flex-column align-items-start gap-2">
            <h4 class="h6 mb-0">Teams &amp; players</h4>
            <p class="mb-0">{{ $dashboard['teams'] }} {{ \Illuminate\Support\Str::plural('team', $dashboard['teams']) }} · {{ $dashboard['players'] }} occupied roster {{ \Illuminate\Support\Str::plural('place', $dashboard['players']) }}</p>
            <small class="text-muted">Review profile and imported rosters, selected players and reserves.</small>
            <a class="btn btn-outline-primary mt-auto" href="{{ route('admin.events.teams', [$event, 'roster_tab' => 'players']).'#tab-players' }}">Review teams &amp; players</a>
            <a href="{{ route('admin.events.teams', [$event, 'roster_tab' => 'order']).'#tab-order' }}">Player order</a>
          </div>
        </div>
      @endif
      @if($dashboard['can_manage_invitations'])
        <div class="col-12 col-md-6 col-xl-3">
          <div class="border rounded p-3 h-100 d-flex flex-column align-items-start gap-2">
            <h4 class="h6 mb-0">Invitations &amp; reserves</h4>
            <p class="mb-0">Review invitation setup for each region.</p>
            <small class="text-muted">Sources, drafts, sent campaigns and replacement settings are managed per region.</small>
            <a class="btn btn-outline-primary mt-auto" href="{{ route('backend.team-selection.index', [$event, 'workspace' => 'invitations']) }}">Review invitations &amp; reserves</a>
            <a href="{{ route('admin.events.teams', [$event, 'roster_tab' => 'campaigns']).'#tab-campaigns' }}">Campaigns &amp; settings</a>
          </div>
        </div>
      @endif
      @can('event-draw.view', $event)
        <div class="col-12 col-md-6 col-xl-3">
          <div class="border rounded p-3 h-100 d-flex flex-column align-items-start gap-2">
            <h4 class="h6 mb-0">Competition</h4>
            <p class="mb-0">{{ $dashboard['draws'] }} {{ \Illuminate\Support\Str::plural('draw', $dashboard['draws']) }} · {{ $dashboard['fixtures'] }} team {{ \Illuminate\Support\Str::plural('fixture', $dashboard['fixtures']) }}</p>
            <small class="text-muted">{{ $dashboard['completed_fixtures'] }} completed · {{ $dashboard['saved_times'] }} saved match {{ \Illuminate\Support\Str::plural('time', $dashboard['saved_times']) }}. Public times are reviewed separately.</small>
            <a class="btn btn-outline-primary mt-auto" href="{{ route('headOffice.show', $event) }}">Review draws &amp; scoring</a>
            @can('event.manage', $event)
              <a href="{{ route('backend.event-venue-schedule.index', $event) }}">Review schedule</a>
              <a href="{{ route('backend.selection-preview.show', $event) }}">Tournament results</a>
            @endcan
          </div>
        </div>
      @endcan
      @if($dashboard['can_view_communications'] || $dashboard['can_view_clothing'])
        <div class="col-12 col-md-6 col-xl-3">
          <div class="border rounded p-3 h-100 d-flex flex-column align-items-start gap-2">
            <h4 class="h6 mb-0">Communications &amp; clothing</h4>
            <p class="mb-0">Review recipients and clothing setup in their dedicated tools.</p>
            @if($dashboard['can_view_communications'])
              <a class="btn btn-outline-primary mt-auto" href="{{ route('backend.event-communications.index', $event) }}">Communications &amp; reports</a>
            @endif
            @if($dashboard['can_view_clothing'])
              <a href="{{ route('backend.event.clothing.index', $event) }}">Clothing setup &amp; orders</a>
            @elseif($dashboard['can_manage_invitations'])
              <small class="text-muted">Add an event region in Teams setup before configuring clothing.</small>
              <a href="{{ route('admin.events.teams', [$event, 'roster_tab' => 'regions']).'#tab-regions' }}">Teams setup</a>
            @endif
          </div>
        </div>
      @endif
    </div>
    @if($dashboard['nominations'] !== null)
      <div class="border-top mt-3 pt-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
        <div><strong>Category nominations</strong><span class="d-block text-muted small">{{ $dashboard['nominations']->total() }} current nomination {{ \Illuminate\Support\Str::plural('record', $dashboard['nominations']->total()) }}. Manage selected team places and reserves in Teams.</span></div>
        <a class="btn btn-outline-secondary" href="{{ route('admin.events.overview', [$event, 'team_nominations_page' => 1]).'#team-category-nominations' }}">View category nominations</a>
      </div>
    @endif
  </div>
</section>
@endunless
