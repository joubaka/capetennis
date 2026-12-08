@php
  $eventWorkspaceIcon = $eventWorkspaceIcon ?? 'ti-trophy';
  $eventWorkspaceSubtitle = $eventWorkspaceSubtitle ?? null;
  $eventWorkspaceHomeUrl = $eventWorkspaceHomeUrl ?? route('admin.events.overview', $event);
  $eventWorkspaceShowHome = $eventWorkspaceShowHome ?? true;
  $eventDashboardProfile = \App\Support\EventDashboardProfile::forEvent($event);
  $eventSetupCopy = \App\Support\EventSetupPresentation::forEvent($event);
@endphp
<div class="event-workspace-chrome no-print" data-super-admin-shared>
  <x-backend.page-header
    :title="$event->name"
    eyebrow="Tournament workspace"
    :subtitle="$eventWorkspaceSubtitle"
    :icon="$eventWorkspaceIcon">
    <x-slot:meta>
      <span class="badge bg-label-primary text-wrap text-start" title="{{ $eventSetupCopy['description'] }}" data-event-dashboard-profile="{{ $eventDashboardProfile->key }}">{{ $eventSetupCopy['label'] }}</span>
      @if($event->isCtrCertified())<span class="badge bg-success">CTR Certified</span>@endif
      @if($event->start_date)
        <span><i class="ti ti-calendar-event me-1" aria-hidden="true"></i>{{ $event->start_date->format('d M Y') }}</span>
      @endif
      @if($event->venue_name)<span><i class="ti ti-map-pin me-1" aria-hidden="true"></i>{{ $event->venue_name }}</span>@endif
      @if($event->status_label)<span class="badge bg-label-primary">{{ $event->status_label }}</span>@endif
    </x-slot:meta>
    <x-slot:actions>
      @if($eventWorkspaceCollapseActions ?? false)
        <button type="button" class="event-workspace-action d-md-none w-100" data-bs-toggle="collapse"
                data-bs-target="#event-overview-actions-{{ $event->id }}" aria-controls="event-overview-actions-{{ $event->id }}" aria-expanded="false">
          <i class="ti ti-adjustments" aria-hidden="true"></i><span>Event actions</span>
        </button>
        <div class="collapse d-md-block event-workspace-collapsible-actions" id="event-overview-actions-{{ $event->id }}">
          <div class="d-flex flex-wrap gap-2">
      @endif
      @if(auth()->check() && (auth()->user()->hasRole('super-user') || (auth()->user()->hasRole('admin') && auth()->user()->is_event_admin($event->id))))
      <a class="event-workspace-action" href="{{ route('admin.events.payout-requests', $event) }}"><i class="ti ti-cash" aria-hidden="true"></i><span>Request payment / complete event</span></a>
      @endif
      @if($event->isCamp() && auth()->check() && (auth()->user()->hasRole('super-user') || (auth()->user()->hasRole('admin') && auth()->user()->is_event_admin($event->id))))
      <form method="POST" action="{{ route('backend.camps.attach', $event) }}">@csrf<button class="event-workspace-action" type="submit"><span>Camp settings & invitations</span></button></form>
      @endif
      @can('event.manage', $event)
        @if(auth()->user()?->hasRole('super-user') && config('event-assistant.enabled', true))
          <button type="button" class="event-workspace-action" data-super-admin-only data-event-assistant-open aria-controls="event-assistant-panel" aria-expanded="false">
            <i class="ti ti-message-circle" aria-hidden="true"></i><span>Ask assistant</span>
          </button>
        @endif
      @endcan
      @unless($rosterOnly ?? false)
      @if($event->isTeam())
      @can('event.manage', $event)
      <a class="event-workspace-action" href="{{ route('backend.selection-import.index', $event) }}"><i class="ti ti-download" aria-hidden="true"></i><span>Import team + reserves</span></a>
      @endcan
      @endif
      @if(!($eventWorkspaceRegionalOnly ?? false) && auth()->check() && app(\App\Services\EventCommunicationService::class)->managesWholeEvent($event, auth()->user()))
      <a class="event-workspace-action" href="{{ route('backend.event-communications.index', ['event' => $event, 'wrap_up' => 1]) }}"><i class="ti ti-mail" aria-hidden="true"></i><span>Send summary to all players</span></a>
      @endif
      <a class="event-workspace-action" href="{{ route('events.show', $event) }}" target="_self">
        <i class="ti ti-world" aria-hidden="true"></i>
        <span>Public page</span>
      </a>
      @if($eventWorkspaceShowHome)
        <a class="event-workspace-action" href="{{ $eventWorkspaceHomeUrl }}">
          <i class="ti ti-home" aria-hidden="true"></i>
          <span>Event home</span>
        </a>
      @endif
      @endunless
      @if($eventWorkspaceCollapseActions ?? false)
          </div>
        </div>
      @endif
    </x-slot:actions>
  </x-backend.page-header>
  @include('backend.event.partials.workspace-nav')
</div>
@can('event.manage', $event)
  @if(auth()->user()?->hasRole('super-user') && config('event-assistant.enabled', true))
    @include('backend.event.partials.assistant')
  @endif
@endcan
@if(session('schedule_adaptation_warning'))
  <div class="alert alert-warning mb-3" role="status">
    {{ session('schedule_adaptation_warning') }}
    @can('event.manage', $event)
      <a class="alert-link ms-1" href="{{ route('backend.event-venue-schedule.index', $event) }}">Review updated schedule</a>
    @endcan
  </div>
@endif
