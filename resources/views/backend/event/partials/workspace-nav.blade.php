@php
  $eventWorkspaceRegionalOnly = $eventWorkspaceRegionalOnly ?? false;
  $eventWorkspaceActive = $eventWorkspaceActive ?? match (true) {
    request()->routeIs('backend.player-performance.event-ratings') => 'ratings',
    request()->routeIs('backend.event-communications.*', 'backend.interprovincial-trials.communications.*') => 'communications',
    request()->routeIs('backend.interprovincial-trials.*') => 'invitations',
    request()->routeIs('backend.event-venue-schedule.*') => 'schedule',
    request()->routeIs('headOffice.*', 'admin.events.draws') => 'draws',
    request()->routeIs('admin.events.results.*', 'backend.scoreboard.team.show') => 'results',
    request()->routeIs('admin.events.standings') => 'standings',
    request()->routeIs('admin.events.finances*') => 'finances',
    request()->routeIs('admin.events.settings*') => 'settings',
    request()->routeIs('admin.events.categories') => 'categories',
    request()->routeIs('admin.events.entries*', 'admin.events.teams') => 'entries',
    request()->routeIs(
      'convenor.*', 'admin.events.announcements*',
      'backend.events.disciplinary.*', 'admin.events.transactions', 'transactions.pdf',
      'backend.event.clothing.*'
    ) => 'more',
    default => 'overview',
  };
