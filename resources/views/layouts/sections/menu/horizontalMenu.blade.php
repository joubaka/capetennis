@php
$configData = Helper::appClasses();
@endphp
<style>
  #layout-menu > .horizontal-menu-shell {
    max-width: 1180px;
    margin-inline: auto;
    width: 100%;
  }
  #layout-menu.menu-horizontal .menu-inner { align-items: center; }

  @media (max-width: 1199.98px) {
    #layout-menu > .horizontal-menu-shell {
      max-width: none;
    }
    .layout-horizontal #layout-menu[data-draw-workspace-menu] {
      top: var(--draw-menu-navbar-bottom, 4rem) !important;
      height: calc(100dvh - var(--draw-menu-navbar-bottom, 4rem)) !important;
      max-height: calc(100dvh - var(--draw-menu-navbar-bottom, 4rem)) !important;
      padding-block: 0 !important;
    }
    .layout-horizontal #layout-menu[data-draw-workspace-menu] .horizontal-menu-shell {
      padding-inline: 0 !important;
    }
    .layout-horizontal #layout-menu[data-draw-workspace-menu] .menu-inner {
      max-height: calc(100dvh - var(--draw-menu-navbar-bottom, 4rem)) !important;
      width: 100% !important;
      align-items: stretch !important;
    }
    .layout-horizontal #layout-menu[data-draw-workspace-menu] .menu-item {
      min-width: 0;
      max-width: 100%;
      align-self: stretch;
    }
    .layout-horizontal #layout-menu[data-draw-workspace-menu] .menu-link {
      margin-inline: 0 !important;
      max-width: 100%;
    }
    .layout-horizontal #layout-menu[data-draw-workspace-menu] .menu-sub {
      position: static !important;
      margin-inline: 0 !important;
      width: 100% !important;
      transform: none !important;
    }
    .layout-horizontal #layout-menu[data-draw-workspace-menu] .menu-item.open > .menu-sub { display: flex !important; }
    .layout-horizontal #layout-menu[data-draw-workspace-menu] .menu-item:not(.open) > .menu-sub { display: none !important; }
    .layout-horizontal #layout-menu[data-draw-workspace-menu] .menu-sub .menu-link::before { display: none !important; }
  }
