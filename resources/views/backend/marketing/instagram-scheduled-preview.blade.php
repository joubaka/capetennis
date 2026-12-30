@extends('layouts.backend')
@section('title', $title)

@push('page-styles')
<style>
  .scheduled-instagram-track {
    display: grid; grid-auto-flow: column; grid-auto-columns: 100%; gap: .75rem;
    overflow-x: auto; overscroll-behavior-x: contain; scroll-snap-type: x mandatory;
    max-width: 32rem; margin-inline: auto; padding-bottom: .25rem;
  }
  .scheduled-instagram-slide { scroll-snap-align: start; scroll-margin-top: 7rem; min-width: 0; }
  .scheduled-instagram-slide img { display: block; width: 100%; height: auto; border-radius: .65rem; }
  .scheduled-instagram-jumps { display: flex; flex-wrap: wrap; justify-content: center; gap: .4rem; }
  .scheduled-instagram-jumps a { min-width: 2.5rem; min-height: 2.5rem; display: grid; place-items: center; }
  .scheduled-instagram-caption { max-width: 32rem; margin-inline: auto; }
  .scheduled-instagram-caption-text { white-space: pre-wrap; overflow-wrap: anywhere; }
  .movers-preview { container-type: inline-size; }
  .movers-picker { width: min(100%, 23rem); }
  .movers-picker .form-select { min-width: 0; flex: 1; }
  .movers-summary { background: #f3f7fa; border-radius: .75rem; padding: 1rem; color: #253d55; }
  .movers-summary .badge { background: #e0e9f6; color: #234568; }
  .movers-summary .badge[data-state="Ready"], .movers-summary .badge[data-state="Published"] { background: #d6f2e9; color: #095d48; }
  .movers-summary .badge[data-state="Blocked"] { background: #ffe5df; color: #912f20; }
  .movers-content { display: grid; gap: 1.25rem; grid-template-columns: minmax(0, 1fr); }
  .movers-content .scheduled-instagram-track { border: 1px solid #dce4ee; border-radius: .75rem; }
  .movers-content .scheduled-instagram-slide figcaption { padding: 0 .75rem .5rem; }
  .movers-content .scheduled-instagram-caption { width: 100%; }
  @container (min-width: 43rem) {
    .movers-content { grid-template-columns: minmax(0, 1.35fr) minmax(0, 1fr); align-items: start; }
  }
</style>
@endpush

@section('content')
@include('backend.marketing.header')
@include('backend.marketing.instagram-post-tabs', ['kind' => $kind])

<div class="row g-3">
  <div class="{{ $saved->isEmpty() ? 'col-12' : 'col-12 col-lg-8' }}">
    <article class="card">
      <div class="card-body">
        @php
          $scheduleUrl = route('superadmin.marketing.instagram.scheduled', $kind);
          $monthly = $kind === 'monthly';
          $selectedPeriod = $period->format($monthly ? 'Y-m' : 'Y-m-d');
          $options = $monthly ? $months : $weeks;
          $periodLabel = match ($kind) {
              'monthly' => $period->format('F Y'),
              'friday' => $period->format('j M').' – '.$period->addDays(6)->format('j M Y'),
              default => $period->subWeek()->format('j M').' – '.$period->subDay()->format('j M Y'),
          };
        @endphp
          <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
            <div>
              <h2 class="h5 mb-1">{{ $title }}</h2>
              <p class="small text-muted mb-0">{{ $post?->exists ? 'Saved post' : 'Preview from current data' }} · {{ $periodLabel }}</p>
              @if($kind === 'weekly-auto')
                <a class="d-inline-block mt-2" href="{{ route('superadmin.marketing.instagram.index') }}">Manage manual drafts</a>
              @endif
            </div>
            <form method="get" action="{{ $scheduleUrl }}" class="movers-picker">
              <label for="instagram-period" class="form-label">{{ $monthly ? 'Previous months' : 'Previous weeks' }}</label>
              <div class="d-flex gap-2">
                <select id="instagram-period" name="{{ $monthly ? 'month' : 'week' }}" class="form-select">
                  @if(!isset($options[$selectedPeriod]))
                    <option disabled selected>{{ $periodLabel }} · Saved</option>
                  @endif
                  @foreach($options as $key => $label)
                    <option value="{{ $key }}" @selected($key === $selectedPeriod)>{{ $label }}{{ $loop->first ? ' · Upcoming' : '' }}</option>
                  @endforeach
                </select>
                <button type="submit" class="btn btn-outline-primary">View</button>
              </div>
            </form>
          </div>
          <section class="movers-summary mb-3" aria-label="Publishing status">
            <div class="d-flex align-items-center flex-wrap gap-2 mb-1">
              <h3 class="h6 mb-0">{{ $isUpcoming ? 'Upcoming post' : 'Post history' }} · {{ $publishDate->format('j F Y') }}</h3>
              <span class="badge" data-state="{{ $status }}">{{ $status }}</span>
            </div>
            @if($isUpcoming)
              <p class="small mb-1">08:00–09:00 SAST</p>
            @endif
            <p class="mb-0">{{ $detail }}</p>
            @if(!$isUpcoming || request()->has('post'))
              <a class="d-inline-block mt-2" href="{{ $scheduleUrl }}">Back to upcoming post</a>
            @endif
          </section>

        @if($caption !== null)
          <div class="movers-preview"><div class="movers-content"><div>
          <div class="scheduled-instagram-track" role="region" aria-label="Swipeable Instagram slides" tabindex="0">
            @foreach($slides as $slide)
              <figure id="scheduled-instagram-slide-{{ $loop->iteration }}" class="scheduled-instagram-slide m-0">
                @if($slide['image'])
                  <img src="{{ $slide['image'] }}" alt="{{ $slide['label'] }}" width="1080" height="1080">
                @else
                  <p class="p-3 mb-0">Image preview unavailable. Check the server’s graphics support.</p>
                @endif
                <figcaption class="small text-muted mt-2">{{ $slide['label'] }} · {{ $loop->iteration }} / {{ $loop->count }}</figcaption>
                @if($slide['image'])
                  <a class="small" download="cape-tennis-{{ $kind }}-{{ $loop->iteration }}.jpg" href="#" onclick="this.href=this.closest('figure').querySelector('img').src">Download graphic</a>
                @endif
              </figure>
            @endforeach
          </div>
          @if(count($slides) > 1)
            <nav class="scheduled-instagram-jumps mt-2" aria-label="Jump to a slide">
              @foreach($slides as $slide)
                <a class="btn btn-outline-secondary btn-sm" href="#scheduled-instagram-slide-{{ $loop->iteration }}"
                   aria-label="Slide {{ $loop->iteration }} · {{ $slide['label'] }}">{{ $loop->iteration }}</a>
              @endforeach
            </nav>
          @endif
          </div>
          <section class="scheduled-instagram-caption" aria-label="Instagram caption">
            <h3 class="h6">Instagram caption</h3>
            <p class="scheduled-instagram-caption-text mb-0">{{ $caption }}</p>
          </section>
          </div></div>
        @else
          <p role="status" class="mb-0">{{ $emptyMessage }}</p>
        @endif
      </div>
    </article>
  </div>

  @if($saved->isNotEmpty())
    <aside class="col-12 col-lg-4" aria-label="Saved Instagram posts">
      <div class="card"><div class="card-body">
        <h2 class="h6">Saved posts</h2>
        <a href="{{ route('superadmin.marketing.instagram.scheduled', ['kind' => $kind]) }}" class="d-block mb-2">Preview from current data</a>
        <div class="list-group">
          @foreach($saved as $entry)
            <a class="list-group-item list-group-item-action"
               href="{{ route('superadmin.marketing.instagram.scheduled', ['kind' => $kind, 'post' => $entry->id]) }}"
               @if($post?->is($entry)) aria-current="page" @endif>
              <span class="d-block">{{ \Carbon\CarbonImmutable::parse($entry->{$dateColumn})->format($kind === 'monthly' ? 'F Y' : '\\W\\e\\e\\k \\o\\f j M Y') }}</span>
              <span class="small text-muted">{{ match($entry->status) {
                  'published' => 'Published',
                  'publishing' => 'Awaiting Instagram confirmation',
                  default => 'Saved draft',
              } }}</span>
            </a>
          @endforeach
        </div>
      </div></div>
    </aside>
  @endif
</div>
@endsection
