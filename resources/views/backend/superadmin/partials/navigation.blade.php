<ul class="menu-sub" data-sa-directory>
  <li class="menu-item">
    <a class="menu-link" @if(request()->routeIs('backend.superadmin.index')) aria-current="page" @endif href="{{ route('backend.superadmin.index') }}">
      <i class="ti ti-layout-dashboard me-2"></i>Dashboard
    </a>
  </li>
  @php
    $groups = \App\Support\SuperAdminNavigation::groups($items);
    $currentLink = \App\Support\SuperAdminNavigation::currentLink($items, $groups);
  @endphp
  @foreach($groups as $group => [$icon, $links])
    <li class="menu-item">
      <details name="sa-directory-group" @if(in_array($currentLink, $links, true)) open @endif>
        <summary><i class="ti ti-{{ $icon }} me-2"></i>{{ $group }}</summary>
        @foreach($links as $label => $href)
          @continue(($drawWorkspaceShell ?? false) && $label === 'Email issues')
          <a href="{{ $href }}" @if($currentLink === $href) aria-current="page" @endif>
            @if($label === 'Player ratings')
              <x-ctr-mark class="me-2" />
            @endif
            {{ $label }}
          </a>
        @endforeach
      </details>
    </li>
  @endforeach
</ul>
<style>
  #layout-menu [data-sa-directory] { max-height: 70dvh; overflow-y: auto; overscroll-behavior: contain; }
  #layout-menu [data-sa-directory] summary, #layout-menu [data-sa-directory] details a {
    display:flex; align-items:center; min-height:44px; padding:.5rem 1rem; color:inherit; cursor:pointer;
  }
  #layout-menu [data-sa-directory] summary::after { content:'+'; margin-left:auto; }
  #layout-menu [data-sa-directory] [open] summary::after { content:'−'; }
  #layout-menu [data-sa-directory] details a { padding-left:2rem; font-size:.88rem; }
  #layout-menu [data-sa-directory] :is(summary,a):hover, #layout-menu [data-sa-directory] [aria-current] {
    background:#eef3fb; color:#214a82;
  }
  @media(min-width:1200px) { #layout-menu.menu-horizontal [data-sa-directory] { width:17rem; } }
</style>
