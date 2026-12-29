@extends('layouts.backend')
@section('title', 'Weekly Instagram wrap')
@section('content')
@include('backend.marketing.header')
@include('backend.marketing.instagram-post-tabs', ['kind' => 'weekly'])
<div class="card"><div class="card-body">
  <h2 class="h5">Weekly Instagram wrap</h2>
  <p>Drafts are prepared on Mondays, South African time.</p>
  <p><a href="{{ route('superadmin.marketing.instagram.scheduled', 'weekly-auto') }}">Preview the automatic Monday Wrap</a></p>
  <p>Instagram bio link <a href="{{ route('instagram-wrap.events') }}">{{ route('instagram-wrap.events') }}</a></p>
  <p><a href="{{ route('backend.player-performance.movements', $movementsFilters) }}">Review monthly rating movers privately</a></p>
  @if($archive || $previewUpcoming || $previewHistorical)
    <p><a href="{{ route('superadmin.marketing.instagram.index') }}">Back to current wrap</a></p>
  @elseif($upcomingDraft)
    <p><a href="{{ route('superadmin.marketing.instagram.index', ['preview' => 'next']) }}">Review upcoming draft</a></p>
  @endif
  @if($historicalWrap && ! $previewHistorical)
    <p><a href="{{ route('superadmin.marketing.instagram.index', ['preview' => 'recalculated']) }}">Review 14–20 December wrap</a></p>
  @endif
  @if(! $ready)
    <p role="status">The weekly wrap database migration is required.</p>
  @elseif(! $wrap)
    <form method="POST" action="{{ route('superadmin.marketing.instagram.generate') }}">
      @csrf
      <button class="btn btn-primary">Prepare this week’s draft</button>
    </form>
  @else
    @if($canReviewFullRankings && ! $showRankingsSidebar)
      <p><a class="btn btn-outline-primary" href="{{ route('superadmin.marketing.instagram.rankings', $wrap) }}#instagram-private-rankings">View full Red and Orange rankings</a></p>
    @endif
    <div class="row g-4">
    <div class="{{ $showRankingsSidebar ? 'col-12 col-lg-7 col-xl-8' : 'col-12' }}">
    <div class="row g-4">
      <div class="col-md-5">
        @if($graphicsEligible && ! $rankingsUnavailable && function_exists('imagejpeg'))
          <img class="img-fluid rounded" src="{{ route('superadmin.marketing.instagram.preview', $wrap) }}" alt="Cape Tennis Weekly Wrap graphic">
        @endif
      </div>
      <div class="col-md-7">
        <h3 class="h6">{{ $previewUpcoming ? 'Upcoming draft' : match($wrap->status) { 'published' => 'Published', 'publishing' => 'Awaiting Instagram confirmation', default => 'Draft' } }}</h3>
        @if(array_filter($wrap->content))
          <div class="mb-3" style="white-space: pre-line">{{ $caption }}</div>
        @else
          <p>There are no eligible updates in this draft.</p>
        @endif
        @if(! $graphicsEligible)
          <p role="status">The recalculated ratings are unavailable. Refresh the draft to check eligibility.</p>
        @endif
        @if((! $canReviewFullRankings || $publicationLayout) && ! $showRankingsSidebar && ! $previewUpcoming && $wrap->status === 'draft' && $connected && array_filter($wrap->content)
            && $graphicsEligible && (! $previewHistorical || isset($wrap->content['ratings'][0]['recalculated'])))
          <form method="POST" action="{{ route('superadmin.marketing.instagram.approve', $wrap) }}">
            @csrf
            <input type="hidden" name="preview" value="{{ \App\Http\Controllers\Backend\WeeklyInstagramWrapController::previewHash($wrap, $publicationLayout) }}">
            <button class="btn btn-primary">Approve and publish</button>
          </form>
        @elseif($wrap->status === 'publishing' && $connected)
          <form method="POST" action="{{ route('superadmin.marketing.instagram.check', $wrap) }}">
            @csrf
            <button class="btn btn-outline-primary">Check and complete publication</button>
          </form>
        @elseif(! $showRankingsSidebar && ! $previewUpcoming && ! $connected && $wrap->status !== 'published')
          <p role="status">Instagram publishing needs an HTTPS site, JPEG support and a configured account.</p>
        @endif
        @if(! $showRankingsSidebar && ! $previewUpcoming && $wrap->status === 'draft')
          <form class="mt-2" method="POST" action="{{ $previewHistorical ? route('superadmin.marketing.instagram.recalculate', $wrap) : route('superadmin.marketing.instagram.generate') }}">
            @csrf
            <button class="btn btn-outline-secondary">Refresh draft</button>
          </form>
        @endif
        @if(session('instagram_draft_feedback'))
          <p id="instagram-draft-feedback" class="alert alert-info mt-2 mb-0" role="status" style="scroll-margin-top: 9rem">
            {{ session('instagram_draft_feedback') }}
          </p>
        @endif
      </div>
    </div>
    @if(collect($wrap->content['ratings'])->contains(fn ($section) => isset($section['players'])))
      <div class="row g-3 mt-3">
        @foreach($wrap->content['ratings'] as $section)
          <div class="col-12 col-md-6 col-xl-4">
            @if(isset($reviewLayout[$section['label']]))
              @if($publicationLayout || $wrap->status !== 'draft')
                <img loading="lazy" class="img-fluid rounded" src="{{ route('superadmin.marketing.instagram.preview', ['wrap' => $wrap, 'slide' => $loop->iteration]) }}" alt="{{ $section['label'] }}">
              @endif
              @include('backend.marketing.instagram-review-slide', ['groups' => $reviewLayout[$section['label']]])
            @else
              <img loading="lazy" class="img-fluid rounded" src="{{ route('superadmin.marketing.instagram.preview', ['wrap' => $wrap, 'slide' => $loop->iteration]) }}" alt="{{ $section['label'] }}">
            <details class="mt-1"><summary>{{ $section['label'] }} text</summary>
              @foreach(collect($section['players'])->groupBy(fn ($player) => $player['gender'] ?? '') as $gender => $players)
                @if($gender)
                  <h4 class="h6 mt-2">{{ $gender }}</h4>
                @endif
                <ol>
                  @foreach($players as $player)
                    <li>{{ $player['name'] }} · {{ $player['value'] }}@if(! empty($player['low_confidence'])) <span class="text-muted">(low confidence)</span>@endif</li>
                  @endforeach
                </ol>
              @endforeach
              @if(! empty($section['estimates']))
                <h4 class="h6 mt-2">Low-confidence estimates</h4>
                <p class="mb-1">Selected and unranked</p>
                @foreach(collect($section['estimates'])->groupBy('gender') as $gender => $players)
                  <h5 class="h6">{{ $gender }}</h5>
                  <ul>
                    @foreach($players as $player)
                      <li>{{ $player['name'] }} · {{ $player['value'] }}</li>
                    @endforeach
                  </ul>
                @endforeach
              @endif
            </details>
            @endif
          </div>
        @endforeach
      </div>
    @endif
    </div>
    @if($showRankingsSidebar)
      @include('backend.marketing.instagram-rankings-sidebar')
    @endif
    </div>
  @endif
  @if($history->isNotEmpty())
    <h3 class="h6 mt-4">Recently published</h3>
    <ul class="mb-0">
      @foreach($history as $item)
      <li><a href="{{ route('superadmin.marketing.instagram.index', ['published_wrap' => $item->id]) }}">Week of {{ $item->week_of }}</a></li>
      @endforeach
    </ul>
  @endif
</div></div>
@endsection
