@extends('layouts.contentNavbarLayout')
@section('title', 'My achievements')
@section('content')
<style>
  .ct-cards{max-width:960px;margin:auto;color:#102951}
  .ct-cards .ct-studio{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:clamp(18px,4vw,46px);align-items:center}
  .ct-cards canvas{display:block;width:100%;height:auto;border-radius:18px;box-shadow:0 12px 28px #09234324}
  .ct-cards select{min-width:0;width:100%;text-overflow:ellipsis}
  .ct-cards fieldset{border:0;padding:0;margin:1rem 0;min-width:0}
  .ct-cards legend{float:none;font-size:inherit;font-weight:600;margin:0 0 .4rem}
  .ct-cards label{cursor:pointer}
  .ct-cards .ct-options{display:flex;gap:6px;flex-wrap:wrap}
  .ct-cards .ct-options label{border:1px solid #bbc8dd;padding:9px 13px;border-radius:12px;color:#103459}
  .ct-cards input:checked+label{color:white;background:#103459;border-color:#103459}
  .ct-cards input:focus-visible+label{outline:3px solid #ed8625;outline-offset:2px}
  .ct-cards .ct-actions{display:flex;gap:8px;flex-wrap:wrap}
  .ct-cards .ct-actions>*{flex:1;min-height:44px;white-space:nowrap}
  .ct-cards .ct-actions [hidden]{display:none!important}
  .ct-cards .ct-milestones{display:grid;grid-template-columns:repeat(4,1fr);gap:6px}
  .ct-cards .ct-milestones button{font-weight:700;min-height:44px;padding:0;background:#fff5de;border:1px solid #edaa46;color:#754006;border-radius:12px}
  .ct-cards .ct-milestones button[aria-pressed=true]{color:white;background:#103459;border-color:#103459}
  .ct-cards .ct-milestones button:disabled{background:#f3f5f8;color:#636e80;border-color:#dbe1ea}
  @media(max-width:740px){.ct-cards .ct-studio{grid-template-columns:minmax(0,1fr)}.ct-cards canvas{max-width: min(100%,38vh);margin:auto}}
</style>
<div class="container-xxl container-p-y">
  <main class="ct-cards">
    <a href="{{ route('my.tennis', ['player'=>$player->id]) }}">← My Tennis</a>
    <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap my-3">
      <h1 class="h3 mb-0">My achievements</h1>
      <span class="text-break">{{ $player->name }} {{ $player->surname }}</span>
    </div>
    <section class="card card-body ct-studio" id="achievement-studio">
      <canvas width="1080" height="1350" role="img" aria-label="Achievement preview"></canvas>
      <div>
        <label class="fw-semibold mb-1" for="achievement-choice">Choose a card</label>
        <select id="achievement-choice" class="form-select">
          @foreach($cards as $card)
            <option data-milestone="{{ $card['milestone'] ?? '' }}" data-title="{{ $card['title'] }}" data-detail="{{ $card['detail'] }}" data-date="{{ $card['date'] ? \Carbon\CarbonImmutable::parse($card['date'])->format('j M Y') : '' }}">{{ $card['title'] }}{{ $card['date'] ? ' · '.$card['detail'].' · '.$card['date'] : '' }}</option>
          @endforeach
        </select>
        @if(count($cards) === 1)
          <p class="small mt-2">Your player card is ready. Eligible published results will add new cards here automatically.</p>
        @endif
        <fieldset>
          <legend>Career singles wins</legend>
          <div class="ct-milestones">
            @foreach(\App\Services\PlayerAchievementService::MILESTONES as $target)
              @php($earned = in_array($target, array_column($cards, 'milestone'), true))
              <button type="button" data-target-wins="{{ $target }}" aria-label="{{ $target }} career singles wins, {{ $earned ? 'earned' : 'locked' }}" aria-pressed="false" @disabled(!$earned)>{{ $earned ? '✓ ' : '' }}{{ $target }}</button>
            @endforeach
          </div>
          <small>Cards unlock automatically from verified published wins.</small>
        </fieldset>
        <fieldset>
          <legend>Name on image</legend>
          <div class="ct-options">
            @foreach(['Hidden'=>'', 'First name'=>trim($player->name), 'Full name'=>trim($player->name.' '.$player->surname)] as $label=>$value)
              <input type="radio" class="visually-hidden" name="card-name" id="card-name-{{ $loop->index }}" value="{{ $value }}" @checked($loop->first)>
              <label for="card-name-{{ $loop->index }}">{{ $label }}</label>
            @endforeach
          </div>
        </fieldset>
        <fieldset>
          <legend>Format</legend>
          <div class="ct-options">
            <input type="radio" class="visually-hidden" id="card-feed" name="card-size" value="1350" checked><label for="card-feed">Post · 4:5</label>
            <input type="radio" class="visually-hidden" id="card-story" name="card-size" value="1920"><label for="card-story">Story · 9:16</label>
          </div>
        </fieldset>
        <p class="small">Only the preview image is shared. Get permission before sharing a junior’s name or results.</p>
        <div class="ct-actions">
          <button type="button" class="btn btn-primary" id="card-share" disabled>Share image</button>
          <a class="btn btn-outline-primary disabled" download="cape-tennis.png" id="card-download">Download PNG</a>
        </div>
        <p role="status" class="small mt-2 mb-0"></p>
        <x-instagram-follow placement="achievement" />
        <noscript>Enable JavaScript to create your image.</noscript>
      </div>
    </section>
  </main>
</div>
@include('frontend.my-tennis.achievement-graphic')
@endsection
