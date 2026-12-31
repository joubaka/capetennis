@extends('layouts.backend')
@section('title', 'Instagram growth')
@push('page-styles')
<style>
.ig-growth {color:#193449; min-width:0}
.ig-growth .ig-panel {background:#fff; border:1px solid #dce5ea; border-radius:16px; padding:clamp(14px,2vw,24px); min-width:0}
.ig-growth .ig-metrics {display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:12px}
.ig-growth .ig-metrics strong {display:block; font-size:clamp(1.35rem,3vw,2rem); line-height:1.4; overflow-wrap:anywhere}
.ig-growth .ig-primary {background:#113e49;color:white}
.ig-growth .ig-primary strong {color:#cffc7a}
.ig-growth .ig-chart {display:flex;gap:5px;height:105px;align-items:end;border-bottom:1px solid #dce5ea}
.ig-growth .ig-chart span {flex:1; background:#168478;border-radius:4px 4px 0 0;max-width:42px}
.ig-growth .ig-chart span:last-child {background:#113e49}
.ig-growth .ig-plan {display:grid;grid-template-columns:4rem 1fr;gap:12px;padding:12px 0;border-top:1px solid #edf1f3}
.ig-growth .ig-plan a {display:block}
.ig-growth .ig-placement {display:grid;grid-template-columns:minmax(0,1fr) auto;gap:.25rem .75rem;padding:.4rem 0;font-variant-numeric:tabular-nums}
.ig-growth .ig-placement progress {grid-column:1/-1;width:100%;height:6px;accent-color:#168478}
@media(max-width:800px){.ig-growth .ig-metrics{grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}}
</style>
@endpush
@section('content')
@include('backend.marketing.header')
<div class="ig-growth">
  <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
      <h2 class="h4 mb-1">Instagram growth</h2>
      <a href="https://www.instagram.com/{{ $username }}/" target="_blank" rel="noopener noreferrer">{{ '@'.$username }} ↗</a>
      <small> · {{ filled(config('instagram.token')) ? 'Daily at 18:02 SAST' : 'Daily sync paused · connect Instagram' }}</small>
    </div>
    <form method="post" action="{{ route('superadmin.marketing.growth.sync') }}" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Refreshing…'">
      @csrf
      <button class="btn btn-primary">Refresh now</button>
    </form>
  </div>
  @if(!$latest)
    <p class="alert alert-info">Refresh to collect your first follower count. The seven-day comparison needs readings exactly a week apart.</p>
  @else
    <p class="small">Last snapshot {{ $latest->snapshot_date }} @if($latest->snapshot_date < $today->subDay()->toDateString()) · <strong>Overdue. Check the scheduler and Instagram connection.</strong> @endif</p>
  @endif
  <div class="ig-metrics mb-3">
    <div class="ig-panel ig-primary">Followers<strong>{{ $latest ? number_format($latest->followers) : '—' }}</strong></div>
    <div class="ig-panel">7-day change<strong>{{ $change === null ? '—' : sprintf('%+d', $change) }}</strong></div>
    <div class="ig-panel">Total posts<strong>{{ $latest?->media_count ?? '—' }}</strong></div>
    <div class="ig-panel">Link clicks<strong>{{ $username === 'capetennis1' ? number_format($clicks) : '—' }}</strong><small>{{ $username === 'capetennis1' ? 'Last 7 days' : 'Only tracked for @capetennis1' }}</small></div>
  </div>
  <div class="row g-3">
    <div class="col-xl-8">
      @if($username === 'capetennis1')
        <section class="ig-panel mb-3">
          <h3 class="h5 mb-1">Clicks by placement</h3>
          <p class="small mb-2">{{ $today->subDays(6)->format('j M') }} – {{ $today->format('j M') }} · Includes QR scans</p>
          @foreach($placements->filter() as $label => $count)
            <div class="ig-placement">
              <span>{{ $label }}</span><strong>{{ number_format($count) }}</strong>
              <progress aria-label="{{ $label }} share of clicks" max="{{ $clicks }}" value="{{ $count }}"></progress>
            </div>
          @endforeach
          @if($placements->containsStrict(0))
            <details class="my-2">
              <summary>Placements with no clicks ({{ $placements->countBy()->get(0) }})</summary>
              @foreach($placements->reject() as $label => $count)
                <div class="small py-1">{{ $label }}</div>
              @endforeach
            </details>
          @endif
          <p class="small mb-0 mt-2">Repeat visits and automated previews may count. Instagram does not identify which clicks led to follows.</p>
        </section>
      @endif
      @if($trend->isNotEmpty())
        <section class="ig-panel mb-3">
          <h3 class="h5 mb-1">Followers · last 30 days</h3>
          <div class="ig-chart" aria-hidden="true">
            @foreach($trend as $date => $point)
              <span title="{{ $date }} · {{ $point->followers }}" style="height:{{ 100*$point->followers/max(1,$trend->max('followers')) }}%"></span>
            @endforeach
          </div>
          <div class="d-flex justify-content-between small my-2"><span>{{ $trend->first()->snapshot_date }}</span><span>{{ $trend->count() }} recorded days</span></div>
          <details><summary>Daily counts</summary>
            @foreach($trend as $date => $point)
              <div class="d-flex justify-content-between border-bottom py-1">{{ $date }}<strong>{{ $point->followers }}</strong></div>
            @endforeach
          </details>
        </section>
      @endif
      <section class="ig-panel">
        <h3 class="h5">Recent posts by reach</h3>
        @if($posts->isNotEmpty())
          <p class="small">Up to 12 posts · measured {{ $media->snapshot_date }} · — means unavailable</p>
          @if($posts->first()['reach'] === null)
            <p>Check Instagram Insights access for reach, shares and saves.</p>
          @endif
          <div class="table-responsive">
            <table class="table table-sm text-nowrap">
              <thead><tr><th>Post</th><th>Reach</th><th>Shares</th><th>Saves</th><th>Likes</th><th>Comments</th><th>Interactions</th></tr></thead>
              <tbody>
              @foreach($posts as $post)
                <tr><td>
                  @if($post['permalink'])<a target="_blank" rel="noopener noreferrer" href="{{ $post['permalink'] }}">@endif
                  {{ $post['timestamp'] ? \Carbon\CarbonImmutable::parse($post['timestamp'])->setTimezone('Africa/Johannesburg')->format('j M Y') : '#'.$post['id'] }}
                  {{ ['CAROUSEL_ALBUM'=>'Carousel','IMAGE'=>'Photo','VIDEO'=>'Video'][$post['media_type']] }}
                  @if($post['permalink']) ↗</a>@endif
                </td>
                @foreach(['reach','shares','saved','like_count','comments_count','total_interactions'] as $metric)
                  <td>{{ $post[$metric] ?? '—' }}</td>
                @endforeach
                </tr>
              @endforeach
              </tbody>
            </table>
          </div>
        @else
          <p class="mb-0">{{ $media ? 'No posts found.' : 'No media data yet. Check media permissions if a refresh only returns followers.' }}</p>
        @endif
      </section>
    </div>
    <div class="col-xl-4">
      @include('backend.marketing.instagram-poster')
      <details class="ig-panel mb-3">
        <summary>Instagram-only Story polls</summary>
        <p class="small mt-2">Drafts for the Instagram poll sticker</p>
        <strong>Match point. You get a short ball. What’s your move?</strong>
        <p>Go down the line / Angle it crosscourt</p>
        <strong>You win the toss on a windy day. What do you choose?</strong>
        <p>Serve first / Pick my end</p>
        <strong>Which highlight should we feature next?</strong>
        <p class="mb-0">Best rally / Biggest comeback</p>
      </details>
      <section class="ig-panel">
        <h3 class="h5 mb-1">Next 7 days</h3>
        <p class="small">Ideas only · review graphics before sharing</p>
        @foreach($calendar as [$day, $idea, $kind])
          <div class="ig-plan">
            <strong>{{ $day->format('D j') }}</strong>
            <div>{{ $idea }}
              @if($kind)<a href="{{ route('superadmin.marketing.instagram.scheduled', $kind) }}">Preview graphics →</a>@endif
            </div>
          </div>
        @endforeach
      </section>
    </div>
  </div>
</div>
@endsection
