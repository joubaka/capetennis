@isset($pageConfigs)
{!! Helper::updatePageConfig($pageConfigs) !!}
@endisset
@php
$configData = Helper::appClasses();
@endphp

@extends('layouts/commonMaster' )
@php

$menuHorizontal = true;
$navbarFull = true;

/* Display elements */
$isNavbar = ($isNavbar ?? true);
$isMenu = ($isMenu ?? true);
$isFlex = ($isFlex ?? false);
$isFooter = ($isFooter ?? true);
$customizerHidden = ($customizerHidden ?? '');
$pricingModal = ($pricingModal ?? false);

/* HTML Classes */
$menuFixed = (isset($configData['menuFixed']) ? $configData['menuFixed'] : '');
$navbarFixed = (isset($configData['navbarFixed']) ? $configData['navbarFixed'] : '');
$footerFixed = (isset($configData['footerFixed']) ? $configData['footerFixed'] : '');
$menuCollapsed = (isset($configData['menuCollapsed']) ? $configData['menuCollapsed'] : '');

/* Content classes */
$container = ($container ?? 'container-xxl');
$containerNav = ($containerNav ?? 'container-xxl');

@endphp

@section('layoutContent')
<div class="layout-wrapper layout-navbar-full layout-horizontal layout-without-menu">
  <div class="layout-container">

    <!-- BEGIN: Navbar-->
    @if ($isNavbar)
    @include('layouts/sections/navbar/navbar')
    @endif
    <!-- END: Navbar-->


    <!-- Layout page -->
    <div class="layout-page">

      <!-- Content wrapper -->
      <div class="content-wrapper">

        @if ($isMenu)
        @include('layouts/sections/menu/horizontalMenu')

        @endif

        <!-- Content -->
        @if ($isFlex)
        <div class="{{$container}} d-flex align-items-stretch flex-grow-1 p-0" @if(auth()->user()?->hasRole('super-user') && app(\App\Support\SuperAdminControls::class)->exclusive(request()->route())) data-super-admin-page @endif>

        @else

          <div class="{{$container}} flex-grow-1 container-p-y" @if(auth()->user()?->hasRole('super-user') && app(\App\Support\SuperAdminControls::class)->exclusive(request()->route())) data-super-admin-page @endif>
            @endif

            @yield('content')

            <!-- pricingModal -->
            @if ($pricingModal)
            @include('_partials/_modals/modal-pricing')
            @endif
            <!--/ pricingModal -->

          </div>
          <!-- / Content -->

          {{-- Keep the menu adjacent to content: the theme uses an adjacent-sibling spacing rule. --}}
          @if ($isMenu)
        <script>
          (function () {
            const toggle = document.querySelector('.mobile-horizontal-menu-toggle');
            const layout = document.querySelector('.layout-horizontal');
            const menu = document.getElementById('layout-menu');

            if (!toggle || !layout || !menu || toggle.dataset.menuReady === 'true') return;
            toggle.dataset.menuReady = 'true';

            const positionDrawMenu = function () {
              if (!menu.hasAttribute('data-draw-workspace-menu')) return;
              const navbar = document.getElementById('layout-navbar');
              if (navbar) menu.style.setProperty('--draw-menu-navbar-bottom', Math.max(0, navbar.getBoundingClientRect().bottom) + 'px');
            };

            const closeMenu = function () {
              layout.classList.remove('mobile-menu-open');
              document.documentElement.classList.remove('layout-menu-expanded');
              toggle.setAttribute('aria-expanded', 'false');
              toggle.setAttribute('aria-label', 'Open navigation menu');
            };

            toggle.addEventListener('click', function (event) {
              event.preventDefault();
              event.stopPropagation();
              positionDrawMenu();
              const open = layout.classList.toggle('mobile-menu-open');
              document.documentElement.classList.toggle('layout-menu-expanded', open);
              toggle.setAttribute('aria-expanded', String(open));
              toggle.setAttribute('aria-label', open ? 'Close navigation menu' : 'Open navigation menu');
              if (open) {
                window.requestAnimationFrame(() => menu.querySelector('a, button')?.focus());
              }
            });

            document.addEventListener('click', function (event) {
              if (layout.classList.contains('mobile-menu-open') && !menu.contains(event.target) && !toggle.contains(event.target)) {
                closeMenu();
              }
            });

            menu.addEventListener('click', function (event) {
              if (event.target.closest('a:not(.menu-toggle)')) closeMenu();
            });

            // The theme changes menu modes at its breakpoint; keep the contextual
            // drawer's nested toggles deterministic while the drawer is open.
            menu.addEventListener('click', function (event) {
              if (!menu.hasAttribute('data-draw-workspace-menu') || window.innerWidth >= 1200) return;
              const trigger = event.target.closest('a.menu-toggle');
              if (!trigger || !menu.contains(trigger)) return;
              event.preventDefault();
              event.stopImmediatePropagation();
              const expanded = trigger.getAttribute('aria-expanded') !== 'true';
              trigger.parentElement.classList.toggle('open', expanded);
              trigger.setAttribute('aria-expanded', String(expanded));
            }, true);

            document.addEventListener('keydown', function (event) {
              if (event.key === 'Escape' && layout.classList.contains('mobile-menu-open')) {
                closeMenu();
                toggle.focus();
              }
              if (event.key === 'Tab' && layout.classList.contains('mobile-menu-open')) {
                const focusable = [...menu.querySelectorAll('a[href], details > summary, button:not([disabled]), [tabindex]:not([tabindex="-1"])')]
                  .filter(element => element.offsetParent !== null);
                if (!focusable.length) return;
                const first = focusable[0];
                const last = focusable[focusable.length - 1];
                if (event.shiftKey && document.activeElement === first) {
                  event.preventDefault();
                  last.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                  event.preventDefault();
                  first.focus();
                }
              }
            });

            window.addEventListener('resize', function () {
              if (window.innerWidth >= 1200) closeMenu();
              else positionDrawMenu();
            });
          })();
        </script>
          @endif

          <!-- Footer -->
          @if ($isFooter)
          @include('layouts/sections/footer/footer')
          @endif
          <!-- / Footer -->
          <div class="content-backdrop fade"></div>
        </div>
        <!--/ Content wrapper -->
      </div>
      <!-- / Layout page -->
    </div>
    <!-- / Layout Container -->

    @if ($isMenu)
    <!-- Overlay -->
    <div class="layout-overlay layout-menu-toggle"></div>
    @endif
    <!-- Drag Target Area To SlideIn Menu On Small Screens -->
    <div class="drag-target"></div>
  </div>
  <!-- / Layout wrapper -->
  @endsection