</style>
<!-- Horizontal Menu -->
<aside id="layout-menu" class="layout-menu-horizontal menu-horizontal menu bg-menu-theme flex-grow-0" aria-label="Primary navigation" @if($drawWorkspaceShell ?? false) data-draw-workspace-menu @endif>
  <div class="horizontal-menu-shell {{$containerNav}} d-flex h-100">
    <ul class="menu-inner">
      @php
        $currentRouteName = Route::currentRouteName() ?? '';
        $menuItemIsActive = static function ($item) use ($currentRouteName): bool {
          $slugs = is_array($item->slug) ? $item->slug : [$item->slug];

          foreach ($slugs as $slug) {
            if ($slug === $currentRouteName || (isset($item->submenu) && $slug !== '' && str_starts_with($currentRouteName, $slug))) {
              return true;
            }
          }

          return false;
        };
      @endphp
      @if(($drawWorkspaceShell ?? false) && isset($drawWorkspaceEvent))
      <li class="menu-item">
        <a href="{{ route('admin.events.overview', $drawWorkspaceEvent) }}" class="menu-link"><i class="menu-icon ti ti-calendar-event" aria-hidden="true"></i><div>Event overview</div></a>
      </li>
      <li class="menu-item active">
        <a href="{{ route('headOffice.show', $drawWorkspaceEvent) }}" class="menu-link"><i class="menu-icon ti ti-tournament" aria-hidden="true"></i><div>Draws</div></a>
      </li>
      @can('event.manage', $drawWorkspaceEvent)
      <li class="menu-item">
        <a href="{{ route('backend.event-venue-schedule.index', ['event' => $drawWorkspaceEvent->id]) }}" class="menu-link"><i class="menu-icon ti ti-calendar" aria-hidden="true"></i><div>Event schedule</div></a>
      </li>
      @endcan
      <li class="menu-item" data-draw-app-menu>
        <a href="javascript:void(0);" class="menu-link menu-toggle"><i class="menu-icon ti ti-apps" aria-hidden="true"></i><div>App menu</div></a>
        <ul class="menu-sub">
      @endif
      @if($showAdminHome ?? false)
      <li class="menu-item {{ $currentRouteName === 'backend.dashboard' ? 'active' : '' }}">
        <a href="{{ route('backend.dashboard') }}" class="menu-link" @if($currentRouteName === 'backend.dashboard') aria-current="page" @endif>
          <i class="menu-icon ti ti-layout-dashboard"></i>
          <div>Admin home</div>
        </a>
      </li>
      @endif
      @foreach ($menuData[1]->menu as $menu)
      @continue(($menu->playerPlusMarketing ?? false) && !app(\App\Services\Performance\PlayerRatingAccess::class)->allowsMarketing(auth()->user()))

      {{-- active menu method --}}
      @php($activeClass = $menuItemIsActive($menu) ? 'active' : null)

      {{-- main menu --}}

      @can('super-user')
      @if($menu->menuLevel == 'super' || $menu->menuLevel == 'all')
      <li class="menu-item {{$activeClass}}" @if($menu->menuLevel == 'super') data-super-admin-only @endif>
        <a href="{{ isset($menu->url) ? url($menu->url) : 'javascript:void(0);' }}" class="{{ isset($menu->submenu) ? 'menu-link menu-toggle' : 'menu-link' }}" @if($activeClass && !isset($menu->submenu)) aria-current="page" @endif @if (isset($menu->target) and !empty($menu->target)) target="_blank" @endif>
          @if(($menu->slug ?? null) === 'ctr.index')
          <x-ctr-mark class="me-2" />
          @elseif(isset($menu->icon))
          <i class="{{ $menu->icon }}"></i>
          @endif
          <div>{{ isset($menu->name) ? __($menu->name) : '' }}</div>
        @if($menu->playerPlusMarketing ?? false)<x-player-plus-coming-soon class="ms-2" />@endif
        </a>

        {{-- submenu --}}
        @isset($menu->submenu)
        @if($menu->name === 'Super Admin')
          @include('backend.superadmin.partials.navigation', ['items' => $menu->submenu])
        @else
          @include('layouts.sections.menu.submenu',['menu' => $menu->submenu])
        @endif
        @endisset
      </li>
      @endif
      @else
      @if($menu->menuLevel == 'all')
      <li class="menu-item {{$activeClass}}">
        <a href="{{ isset($menu->url) ? url($menu->url) : 'javascript:void(0);' }}" class="{{ isset($menu->submenu) ? 'menu-link menu-toggle' : 'menu-link' }}" @if($activeClass && !isset($menu->submenu)) aria-current="page" @endif @if (isset($menu->target) and !empty($menu->target)) target="_blank" @endif>
          @if(($menu->slug ?? null) === 'ctr.index')
          <x-ctr-mark class="me-2" />
          @elseif(isset($menu->icon))
          <i class="{{ $menu->icon }}"></i>
          @endif
          <div>{{ isset($menu->name) ? __($menu->name) : '' }}</div>
        @if($menu->playerPlusMarketing ?? false)<x-player-plus-coming-soon class="ms-2" />@endif
        </a>

        {{-- submenu --}}
        @isset($menu->submenu)
        @include('layouts.sections.menu.submenu',['menu' => $menu->submenu])
        @endisset
      </li>
      @endif
      @endcan
      @endforeach
      @if(($drawWorkspaceShell ?? false) && isset($drawWorkspaceEvent))
        @can('event.create')
        <li class="menu-item"><a href="{{ route('backend.events.create') }}" class="menu-link"><i class="menu-icon ti ti-plus" aria-hidden="true"></i><div>New Event</div></a></li>
        @endcan
        </ul>
      </li>
      @endif
    </ul>
  </div>
</aside>
<!--/ Horizontal Menu -->
