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
</style>
@endpush

@section('content')
@include('backend.marketing.header')
@include('backend.marketing.instagram-post-tabs', ['kind' => $kind])

<div class="row g-3">
  <div class="{{ $saved->isEmpty() ? 'col-12' : 'col-12 col-lg-8' }}">
    <article class="card">
      <div class="card-body">
        <h2 class="h5 mb-3">{{ $title }}</h2>

        @if($post?->exists)
          <p class="small text-muted mb-1">{{ match($post->status) {
              'published' => 'Published',
              'publishing' => 'Awaiting Instagram confirmation',
              default => 'Saved draft',
          } }}</p>
        @else
          <p class="small text-muted mb-1">Preview from current data</p>
        @endif
        <h3 class="h6">{{ match ($kind) {
            'monthly' => $period->format('F Y'),
            'friday' => $period->format('j M').' – '.$period->addDays(6)->format('j M Y'),
            default => $period->subWeek()->format('j M').' – '.$period->subDay()->format('j M Y'),
        } }}</h3>

        @if($caption !== null)
          <div class="scheduled-instagram-track" role="region" aria-label="Swipeable Instagram slides" tabindex="0">
            @foreach($slides as $slide)
              <figure id="scheduled-instagram-slide-{{ $loop->iteration }}" class="scheduled-instagram-slide m-0">
                @if($slide['image'])
                  <img src="{{ $slide['image'] }}" alt="{{ $slide['label'] }}" width="1080" height="1080">
                @endif
                <figcaption class="small text-muted mt-2">{{ $slide['label'] }} · {{ $loop->iteration }} / {{ $loop->count }}</figcaption>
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
          <section class="scheduled-instagram-caption border-top mt-3 pt-3" aria-label="Instagram caption">
            <h3 class="h6">Instagram caption</h3>
            <p class="scheduled-instagram-caption-text mb-0">{{ $caption }}</p>
          </section>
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