@endphp
<x-backend.context-nav label="Event navigation">
  @if($eventWorkspaceRegionalOnly)
    <a href="{{ route('admin.events.teams', $event) }}" @if(!in_array($eventWorkspaceActive, ['communications', 'standings', 'ratings', 'finances', 'more'])) aria-current="page" @endif><i class="ti ti-users" aria-hidden="true"></i>Teams</a>
    @unless($rosterOnly ?? false)
    <a href="{{ route('backend.event-communications.index', $event) }}" @if($eventWorkspaceActive === 'communications') aria-current="page" @endif><i class="ti ti-mail" aria-hidden="true"></i>Communications</a>
    @endunless
  @else
  @can('event-draw.view', $event)
    <a href="{{ route('admin.events.overview', $event) }}" @if($eventWorkspaceActive === 'overview') aria-current="page" @endif><i class="ti ti-layout-grid" aria-hidden="true"></i>Event overview</a>
    <a href="{{ route($event->isTeam() ? 'admin.events.teams' : 'admin.events.entries.new', $event) }}" @if($eventWorkspaceActive === 'entries') aria-current="page" @endif><i class="ti ti-users" aria-hidden="true"></i>{{ $event->isTeam() ? 'Teams' : 'Entries' }}</a>
    <a href="{{ route('headOffice.show', $event->id) }}" @if($eventWorkspaceActive === 'draws') aria-current="page" @endif><i class="ti ti-tournament" aria-hidden="true"></i>Draws</a>
    @can('event.manage', $event)
      <a href="{{ route('backend.event-venue-schedule.index', $event) }}" @if($eventWorkspaceActive === 'schedule') aria-current="page" @endif><i class="ti ti-calendar-event" aria-hidden="true"></i>Schedule</a>
    @endcan
    @if($event->isTeam() && !$event->isInterprovincialTrials())
      @can('event.manage', $event)
        <a href="{{ route('backend.selection-preview.show', $event) }}"><i class="ti ti-award" aria-hidden="true"></i>Tournament results</a>
      @endcan
    @endif
  @endcan
  @php
    $canManageCavaliersNominations = \App\Support\EventTypePresentation::template($event) === 'cavaliers_trials'
      && (auth()->user()?->hasRole('super-user')
        || (auth()->user()?->hasRole('admin') && auth()->user()?->is_event_admin($event->id)));
    $canManageInterprovincialInvitations = $event->isInterprovincialTrials()
      && (auth()->user()?->hasRole('super-user')
        || (auth()->user()?->hasRole('admin') && auth()->user()?->is_event_admin($event->id)));
  @endphp
  @if($canManageCavaliersNominations)
    <a href="{{ route('eventAdmin.show', ['eventAdmin' => $event->id, 'tab' => 'nominations']) }}"
       @if($eventWorkspaceActive === 'nominations') aria-current="page" @endif>
      <i class="ti ti-list-check" aria-hidden="true"></i>Nominations
    </a>
  @endif
  @if(!$event->isInterprovincialTrials() && auth()->user() && app(\App\Services\TeamSelection\RegionManagerAccessService::class)->isEventManager(auth()->user(), $event))
    <a href="{{ route('backend.event-communications.index', $event) }}" @if($eventWorkspaceActive === 'communications') aria-current="page" @endif><i class="ti ti-mail" aria-hidden="true"></i>Communications</a>
  @endif
  @if($event->isInterprovincialTrials() && auth()->user() && app(\App\Services\InterprovincialTrials\TrialProgrammeService::class)->canManage($event, auth()->user()))
    <a href="{{ route('backend.interprovincial-trials.communications.index', $event) }}" @if($eventWorkspaceActive === 'communications') aria-current="page" @endif><i class="ti ti-mail" aria-hidden="true"></i>Communications</a>
  @endif
  @if($canManageInterprovincialInvitations)
    <a href="{{ route('backend.interprovincial-trials.invitations.index', $event) }}"
       @if($eventWorkspaceActive === 'invitations') aria-current="page" @endif>
      <i class="ti ti-mail-forward" aria-hidden="true"></i>Nominations &amp; invitations
    </a>
  @endif
  @can('event.settings.manage', $event)
    <a href="{{ route('admin.events.settings', $event) }}" @if($eventWorkspaceActive === 'settings') aria-current="page" @endif><i class="ti ti-settings" aria-hidden="true"></i>Settings</a>
  @endcan
  @endif
  @unless($rosterOnly ?? false)
    @if(!$eventWorkspaceRegionalOnly)
      @can('event-finance.view', $event)
        <a href="{{ route('admin.events.finances', $event) }}" @if($eventWorkspaceActive === 'finances') aria-current="page" @endif><i class="ti ti-report-money" aria-hidden="true"></i>Finances</a>
      @endcan
    @endif
    @role('super-user')
      <a href="{{ route('backend.player-performance.event-ratings', $event) }}" @if($eventWorkspaceActive === 'ratings') aria-current="page" @endif><i class="ti ti-chart-bar" aria-hidden="true"></i>Player ratings</a>
    @endrole
  @endunless
  @php
    $canSeeWorkspaceStandings = $eventWorkspaceRegionalOnly
      ? !($rosterOnly ?? false) && $event->isTeam() && auth()->user()?->can('event-standings.view', $event)
      : auth()->user()?->can('event-draw.view', $event);
    $canSeeWorkspaceCategories = !$eventWorkspaceRegionalOnly && !($rosterOnly ?? false)
      && auth()->user()?->can('event-category.manage', $event);
    $canSeeEventTools = !$eventWorkspaceRegionalOnly && !($rosterOnly ?? false)
      && (auth()->user()?->can('event-draw.view', $event)
        || auth()->user()?->can('event.manage', $event)
        || ($event->series && auth()->user()?->can('event-category.manage', $event)));
  @endphp
  @if($canSeeEventTools || $canSeeWorkspaceStandings || $canSeeWorkspaceCategories)
    <div class="event-workspace-more dropdown">
      <button class="event-workspace-more__toggle{{ in_array($eventWorkspaceActive, ['more', 'categories', 'results', 'standings']) ? ' is-current' : '' }}" type="button" data-bs-toggle="dropdown"
              aria-expanded="false" @if($eventWorkspaceActive === 'more') aria-current="page" @endif>
        <i class="ti ti-dots" aria-hidden="true"></i>More
      </button>
      <div class="dropdown-menu dropdown-menu-end">
        @if($canSeeWorkspaceStandings || $canSeeWorkspaceCategories)
          <h6 class="dropdown-header">Competition</h6>
        @endif
        @if($canSeeWorkspaceStandings)
          <a class="dropdown-item" href="{{ route($event->isTeam() ? 'admin.events.standings' : 'admin.events.results.individual', $event) }}" @if(in_array($eventWorkspaceActive, ['results', 'standings'])) aria-current="page" @endif><i class="ti ti-trophy" aria-hidden="true"></i>Standings</a>
        @endif
        @if($canSeeWorkspaceCategories)
          <a class="dropdown-item" href="{{ route('admin.events.categories', $event) }}" @if($eventWorkspaceActive === 'categories') aria-current="page" @endif><i class="ti ti-list-details" aria-hidden="true"></i>Categories</a>
        @endif
        @if($canSeeEventTools)
        <h6 class="dropdown-header">Administration</h6>
        @if(\App\Support\EventDashboardProfile::forEvent($event)->legacyWorkspace)
          @can('event-draw.view', $event)
            <a class="dropdown-item" href="{{ route('eventAdmin.show', $event) }}"><i class="ti ti-history" aria-hidden="true"></i>Existing tournament tools</a>
          @endcan
        @endif
        @if($event->isTeam() && auth()->user() && app(\App\Services\TeamSelection\RegionManagerAccessService::class)->isEventManager(auth()->user(), $event))
          <a class="dropdown-item" href="{{ route('backend.event.clothing.index', $event) }}"><i class="ti ti-shirt" aria-hidden="true"></i>Clothing setup</a>
        @endif
        @can('event-draw.view', $event)
          <a class="dropdown-item" href="{{ route('admin.events.transactions', $event) }}"><i class="ti ti-credit-card" aria-hidden="true"></i>Transactions</a>
        @endcan
        @can('event.manage', $event)
          <a class="dropdown-item" href="{{ route('convenor.show', $event->id) }}"><i class="ti ti-users" aria-hidden="true"></i>Event directors</a>
          <a class="dropdown-item" href="{{ route('admin.events.announcements', $event) }}"><i class="ti ti-megaphone" aria-hidden="true"></i>Announcements</a>
          @if(\App\Models\SiteSetting::disciplinarySystemEnabled())
            <a class="dropdown-item" href="{{ route('backend.events.disciplinary.index', $event) }}"><i class="ti ti-scale" aria-hidden="true"></i>Discipline &amp; incidents</a>
          @endif
        @endcan
        @if($event->series && (auth()->user()?->can('event-draw.view', $event) || auth()->user()?->can('event-category.manage', $event) || auth()->user()?->can('event.manage', $event)))
          <div class="dropdown-divider"></div>
          <h6 class="dropdown-header">Series</h6>
          <a class="dropdown-item" href="{{ route('series.show', $event->series) }}"><i class="ti ti-layers" aria-hidden="true"></i>{{ $event->series->name }}</a>
          @if(!$event->isTeam())
            <a class="dropdown-item" href="{{ route('ranking.series.list', $event->series) }}" target="_blank" rel="noopener"><i class="ti ti-printer" aria-hidden="true"></i>Print series rankings</a>
          @endif
        @endif
        @endif
      </div>
    </div>
  @endif
</x-backend.context-nav>
@if(request('schedule') === 'applied')
  <div class="alert alert-success" role="status">
    <strong>Schedule applied.</strong> Review each draw's order of play, then publish it when you are ready.
  </div>
@endif
